<?php

namespace Tests\Feature\Inventory;

use App\Actions\Purchases\ApprovePurchase;
use App\Actions\Purchases\CreatePurchase;
use App\Contracts\EmployeePermissionOverrideResolver;
use App\DTOs\Inventory\InventoryAdjustmentData;
use App\DTOs\Purchases\ApprovePurchaseData;
use App\DTOs\Purchases\CreatePurchaseData;
use App\DTOs\Purchases\PurchaseItemData;
use App\DTOs\Purchases\PurchaseReceiptItemData;
use App\DTOs\Purchases\ReceivePurchaseData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\ProductCondition;
use App\Enums\StockMovementType;
use App\Exceptions\ImmutableInventoryRecordException;
use App\Filament\Pages\Inventory\StockAdjustments;
use App\Filament\Pages\Purchasing\QuickStockPurchase;
use App\Filament\Resources\PurchaseReceipts\Pages\ViewPurchaseReceipt;
use App\Http\Controllers\Api\Mobile\V1\InventoryAdjustmentController;
use App\Models\ActivityLog;
use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\InventoryAdjustment;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationReservationLine;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductInventory;
use App\Models\PurchaseReceiptAllocationLine;
use App\Models\ResponsibilityAssignment;
use App\Models\ResponsibilityAssignmentBrand;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStockVisibilityGrant;
use App\Services\ActivityLogger;
use App\Services\Inventory\InventoryAdjustmentOptionService;
use App\Services\Inventory\InventoryAdjustmentScopeService;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\InventoryReadService;
use App\Services\Orders\OrderService;
use App\Services\Orders\WebSalesTaxInvoiceService;
use App\Services\Purchases\PurchaseReceivingService;
use App\Services\Responsibilities\WarehouseStockVisibilityGrantService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('inventory_adjustments')) {
            (require database_path('migrations/2026_09_30_010000_create_inventory_adjustments.php'))->up();
        }
    }

    public function test_adjustment_full_release_marks_web_order_pending_review_and_retry_does_not_repeat_transition(): void
    {
        [$owner, $order, $inventory] = $this->adjustmentHeldOrder(1);
        $reservation = $order->items()->sole()->reservation;
        $data = $this->data($inventory, 'saleable_decrease', 4);
        $first = app(InventoryAdjustmentService::class)->post($data, $owner);
        $this->assertSame('pending_review', $order->fresh()->status->value);
        $this->assertNull($order->fresh()->reserved_at);
        $this->assertSame('released', $reservation->refresh()->status->value);
        $this->assertSame(0, $inventory->refresh()->available_quantity);
        $this->assertSame(0, $inventory->reserved_quantity);
        $this->assertSame(0, (int) $inventory->allocationBalances()->sum('allocated_quantity'));
        $this->assertSame(1, $order->statusEvents()->where('to_status', 'pending_review')->count());
        $context = $order->statusEvents()->where('to_status', 'pending_review')->sole()->context;
        $this->assertSame($first->id, $context['inventory_adjustment_id']);
        $this->assertSame($reservation->id, $context['inventory_reservation_id']);
        $this->assertSame(1, ActivityLog::query()->where('event', 'order.reservation_shortfall')->where('subject_id', $order->id)->count());
        $this->assertSame($first->id, app(InventoryAdjustmentService::class)->post($data, $owner)->id);
        $this->assertSame(1, $order->statusEvents()->where('to_status', 'pending_review')->count());
    }

    public function test_adjustment_partial_release_does_not_leave_order_reserved_or_release_unaffected_units(): void
    {
        [$owner, $order, $inventory] = $this->adjustmentHeldOrder(3);
        $reservation = $order->items()->sole()->reservation;
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 2), $owner);
        $this->assertSame('pending_review', $order->fresh()->status->value);
        $this->assertSame(3, $order->items()->sole()->ordered_quantity);
        $this->assertSame('active', $reservation->refresh()->status->value);
        $this->assertSame(2, $reservation->quantity);
        $this->assertSame(2, $inventory->refresh()->available_quantity);
        $this->assertSame(2, $inventory->reserved_quantity);
        $this->assertSame(2, (int) $inventory->allocationBalances()->sum('reserved_quantity'));
    }

    public function test_damage_adjustment_with_reservation_shortfall_marks_order_for_review(): void
    {
        [$owner, $order, $inventory] = $this->adjustmentHeldOrder(3);
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'mark_damaged', 2), $owner);
        $this->assertSame('pending_review', $order->fresh()->status->value);
        $this->assertSame(2, $inventory->refresh()->available_quantity);
        $this->assertSame(2, $inventory->reserved_quantity);
        $this->assertSame(2, $inventory->damaged_quantity);
    }

    public function test_adjustment_of_unreserved_stock_keeps_order_reserved(): void
    {
        [$owner, $order, $inventory] = $this->adjustmentHeldOrder(1);
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 2), $owner);
        $this->assertSame('reserved', $order->fresh()->status->value);
        $this->assertSame('active', $order->items()->sole()->reservation->status->value);
        $this->assertSame(2, $inventory->refresh()->available_quantity);
        $this->assertSame(1, $inventory->reserved_quantity);
        $this->assertSame(0, $order->statusEvents()->where('to_status', 'pending_review')->count());
    }

    public function test_adjustment_shortfall_audit_failure_rolls_back_stock_reservation_and_parent_state(): void
    {
        [$owner, $order, $inventory] = $this->adjustmentHeldOrder(1);
        $before = $inventory->getAttributes();
        app()->instance(ActivityLogger::class, new class extends ActivityLogger
        {
            public function log(string $event, ?User $actor = null, ?Model $subject = null, array $properties = [], ?string $description = null): ActivityLog
            {
                if ($event === 'order.reservation_shortfall') {
                    throw new \RuntimeException('Disposable order shortfall audit failure');
                }

                return parent::log($event, $actor, $subject, $properties, $description);
            }
        });
        try {
            app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 4), $owner);
            $this->fail('Expected audit failure rollback');
        } catch (\RuntimeException $e) {
            $this->assertSame('Disposable order shortfall audit failure', $e->getMessage());
        }
        $this->assertSame($before, $inventory->fresh()->getAttributes());
        $this->assertSame('reserved', $order->fresh()->status->value);
        $this->assertSame('active', $order->items()->sole()->reservation->status->value);
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_adjustment_shortfall_keeps_issued_invoice_and_item_snapshots_unchanged(): void
    {
        [$owner, $order, $inventory] = $this->adjustmentHeldOrder(1);
        CompanyProfile::create(['id' => 1, 'company_name_en' => 'Disposable Company', 'company_name_ar' => 'Disposable Company',
            'trn' => '100000000000001', 'address_en' => 'Dubai', 'legal_statement_en' => 'Test company.', 'updated_by_user_id' => $owner->id]);
        $invoice = app(WebSalesTaxInvoiceService::class)->generateOrFind($order, $owner);
        $invoice->refresh();
        $before = [$invoice->getAttributes(), $invoice->items()->get()->map->getAttributes()->all(), $invoice->paymentEvents()->get()->map->getAttributes()->all()];
        $itemBefore = $order->items()->sole()->getAttributes();
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 4), $owner);
        $this->assertSame('pending_review', $order->fresh()->status->value);
        $this->assertSame($before, [$invoice->fresh()->getAttributes(), $invoice->items()->get()->map->getAttributes()->all(), $invoice->paymentEvents()->get()->map->getAttributes()->all()]);
        $this->assertSame($itemBefore, $order->items()->sole()->getAttributes());
        $this->assertDatabaseCount('tax_invoices', 1);
    }

    public function test_adjustment_shortfall_marks_each_affected_order_once_in_the_same_transaction(): void
    {
        [$owner, $first, $inventory] = $this->adjustmentHeldOrder(2);
        $second = $this->reserveAdjustmentOrder($owner, $inventory, 2);
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 4), $owner);
        $this->assertSame('pending_review', $first->fresh()->status->value);
        $this->assertSame('pending_review', $second->fresh()->status->value);
        $this->assertSame(1, $first->statusEvents()->where('to_status', 'pending_review')->count());
        $this->assertSame(1, $second->statusEvents()->where('to_status', 'pending_review')->count());
        $this->assertSame(0, $inventory->refresh()->available_quantity);
        $this->assertSame(0, $inventory->reserved_quantity);
    }

    public function test_adjustment_shortfall_does_not_reopen_a_closed_order_or_post_the_adjustment(): void
    {
        [$owner, $order, $inventory] = $this->adjustmentHeldOrder(1);
        $order->forceFill(['status' => 'cancelled'])->save();
        try {
            app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 4), $owner);
            $this->fail('Closed-order reservation must block the adjustment');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('closed or fulfilled', $e->getMessage());
        }
        $this->assertSame('cancelled', $order->fresh()->status->value);
        $this->assertSame('active', $order->items()->sole()->reservation->status->value);
        $this->assertSame(4, $inventory->refresh()->available_quantity);
        $this->assertSame(1, $inventory->reserved_quantity);
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_adjustment_shortfall_marks_ordinary_confirmed_order_for_review_without_reopening_draft(): void
    {
        [$owner, $order, $inventory] = $this->adjustmentHeldOrder(1);
        $order->forceFill(['web_sales_channel' => null])->save();
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 4), $owner);
        $this->assertSame('pending_review', $order->fresh()->status->value);
        $this->assertNull($order->fresh()->reserved_at);
        $this->assertSame(0, $inventory->refresh()->available_quantity);
        $this->assertSame(0, $inventory->reserved_quantity);
    }

    /** An actual received/allocated stock fixture, reserved through the canonical order service. */
    private function adjustmentHeldOrder(int $quantity): array
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $order = $this->reserveAdjustmentOrder($owner, $inventory, $quantity);

        return [$owner, $order, $inventory->refresh()];
    }

    private function reserveAdjustmentOrder(User $owner, ProductInventory $inventory, int $quantity): Order
    {
        $order = Order::create([
            'reference' => 'SO-'.now()->format('Y').'-'.random_int(100000, 999999), 'source' => 'manual', 'status' => 'draft',
            'warehouse_id' => $inventory->warehouse_id, 'order_date' => today(), 'web_sales_channel' => 'whatsapp',
            'customer_name' => 'Disposable customer', 'customer_phone' => '+971501234567', 'customer_address' => 'Dubai',
            'delivery_type' => 'courier', 'courier_name' => 'Courier', 'subtotal' => 100 * $quantity,
            'discount_total' => 0, 'vat_total' => 0, 'grand_total' => 100 * $quantity,
            'idempotency_key' => (string) Str::uuid(), 'created_by_user_id' => $owner->id, 'handled_by_employee_id' => $owner->employee->id,
        ]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $inventory->product_id, 'product_name' => $inventory->product->name,
            'sku' => $inventory->product->sku, 'ordered_quantity' => $quantity, 'selling_price' => 100,
            'discount_total' => 0, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 100 * $quantity]);

        return app(OrderService::class)->reserveDraft($order, $owner);
    }

    public function test_linked_positive_discrepancy_preserves_grn_purchase_and_owner_allocation(): void
    {
        [$owner, $purchase, $item] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $accountId = PurchaseReceiptAllocationLine::query()->sole()->account_id;
        $data = $this->data($inventory, 'saleable_increase', 1, $item->id, false);

        $first = app(InventoryAdjustmentService::class)->post($data, $owner);
        $second = app(InventoryAdjustmentService::class)->post($data, $owner);

        $this->assertSame($first->id, $second->id);
        $this->assertStringStartsWith('ADJ-', $first->reference);
        $this->assertSame(4, $item->refresh()->accepted_quantity);
        $this->assertSame(4, $purchase->items()->sole()->received_quantity);
        $this->assertSame(5, $inventory->refresh()->available_quantity);
        $this->assertSame(5, InventoryAllocationBalance::query()->where('account_id', $accountId)->sole()->allocated_quantity);
        $this->assertSame($item->receipt->reference, $first->grn_reference);
        $this->assertDatabaseHas('stock_movements', [
            'movement_type' => StockMovementType::InventoryAdjustment->value,
            'source_id' => $first->id,
            'available_delta' => 1,
        ]);
        $this->assertDatabaseCount('inventory_adjustments', 1);
        $this->assertSame(2, StockMovement::query()->count());

        Livewire::actingAs($owner)->test(ViewPurchaseReceipt::class, ['record' => $item->purchase_receipt_id])
            ->assertSee('Linked Stock Adjustments')->assertSee($first->reference);
    }

    public function test_linked_negative_discrepancy_uses_unreserved_stock_without_changing_purchase(): void
    {
        [$owner, $purchase, $item] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $adjustment = app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 2, $item->id), $owner);

        $this->assertSame(-2, $adjustment->available_delta);
        $this->assertSame(2, $inventory->refresh()->available_quantity);
        $this->assertSame(2, InventoryAllocationBalance::query()->sole()->allocated_quantity);
        $this->assertSame(4, $item->refresh()->accepted_quantity);
        $this->assertSame(4, $purchase->items()->sole()->received_quantity);
        $this->assertDatabaseHas('inventory_allocation_events', ['event_type' => 'inventory_adjustment_decrease', 'quantity' => 2]);
    }

    public function test_linked_positive_discrepancy_preserves_current_wac_and_records_grn_cost_only_as_reference(): void
    {
        [$owner, , $item] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $inventory->forceFill(['average_cost' => '30.0000'])->save();

        $adjustment = app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_increase', 1, $item->id, false), $owner);

        $this->assertSame('30.0000', $inventory->refresh()->average_cost);
        $this->assertSame('20.0000', $adjustment->reference_unit_cost);
        $this->assertSame('30.0000', $adjustment->movements()->sole()->unit_cost);
        $this->assertSame(4, $item->refresh()->accepted_quantity);
    }

    public function test_posted_adjustment_is_immutable(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $adjustment = app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 1), $owner);
        $this->expectException(ImmutableInventoryRecordException::class);
        $adjustment->forceFill(['reason' => 'Changed'])->save();
    }

    public function test_reserved_unfulfilled_stock_is_released_only_as_needed(): void
    {
        [$owner, , $item] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $balance = InventoryAllocationBalance::query()->sole();
        $order = Order::query()->create([
            'reference' => 'SO-'.Str::upper(Str::random(10)),
            'source' => 'manual',
            'status' => 'draft',
            'warehouse_id' => $inventory->warehouse_id,
            'order_date' => today(),
            'subtotal' => 100,
            'discount_total' => 0,
            'vat_total' => 0,
            'grand_total' => 100,
            'idempotency_key' => (string) Str::uuid(),
            'created_by_user_id' => $owner->id,
        ]);
        $orderItem = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $inventory->product_id,
            'product_name' => $inventory->product->name,
            'sku' => $inventory->product->sku,
            'ordered_quantity' => 4,
            'selling_price' => 25,
            'discount_total' => 0,
            'vat_rate' => 0,
            'vat_amount' => 0,
            'line_total' => 100,
        ]);
        $reservation = InventoryReservation::factory()->create([
            'product_inventory_id' => $inventory->id,
            'product_id' => $inventory->product_id,
            'warehouse_id' => $inventory->warehouse_id,
            'order_item_id' => $orderItem->id,
            'quantity' => 4,
            'reserved_by_user_id' => $owner->id,
        ]);
        InventoryAllocationReservationLine::query()->create([
            'inventory_reservation_id' => $reservation->id,
            'account_id' => $balance->account_id,
            'quantity' => 4,
            'status' => 'reserved',
        ]);
        $inventory->forceFill(['reserved_quantity' => 4])->save();
        $balance->forceFill(['reserved_quantity' => 4])->save();

        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 1, $item->id), $owner);

        $this->assertSame(3, $inventory->refresh()->available_quantity);
        $this->assertSame(3, $inventory->reserved_quantity);
        $this->assertSame(3, $balance->refresh()->allocated_quantity);
        $this->assertSame(3, $balance->reserved_quantity);
        $this->assertSame(3, $reservation->refresh()->quantity);
        $this->assertDatabaseHas('inventory_allocation_events', ['event_type' => 'reservation_decrease', 'quantity' => 1]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => StockMovementType::ReservationRelease->value, 'reserved_delta' => -1]);
        $detail = $owner->notifications()->where('type', 'inventory_adjustment_batch')->sole()->data['adjustments'][0];
        $this->assertSame($owner->employee->name, $detail['original_stock_holder']);
        $this->assertSame(1, $detail['quantity']);
        $this->assertSame(1, $detail['adjustment_quantity']);
    }

    public function test_consumed_stock_cannot_be_removed_and_transaction_rolls_back(): void
    {
        [$owner, , $item] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $inventory->forceFill(['available_quantity' => 3])->save();
        InventoryAllocationBalance::query()->sole()->forceFill(['allocated_quantity' => 3])->save();

        try {
            app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 4, $item->id), $owner);
            $this->fail('Consumed stock was removed.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('fulfilled or consumed', collect($exception->errors())->flatten()->first());
        }
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertSame(3, $inventory->refresh()->available_quantity);
    }

    public function test_standalone_adjustments_and_damage_transitions_share_one_history(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $account = PurchaseReceiptAllocationLine::query()->sole()->account_id;
        $service = app(InventoryAdjustmentService::class);
        $service->post($this->data($inventory, 'saleable_increase', 1, null, false, $account), $owner);
        $service->post($this->data($inventory, 'saleable_decrease', 1), $owner);
        $service->post($this->data($inventory, 'mark_damaged', 1), $owner);
        $service->post($this->data($inventory, 'restore_damaged', 1), $owner);

        $this->assertSame(4, $inventory->refresh()->available_quantity);
        $this->assertSame(0, $inventory->damaged_quantity);
        $this->assertDatabaseCount('inventory_adjustments', 4);
        $this->assertDatabaseHas('inventory_allocation_events', ['event_type' => 'damaged_allocation_hold']);
        $this->assertDatabaseHas('inventory_allocation_events', ['event_type' => 'damaged_allocation_restore']);
    }

    public function test_standalone_increase_into_empty_balance_requires_explicit_valuation(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $inventory = ProductInventory::factory()->create([
            'available_quantity' => 0, 'reserved_quantity' => 0, 'damaged_quantity' => 0, 'average_cost' => null,
        ]);
        $account = app(InventoryAllocationService::class)->employeeAccount($owner->employee->id);
        $service = app(InventoryAdjustmentService::class);
        try {
            $service->post($this->data($inventory, 'saleable_increase', 1, null, false, $account->id), $owner);
            $this->fail('Empty inventory received stock without a valuation cost.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.0.valuation_unit_cost', $exception->errors());
        }

        $adjustment = $service->post(new InventoryAdjustmentData(
            $inventory->id, 'saleable_increase', 1, 'Physical count found one unit.',
            (string) Str::uuid(), null, $account->id, false, '12.0000',
        ), $owner);
        $this->assertSame(1, $inventory->refresh()->available_quantity);
        $this->assertSame('12.0000', $inventory->average_cost);
        $this->assertSame('12.0000', $adjustment->movements()->sole()->unit_cost);
    }

    public function test_new_delivery_answer_does_not_post_an_adjustment(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $this->expectException(ValidationException::class);
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_increase', 1, null, true), $owner);
    }

    public function test_unauthorized_staff_cannot_post(): void
    {
        $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $staff = $this->user(EmployeeRole::Staff);
        $this->expectException(AuthorizationException::class);
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 1), $staff);
    }

    public function test_adjustment_override_does_not_bypass_responsibility_scope(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $staff = $this->user(EmployeeRole::Staff);
        EmployeePermissionOverride::query()->create([
            'employee_id' => $staff->employee->id,
            'permission_key' => InventoryPermission::AdjustStock->value,
            'effect' => EmployeePermissionEffect::Allow,
            'granted_by_user_id' => $owner->id,
            'reason' => 'Permission override without Product responsibility.',
        ]);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($staff->employee->id);

        $this->expectException(AuthorizationException::class);
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 1), $staff);
    }

    public function test_explicit_warehouse_adjustment_decrements_only_selected_holders_unreserved_balance_and_notifies_holder_and_owner(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $actor = $this->user(EmployeeRole::Staff);
        $holder = $this->user(EmployeeRole::Staff);
        $inventory = ProductInventory::factory()->create([
            'product_id' => Product::factory()->create(['condition' => ProductCondition::Renewed])->id,
            'available_quantity' => 4, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
            'average_cost' => '15.0000', 'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
        ]);
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $holderAccount = $allocations->employeeAccount($holder->employee->id);
        $allocations->reconcile($inventory, $holderAccount, 4, $owner, 'Assign physical stock to test holder.');
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::AdjustStock);
        $this->createWarehouseGrant($actor, $owner, $inventory, adjust: true);

        $data = new InventoryAdjustmentData($inventory->id, 'saleable_decrease', 2, 'Two units missing from count.', (string) Str::uuid(), null, $holderAccount->id);
        $adjustment = app(InventoryAdjustmentService::class)->post($data, $actor);
        $replayed = app(InventoryAdjustmentService::class)->post($data, $actor);

        $this->assertSame($adjustment->id, $replayed->id);
        $this->assertSame(2, $inventory->refresh()->available_quantity);
        $this->assertSame(2, $holderAccount->balances()->where('product_inventory_id', $inventory->id)->value('allocated_quantity'));
        $this->assertSame($holderAccount->id, $adjustment->refresh()->allocation_account_id);
        $this->assertDatabaseHas('inventory_allocation_events', [
            'event_type' => 'inventory_adjustment_decrease', 'product_inventory_id' => $inventory->id,
            'from_account_id' => $holderAccount->id, 'quantity' => 2,
        ]);

        foreach ([$holder, $owner] as $recipient) {
            $notification = $recipient->notifications()->where('type', 'inventory_adjustment_batch')->sole();
            $detail = $notification->data['adjustments'][0];
            $this->assertSame($adjustment->reference, $detail['reference']);
            $this->assertSame($inventory->product->sku, $detail['sku']);
            $this->assertSame($inventory->warehouse->name, $detail['warehouse']);
            $this->assertSame($holder->employee->name, $detail['original_stock_holder']);
            $this->assertSame('saleable_decrease', $detail['adjustment_type']);
            $this->assertSame(2, $detail['quantity']);
            $this->assertSame('Two units missing from count.', $detail['reason']);
            $this->assertSame($actor->name, $detail['performed_by']);
            $this->assertSame(1, $recipient->notifications()->where('type', 'inventory_adjustment_batch')->count());
        }
    }

    public function test_holder_targeted_damage_and_restore_keep_the_same_ledger_holder(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $actor = $this->user(EmployeeRole::Staff);
        $holder = $this->user(EmployeeRole::Staff);
        $inventory = ProductInventory::factory()->create([
            'available_quantity' => 3, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
            'average_cost' => '15.0000', 'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
        ]);
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $holderAccount = $allocations->employeeAccount($holder->employee->id);
        $allocations->reconcile($inventory, $holderAccount, 3, $owner, 'Assign physical stock to test holder.');
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::AdjustStock);
        $this->createWarehouseGrant($actor, $owner, $inventory, adjust: true);
        $service = app(InventoryAdjustmentService::class);

        $service->post(new InventoryAdjustmentData($inventory->id, 'mark_damaged', 1, 'One unit has a damaged casing.', (string) Str::uuid(), null, $holderAccount->id), $actor);
        $this->assertSame(2, $inventory->refresh()->available_quantity);
        $this->assertSame(1, $inventory->damaged_quantity);
        $this->assertSame(2, $holderAccount->balances()->where('product_inventory_id', $inventory->id)->value('allocated_quantity'));
        $this->assertDatabaseHas('inventory_allocation_transition_lines', [
            'context_type' => 'damaged', 'source_product_inventory_id' => $inventory->id,
            'account_id' => $holderAccount->id, 'remaining_quantity' => 1,
        ]);

        $service->post(new InventoryAdjustmentData($inventory->id, 'restore_damaged', 1, 'The holder unit passed the recheck.', (string) Str::uuid(), null, $holderAccount->id), $actor);
        $this->assertSame(3, $inventory->refresh()->available_quantity);
        $this->assertSame(0, $inventory->damaged_quantity);
        $this->assertSame(3, $holderAccount->balances()->where('product_inventory_id', $inventory->id)->value('allocated_quantity'));
        $this->assertDatabaseHas('inventory_allocation_transition_lines', [
            'context_type' => 'damaged', 'source_product_inventory_id' => $inventory->id,
            'account_id' => $holderAccount->id, 'remaining_quantity' => 0, 'status' => 'restored',
        ]);
    }

    public function test_cross_holder_adjustment_without_both_permission_and_active_action_scope_is_rejected_without_notifications(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $actor = $this->user(EmployeeRole::Staff);
        $holder = $this->user(EmployeeRole::Staff);
        $inventory = ProductInventory::factory()->create([
            'available_quantity' => 3, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
            'average_cost' => '15.0000', 'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
        ]);
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $holderAccount = $allocations->employeeAccount($holder->employee->id);
        $allocations->reconcile($inventory, $holderAccount, 3, $owner, 'Assign physical stock to test holder.');
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::AdjustStock);

        try {
            app(InventoryAdjustmentService::class)->post(
                new InventoryAdjustmentData($inventory->id, 'saleable_decrease', 1, 'One unit missing from count.', (string) Str::uuid(), null, $holderAccount->id),
                $actor,
            );
            $this->fail('A stock adjustment without an active warehouse action scope was accepted.');
        } catch (AuthorizationException) {
            $this->assertSame(3, $inventory->refresh()->available_quantity);
            $this->assertSame(3, $holderAccount->balances()->where('product_inventory_id', $inventory->id)->value('allocated_quantity'));
            $this->assertDatabaseCount('inventory_adjustments', 0);
            $this->assertSame(0, $holder->notifications()->count());
            $this->assertSame(0, $owner->notifications()->count());
        }
    }

    public function test_cross_holder_adjustment_cannot_consume_reserved_units_even_with_scope(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $actor = $this->user(EmployeeRole::Staff);
        $holder = $this->user(EmployeeRole::Staff);
        $inventory = ProductInventory::factory()->create([
            'available_quantity' => 4, 'reserved_quantity' => 3, 'damaged_quantity' => 0,
            'average_cost' => '15.0000', 'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
        ]);
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $holderAccount = $allocations->employeeAccount($holder->employee->id);
        $allocations->reconcile($inventory, $holderAccount, 4, $owner, 'Assign physical stock to test holder.');
        $balance = $holderAccount->balances()->where('product_inventory_id', $inventory->id)->sole();
        $balance->update(['reserved_quantity' => 3]);
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::AdjustStock);
        $this->createWarehouseGrant($actor, $owner, $inventory, adjust: true);

        $this->expectException(ValidationException::class);
        app(InventoryAdjustmentService::class)->post(
            new InventoryAdjustmentData($inventory->id, 'saleable_decrease', 2, 'Reserved stock must remain intact.', (string) Str::uuid(), null, $holderAccount->id),
            $actor,
        );
    }

    public function test_cross_holder_consumption_requires_its_own_permission_and_condition_scoped_grant(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $actor = $this->user(EmployeeRole::Staff);
        $holder = $this->user(EmployeeRole::Staff);
        $inventory = ProductInventory::factory()->create([
            'product_id' => Product::factory()->create(['condition' => ProductCondition::Renewed])->id,
            'available_quantity' => 3, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
            'average_cost' => '15.0000', 'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->sole()->id,
        ]);
        $allocations = app(InventoryAllocationService::class);
        $allocations->ensureShadowCoverage($inventory, $owner);
        $holderAccount = $allocations->employeeAccount($holder->employee->id);
        $allocations->reconcile($inventory, $holderAccount, 3, $owner, 'Assign physical stock to test holder.');
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::ConsumeFromAllAllocations);
        $grant = $this->createWarehouseGrant($actor, $owner, $inventory, adjust: true, consume: false);

        try {
            DB::transaction(fn () => $allocations->assertOrderSources($inventory, [$holderAccount->id => 1], 1, $actor));
            $this->fail('The adjustment grant incorrectly authorized cross-holder consumption.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('not authorized', $exception->getMessage());
        }
        $this->assertFalse($allocations->canConsumeFromAccount($actor, $holderAccount, $inventory));

        $grant->forceFill(['consume_other_employees_stock' => true])->save();
        DB::transaction(fn () => $allocations->assertOrderSources($inventory, [$holderAccount->id => 1], 1, $actor));
        $this->assertTrue($allocations->canConsumeFromAccount($actor, $holderAccount, $inventory));
        $this->assertSame(3, $holderAccount->balances()->where('product_inventory_id', $inventory->id)->value('allocated_quantity'));
    }

    private function allowInventoryPermission(User $actor, User $owner, InventoryPermission $permission): void
    {
        EmployeePermissionOverride::query()->create([
            'employee_id' => $actor->employee->id, 'permission_key' => $permission->value,
            'effect' => EmployeePermissionEffect::Allow, 'granted_by_user_id' => $owner->id,
            'reason' => 'Authorized focused warehouse adjustment test.',
        ]);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($actor->employee->id);
    }

    private function createWarehouseGrant(User $actor, User $owner, ProductInventory $inventory, bool $adjust = false, bool $consume = false): WarehouseStockVisibilityGrant
    {
        return app(WarehouseStockVisibilityGrantService::class)->create([
            'employee_id' => $actor->employee->id,
            'warehouse_id' => $inventory->warehouse_id,
            'product_condition' => $inventory->product->condition->value,
            'effective_at' => now()->subSecond(),
            'reason' => 'Explicit Phase A shared warehouse action test grant.',
            'idempotency_key' => (string) Str::uuid(),
            'view_stock' => true,
            'view_employee_stock_holders' => true,
            'adjust_warehouse_stock' => $adjust,
            'consume_other_employees_stock' => $consume,
        ], $owner);
    }

    public function test_batch_rolls_back_every_line_if_later_line_fails(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        try {
            app(InventoryAdjustmentService::class)->postBatch([
                $this->data($inventory, 'saleable_decrease', 1),
                $this->data($inventory, 'saleable_decrease', 4),
            ], $owner);
            $this->fail('Invalid batch was posted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.1.quantity', $exception->errors());
        }
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertSame(4, $inventory->refresh()->available_quantity);
    }

    public function test_positive_new_delivery_choice_keeps_drafts_and_exposes_quick_purchase_without_posting(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $component = Livewire::actingAs($owner)->test(StockAdjustments::class)
            ->assertSee('Reserved');
        $component->set("drafts.{$inventory->id}", [
            'selected' => true,
            'type' => 'saleable_increase',
            'quantity' => 1,
            'reason' => 'A new supplier delivery arrived today.',
            'is_new_purchase' => 'yes',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertSee('Open Quick Stock Purchase')
            ->call('saveAll')
            ->assertHasNoErrors()
            ->assertSee('Open Quick Stock Purchase');

        $this->assertSame('yes', $component->get("drafts.{$inventory->id}.is_new_purchase"));

        $this->assertSame(4, $inventory->refresh()->available_quantity);
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_grn_linked_page_and_quick_purchase_prefill_the_known_context(): void
    {
        [$owner, , $item] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();

        $adjustmentPage = Livewire::actingAs($owner)->withQueryParams(['receipt_item_id' => $item->id])
            ->test(StockAdjustments::class);
        $adjustmentPage->assertSee('Linked GRN')->assertSee($inventory->product->sku);
        $this->assertSame($item->id, $adjustmentPage->instance()->linkedReceiptItemId);
        $this->assertSame($inventory->id, $adjustmentPage->instance()->linkedInventoryId);
        $this->assertSame($item->id, (int) $adjustmentPage->instance()->drafts[$inventory->id]['receipt_item_id']);

        $purchasePage = Livewire::actingAs($owner)->withQueryParams([
            'product_id' => $inventory->product_id,
            'warehouse_id' => $inventory->warehouse_id,
        ])->test(QuickStockPurchase::class);
        $state = $purchasePage->instance()->getSchema('content')->getRawState();
        $this->assertSame($inventory->warehouse_id, (int) $state['warehouse_id']);
        $this->assertSame($inventory->product_id, (int) collect($state['items'])->first()['product_id']);
    }

    public function test_save_all_posts_one_atomic_batch_and_refreshes_history(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $accountId = PurchaseReceiptAllocationLine::query()->sole()->account_id;
        $other = ProductInventory::factory()->create([
            'product_id' => Product::factory(), 'warehouse_id' => $inventory->warehouse_id,
            'available_quantity' => 2, 'reserved_quantity' => 0, 'average_cost' => '20.0000',
        ]);
        app(InventoryAllocationService::class)->ensureShadowCoverage($other, $owner);
        $systemHolder = app(InventoryAllocationService::class)->systemAccount();

        $component = Livewire::actingAs($owner)->test(StockAdjustments::class)
            ->set("drafts.{$inventory->id}", [
                'selected' => true, 'type' => 'saleable_increase', 'quantity' => 1,
                'reason' => 'Physical count is one unit higher.', 'is_new_purchase' => 'no',
                'allocation_account_id' => $accountId, 'idempotency_key' => (string) Str::uuid(),
            ])
            ->set("drafts.{$other->id}", [
                'selected' => true, 'type' => 'saleable_decrease', 'quantity' => 1,
                'reason' => 'Another unit was missing from the count.', 'idempotency_key' => (string) Str::uuid(),
            ]);
        $this->assertSame('Original Holder Required', $component->instance()->rowStatus($other));
        $this->assertArrayHasKey($systemHolder->id, $component->instance()->stockAdjustmentHolderOptions($other, 'saleable_decrease'));
        $component->set("drafts.{$other->id}.allocation_account_id", $systemHolder->id);
        $component->call('saveAll')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('inventory_adjustments', 2);
        $component->assertNotified('2 stock adjustment(s) posted');
        $this->assertSame(1, InventoryAdjustment::query()->distinct()->count('batch_key'));
        $this->assertSame(5, $inventory->refresh()->available_quantity);
        $this->assertSame(1, $other->refresh()->available_quantity);
        $component->set('historyFrom', '2099-01-01');
        $this->assertCount(0, $component->instance()->recentHistory());
        $component->call('resetHistoryFilters')->set('historyType', 'saleable_decrease');
        $this->assertCount(1, $component->instance()->recentHistory());
    }

    public function test_adjustment_grid_filters_column_visibility_and_top_save_all_do_not_post_inventory(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $quantity = (int) $inventory->available_quantity;
        $this->actingAs($owner);

        $page = Livewire::test(StockAdjustments::class)
            ->assertSee('Show / Hide Columns')
            ->assertSee('Apply Filters')
            ->assertSee('Reset')
            ->assertSee('Sort By')
            ->assertSee('Save All')
            ->set('search', 'unknown-sku-no-match')
            ->set('stockFilter', 'zero')
            ->call('resetFilters')
            ->assertSet('search', '')
            ->assertSet('stockFilter', '')
            ->set('visibleColumns', ['brand', 'warehouse'])
            ->assertSee('Adjustment Type')
            ->assertSee('New Purchase?')
            ->assertSee('Status')
            ->set('sortBy', 'low_stock')
            ->assertSet('sortBy', 'low_stock');
        $this->assertSame(9, $page->instance()->visibleColumnCount());

        $page->set("drafts.{$inventory->id}.type", 'saleable_decrease')
            ->assertSet("drafts.{$inventory->id}.selected", true);
        $this->assertTrue($page->instance()->columnVisible('holder'),
            'Holder selector must remain accessible while an adjustment is drafted.');
        $page->call('resetFilters');
        $this->assertSame($quantity, (int) $inventory->refresh()->available_quantity);
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_grid_loads_scoped_rows_and_true_stock_and_holder_values(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $otherBrand = ProductBrand::factory()->create(['name' => 'Dell', 'normalized_name' => 'dell']);
        $other = ProductInventory::factory()->create([
            'product_id' => Product::factory()->create(['brand' => 'Dell', 'brand_id' => $otherBrand->id])->id,
            'warehouse_id' => $inventory->warehouse_id,
            'available_quantity' => 9, 'damaged_quantity' => 2, 'reserved_quantity' => 1,
        ]);
        $manager = $this->user(EmployeeRole::Manager);
        $assignment = ResponsibilityAssignment::factory()->create(['employee_id' => $manager->employee->id]);
        ResponsibilityAssignmentBrand::query()->create([
            'assignment_id' => $assignment->id, 'product_brand_id' => $inventory->product->brand_id,
        ]);

        $inventory->allocationBalances()->decrement('allocated_quantity', 2);
        $managerAccount = app(InventoryAllocationService::class)->employeeAccount($manager->employee->id);
        InventoryAllocationBalance::query()->create(['account_id' => $managerAccount->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 2, 'reserved_quantity' => 0]);

        $scoped = Livewire::actingAs($manager)->test(StockAdjustments::class);
        $this->assertTrue($scoped->instance()->rows()->getCollection()->contains('id', $inventory->id));
        $this->assertFalse($scoped->instance()->rows()->getCollection()->contains('id', $other->id));
        $scoped->assertSee($inventory->product->sku)->assertSee('Reserved');
        $inventory->product->update(['model' => 'Search Model 7420']);
        $scoped->set('search', '  '.strtoupper($inventory->product->sku).'   7420  ');
        $this->assertSame([$inventory->id], $scoped->instance()->rows()->getCollection()->modelKeys());
        $scoped->set('brand', (string) $otherBrand->id);
        $this->assertSame([], $scoped->instance()->rows()->getCollection()->modelKeys());

        $admin = $this->user(EmployeeRole::Admin);
        $all = Livewire::actingAs($admin)->test(StockAdjustments::class);
        $this->assertTrue($all->instance()->rows()->getCollection()->contains('id', $other->id));
        $all->assertSee($other->product->sku)->assertSee('9')->assertSee('2')->assertSee('1');
        $this->assertContains($owner->employee->name.' (2)', $all->instance()->rows()->getCollection()
            ->firstWhere('id', $inventory->id)->holder_labels);
    }

    public function test_grid_includes_only_explicitly_adjustable_shared_warehouse_stock_and_posts_to_selected_holder(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $inventory->product->update(['condition' => ProductCondition::Renewed]);
        $actor = $this->user(EmployeeRole::Manager);
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::AdjustStock);
        $this->createWarehouseGrant($actor, $owner, $inventory, adjust: true);

        $otherWarehouse = Warehouse::factory()->create();
        $wrongWarehouse = ProductInventory::factory()->create([
            'product_id' => Product::factory()->create(['condition' => ProductCondition::Renewed])->id,
            'warehouse_id' => $otherWarehouse->id,
            'available_quantity' => 7,
        ]);
        $wrongCondition = ProductInventory::factory()->create([
            'product_id' => Product::factory()->create(['condition' => ProductCondition::New])->id,
            'warehouse_id' => $inventory->warehouse_id,
            'available_quantity' => 8,
        ]);

        $component = Livewire::actingAs($actor)->test(StockAdjustments::class);
        $rows = $component->instance()->rows()->getCollection();
        $this->assertTrue($rows->contains('id', $inventory->id));
        $this->assertFalse($rows->contains('id', $wrongWarehouse->id));
        $this->assertFalse($rows->contains('id', $wrongCondition->id));
        $this->assertContains($inventory->warehouse->name, $component->instance()->filterOptions()['warehouses']);

        $holderAccountId = PurchaseReceiptAllocationLine::query()->sole()->account_id;
        $this->assertArrayHasKey($holderAccountId, $component->instance()->stockAdjustmentHolderOptions($inventory, 'saleable_decrease'));
        $component->set("drafts.{$inventory->id}", [
            'selected' => true,
            'type' => 'saleable_decrease',
            'quantity' => 1,
            'reason' => 'Physical count confirms one missing unit.',
            'allocation_account_id' => $holderAccountId,
            'idempotency_key' => (string) Str::uuid(),
        ])->call('saveAll')->assertHasNoErrors();

        $this->assertSame(3, $inventory->refresh()->available_quantity);
        $this->assertSame(3, InventoryAllocationBalance::query()
            ->where('account_id', $holderAccountId)->where('product_inventory_id', $inventory->id)->value('allocated_quantity'));
        $this->assertDatabaseHas('inventory_adjustments', [
            'product_inventory_id' => $inventory->id,
            'allocation_account_id' => $holderAccountId,
            'available_delta' => -1,
        ]);
    }

    public function test_read_only_shared_visibility_does_not_add_adjustment_grid_access_or_allow_submission(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $inventory->product->update(['condition' => ProductCondition::Renewed]);
        $actor = $this->user(EmployeeRole::Manager);
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::AdjustStock);
        $this->createWarehouseGrant($actor, $owner, $inventory, adjust: false);

        $component = Livewire::actingAs($actor)->test(StockAdjustments::class);
        $this->assertFalse($component->instance()->rows()->getCollection()->contains('id', $inventory->id));
        $component->set("drafts.{$inventory->id}", [
            'selected' => true,
            'type' => 'saleable_decrease',
            'quantity' => 1,
            'reason' => 'Physical count confirms one missing unit.',
            'allocation_account_id' => PurchaseReceiptAllocationLine::query()->sole()->account_id,
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $this->assertSame('Permission Denied', $component->instance()->rowStatus($inventory));
        $component->call('saveAll')->assertForbidden();

        try {
            app(InventoryAdjustmentService::class)->post($this->data(
                $inventory, 'saleable_decrease', 1, accountId: PurchaseReceiptAllocationLine::query()->sole()->account_id,
            ), $actor);
            $this->fail('Read-only warehouse visibility authorized a stock adjustment.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('inventory_adjustments', 0);
            $this->assertSame(4, $inventory->refresh()->available_quantity);
        }
    }

    public function test_shared_adjustment_grant_does_not_replace_inventory_adjust_stock_permission(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $inventory->product->update(['condition' => ProductCondition::Renewed]);
        $actor = $this->user(EmployeeRole::Manager);
        $this->createWarehouseGrant($actor, $owner, $inventory, adjust: true);

        $component = Livewire::actingAs($actor)->test(StockAdjustments::class);
        $this->assertFalse($component->instance()->canAdjust());
        $this->assertFalse($component->instance()->rows()->getCollection()->contains('id', $inventory->id));

        try {
            app(InventoryAdjustmentService::class)->post($this->data(
                $inventory, 'saleable_decrease', 1, accountId: PurchaseReceiptAllocationLine::query()->sole()->account_id,
            ), $actor);
            $this->fail('A warehouse action grant replaced inventory.adjust_stock.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('inventory_adjustments', 0);
            $this->assertSame(4, $inventory->refresh()->available_quantity);
        }
    }

    public function test_grid_keeps_edits_as_drafts_and_rejects_an_invalid_batch_without_posting(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $accountId = PurchaseReceiptAllocationLine::query()->sole()->account_id;
        $other = ProductInventory::factory()->create([
            'product_id' => Product::factory(), 'warehouse_id' => $inventory->warehouse_id,
            'available_quantity' => 2, 'reserved_quantity' => 0,
        ]);
        app(InventoryAllocationService::class)->ensureShadowCoverage($other, $owner);
        $systemHolder = app(InventoryAllocationService::class)->systemAccount();

        $component = Livewire::actingAs($owner)->test(StockAdjustments::class)
            ->set("drafts.{$inventory->id}", [
                'selected' => true, 'type' => 'mark_damaged', 'quantity' => 1,
                'reason' => 'Physical count found damage.', 'allocation_account_id' => $accountId,
            ])
            ->set("drafts.{$other->id}", [
                'selected' => true, 'type' => 'saleable_decrease', 'quantity' => 99,
                'reason' => 'Physical count found missing units.', 'allocation_account_id' => $systemHolder->id,
            ]);
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertSame(4, $inventory->refresh()->available_quantity);
        $this->assertSame('Insufficient Saleable', $component->instance()->rowStatus($other));
        $component->call('saveAll');
        $component->assertHasErrors(["drafts.{$other->id}"]);
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertSame(4, $inventory->refresh()->available_quantity);
    }

    public function test_employee_batch_sends_one_review_notification_to_owner(): void
    {
        [$owner] = $this->receivedPurchase();
        $admin = $this->user(EmployeeRole::Admin);
        $inventory = ProductInventory::query()->sole();
        app(InventoryAdjustmentService::class)->postBatch([
            $this->data($inventory, 'saleable_decrease', 1),
            $this->data($inventory, 'saleable_decrease', 1),
        ], $admin);

        $this->assertSame(1, $owner->notifications()->where('type', 'inventory_adjustment_batch')->count());
        $this->assertDatabaseCount('inventory_adjustments', 2);
    }

    public function test_restricted_employee_sees_and_adjusts_only_own_unreserved_stock(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $actor = $this->user(EmployeeRole::Staff);
        $assignment = ResponsibilityAssignment::factory()->create(['employee_id' => $actor->employee->id]);
        ResponsibilityAssignmentBrand::query()->create(['assignment_id' => $assignment->id, 'product_brand_id' => $inventory->product->brand_id]);
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::AdjustStock);
        $allocations = app(InventoryAllocationService::class);
        $own = $allocations->employeeAccount($actor->employee->id);
        $inventory->allocationBalances()->decrement('allocated_quantity', 3);
        InventoryAllocationBalance::query()->create(['account_id' => $own->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 3, 'reserved_quantity' => 0]);
        $other = $allocations->employeeAccount($owner->employee->id);
        $own->balances()->where('product_inventory_id', $inventory->id)->update(['reserved_quantity' => 1]);
        $inventory->update(['reserved_quantity' => 1]);
        $reader = app(InventoryReadService::class);
        $row = $reader->adjustmentGridInventories($actor)->where('id', $inventory->id)->sole();
        $this->assertSame(3, (int) $row->available_quantity);
        $this->assertSame(1, (int) $row->reserved_quantity);
        $this->assertSame(2, $row->sellableQuantity());
        $options = app(InventoryAdjustmentOptionService::class)->holderOptions($actor, $inventory, 'saleable_decrease');
        $this->assertSame([$own->id], array_keys($options));
        $this->assertArrayNotHasKey($other->id, $options);
        try {
            app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 1, accountId: $other->id), $actor);
            $this->fail('Cross-holder adjustment accepted.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('inventory_adjustments', 0);
        }
        try {
            app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 3), $actor);
            $this->fail('Reserved stock was consumed.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('inventory_adjustments', 0);
        }
        $posted = app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 2), $actor);
        $this->assertSame($own->id, $posted->allocation_account_id);
        $this->assertSame(2, $inventory->fresh()->available_quantity);
        $this->assertSame(1, $inventory->fresh()->reserved_quantity);
        $this->assertSame(1, (int) $other->balances()->where('product_inventory_id', $inventory->id)->value('allocated_quantity'));
        $this->assertSame(2, (int) $inventory->allocationBalances()->sum('allocated_quantity'));
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::View);
        $request = Request::create('/inventory-adjustments/'.$posted->id);
        $request->setUserResolver(fn () => $actor);
        $detail = app(InventoryAdjustmentController::class)->show($request, $posted->id)->getData(true);
        $this->assertArrayNotHasKey('available_before', $detail['data']['fields']);
        $this->assertArrayNotHasKey('available_after', $detail['data']['fields']);
        $this->assertSame(-2, $detail['data']['fields']['available_delta']);
        $this->assertSame([$posted->id], app(InventoryAdjustmentScopeService::class)->history($actor)->pluck('id')->all());
    }

    public static function exhaustedAllocationReplayCases(): array
    {
        return ['exhaust implicit' => [0, false], 'exhaust explicit' => [0, true],
            'reserved implicit' => [1, false], 'reserved explicit' => [1, true]];
    }

    #[DataProvider('exhaustedAllocationReplayCases')]
    public function test_restricted_adjustment_replay_checks_identity_without_reposting_exhausted_stock(int $reserved, bool $explicit): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $actor = $this->user(EmployeeRole::Staff);
        $actor->update(['email' => 'adjustment-retry-'.Str::lower(Str::random(12)).'@techpointzone.com']);
        $actor->employee->update(['email' => $actor->email]);
        $assignment = ResponsibilityAssignment::factory()->create(['employee_id' => $actor->employee->id]);
        ResponsibilityAssignmentBrand::query()->create(['assignment_id' => $assignment->id, 'product_brand_id' => $inventory->product->brand_id]);
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::AdjustStock);
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::View);
        $own = app(InventoryAllocationService::class)->employeeAccount($actor->employee->id);
        $inventory->allocationBalances()->decrement('allocated_quantity', 3);
        InventoryAllocationBalance::query()->create(['account_id' => $own->id, 'product_inventory_id' => $inventory->id,
            'allocated_quantity' => 3, 'reserved_quantity' => $reserved]);
        $inventory->update(['reserved_quantity' => $reserved]);
        $data = $this->data($inventory, 'saleable_decrease', 3 - $reserved, accountId: $explicit ? $own->id : null);
        $service = app(InventoryAdjustmentService::class);
        $posted = $service->post($data, $actor);
        $state = fn (): array => collect(['product_inventories', 'inventory_allocation_balances',
            'inventory_allocation_reservation_lines', 'stock_movements', 'inventory_adjustments', 'activity_logs',
            'reference_sequences', 'notifications'])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->toJson()])->all();
        $before = $state();
        $this->assertSame($posted->id, $service->post($data, $actor)->id);
        $this->assertSame($posted->id, $service->postBatch([5 => $data], $actor)[0]->id);
        $this->assertSame($reserved, (int) $own->balances()->where('product_inventory_id', $inventory->id)->value('allocated_quantity'));
        $this->assertSame($reserved, $inventory->fresh()->reserved_quantity);
        $this->assertSame($before, $state());
        $payload = ['inventory_id' => $inventory->id, 'type' => $data->type, 'quantity' => $data->quantity,
            'reason' => $data->reason, 'idempotency_key' => $data->idempotencyKey,
            'allocation_account_id' => $data->allocationAccountId];
        Livewire::actingAs($actor)->test(StockAdjustments::class)
            ->set("drafts.{$inventory->id}", [...$payload, 'selected' => true])
            ->assertSet("drafts.{$inventory->id}.quantity", $data->quantity)
            ->call('saveAll')->assertHasNoErrors()->assertSet("savedRows.{$inventory->id}", 'Saved');
        Livewire::actingAs($actor)->test(StockAdjustments::class)
            ->set("drafts.{$inventory->id}", [...$payload, 'selected' => true, 'quantity' => $data->quantity + 1])
            ->assertSet("drafts.{$inventory->id}.quantity", $data->quantity + 1)
            ->call('saveAll')->assertHasErrors(['idempotency_key']);
        app('auth')->forgetGuards();
        $token = $actor->createToken('Synthetic adjustment retry')->plainTextToken;
        $response = $this->withToken($token)->postJson('/api/mobile/v1/workspace/inventory-adjustments', $payload)
            ->assertOk()->assertJsonPath('data.id', $posted->id);
        $this->assertArrayNotHasKey('available_after', $response->json('data.fields'));
        $this->withToken($token)->postJson('/api/mobile/v1/workspace/inventory-adjustments', [...$payload, 'quantity' => $data->quantity + 1])
            ->assertUnprocessable();
        if ($reserved === 0) {
            $this->assertFalse(app(InventoryReadService::class)->adjustmentGridInventories($actor)->whereKey($inventory->id)->exists());
        }
        $this->assertSame($before, $state());
        foreach (['actor', 'payload'] as $forgery) {
            $forged = $forgery === 'payload' ? new InventoryAdjustmentData($data->inventoryId, $data->type,
                $data->quantity + 1, $data->reason, $data->idempotencyKey, allocationAccountId: $own->id) : $data;
            try {
                $service->post($forged, $forgery === 'actor' ? $owner : $actor);
                $this->fail('A forged adjustment replay was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('idempotency_key', $exception->errors());
            }
        }
        EmployeePermissionOverride::query()->where('employee_id', $actor->employee->id)
            ->where('permission_key', InventoryPermission::AdjustStock->value)->update(['effect' => 'deny']);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($actor->employee->id);
        try {
            $service->post($data, $actor);
            $this->fail('A replay bypassed revoked adjustment permission.');
        } catch (AuthorizationException) {
            $this->assertSame($before, $state());
        }
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/mobile/v1/workspace/inventory-adjustments', $payload)->assertForbidden();
        $this->assertSame($before, $state());
    }

    public function test_responsibility_without_own_stock_cannot_reveal_or_adjust_other_holders(): void
    {
        [$owner] = $this->receivedPurchase();
        $inventory = ProductInventory::query()->sole();
        $actor = $this->user(EmployeeRole::Staff);
        $assignment = ResponsibilityAssignment::factory()->create(['employee_id' => $actor->employee->id]);
        ResponsibilityAssignmentBrand::query()->create(['assignment_id' => $assignment->id, 'product_brand_id' => $inventory->product->brand_id]);
        $this->allowInventoryPermission($actor, $owner, InventoryPermission::AdjustStock);
        $this->assertFalse(app(InventoryReadService::class)->adjustmentGridInventories($actor)->where('id', $inventory->id)->exists());
        $this->expectException(AuthorizationException::class);
        app(InventoryAdjustmentService::class)->post($this->data($inventory, 'saleable_decrease', 1), $actor);
    }

    private function data(ProductInventory $inventory, string $type, int $quantity, ?int $receiptItemId = null, ?bool $newPurchase = null, ?int $accountId = null): InventoryAdjustmentData
    {
        return new InventoryAdjustmentData($inventory->id, $type, $quantity, 'Physical count discrepancy recorded by Owner.',
            (string) Str::uuid(), $receiptItemId, $accountId, $newPurchase);
    }

    private function receivedPurchase(): array
    {
        $owner = $this->user(EmployeeRole::Owner);
        $product = Product::factory()->create();
        $assignment = ResponsibilityAssignment::factory()->create([
            'employee_id' => $owner->employee->id,
            'assign_stock_by_default' => true,
        ]);
        ResponsibilityAssignmentBrand::query()->create([
            'assignment_id' => $assignment->id,
            'product_brand_id' => $product->brand_id,
        ]);
        $purchase = app(CreatePurchase::class)->handle(new CreatePurchaseData(
            Supplier::factory()->create()->id,
            Warehouse::query()->where('code', 'MAIN')->sole()->id,
            now()->toDateString(), [new PurchaseItemData($product->id, 4, '20.0000')],
            'INV-'.Str::random(8), now()->toDateString(),
        ), $owner);
        $purchase = app(ApprovePurchase::class)->handle($purchase, new ApprovePurchaseData('Owner approval.', true), $owner);
        $line = $purchase->items()->sole();
        $receipt = app(PurchaseReceivingService::class)->receive($purchase, new ReceivePurchaseData(
            [new PurchaseReceiptItemData($line->id, 4, 0, 0)], now()->toDateTimeString(), (string) Str::uuid(),
        ), $owner);

        return [$owner, $purchase->refresh(), $receipt->items->first()];
    }

    private function user(EmployeeRole $role): User
    {
        $user = User::factory()->create();
        Employee::factory()->for($user)->role($role)->create();

        return $user->refresh();
    }
}
