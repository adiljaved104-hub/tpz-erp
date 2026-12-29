<?php

namespace Tests\Feature\Inventory;

use App\Actions\StockTransfers\CreateStockTransfer;
use App\DTOs\Inventory\ReleaseReservationData;
use App\DTOs\Inventory\ReserveInventoryData;
use App\DTOs\Responsibilities\DeactivateResponsibilityAssignmentData;
use App\DTOs\StockTransfers\CreateStockTransferData;
use App\DTOs\StockTransfers\StockTransferItemData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationStatus;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\ProductCondition;
use App\Exceptions\DuplicateInventoryPostingException;
use App\Filament\Resources\InventoryReservations\Pages\ViewInventoryReservation;
use App\Livewire\WorkspaceReservations;
use App\Livewire\WorkspaceStockTable;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationEvent;
use App\Models\InventoryReservation;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\OrderFulfillmentItem;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductInventory;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\ActivityLogger;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\ManualReservationOrderConversion;
use App\Services\Inventory\ManualStockReservationService;
use App\Services\Orders\OrderService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use App\Services\StockTransfers\StockTransferReservationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ReservationOrderConversionTest extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    public function test_convert_and_ship_preserves_metadata_and_posts_one_canonical_fulfillment_with_costs(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f, $f['platform']->id, external: 'SHIP-RESERVED-123');
        $balance = InventoryAllocationBalance::query()->where('product_inventory_id', $f['inventory']->id)->where('allocated_quantity', 10)->sole();
        $account = $balance->account_id;
        $movements = StockMovement::count();
        $service = app(ManualReservationOrderConversion::class);
        $order = $service->convert($hold->id, $f['owner'], ship: true);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame($f['platform']->id, $order->marketplace_platform_id);
        $this->assertSame('SHIP-RESERVED-123', $order->external_order_number);
        $this->assertSame('2026-11-29', $order->order_date->toDateString());
        $this->assertSame($hold->warehouse_id, $order->warehouse_id);
        $this->assertSame(2, $order->items->sole()->ordered_quantity);
        $this->assertSame('3350.00', $order->items->sole()->selling_price);
        $this->assertSame($hold->id, $order->items->sole()->reservations->sole()->id);
        $this->assertSame(InventoryReservationStatus::Fulfilled, $hold->fresh()->status);
        $this->assertSame(8, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame($account, $balance->fresh()->account_id);
        $this->assertSame(8, $balance->fresh()->allocated_quantity);
        $this->assertSame(0, $balance->fresh()->reserved_quantity);
        $this->assertSame('125.0000', OrderFulfillmentItem::query()->sole()->inventory_unit_cost);
        $this->assertSame('250.0000', OrderFulfillmentItem::query()->sole()->cogs_total);
        $this->assertSame($order->id, $service->convert($hold->id, $f['owner'], ship: true)->id);
        $this->assertSame($order->id, $service->convert($hold->id, $f['owner'])->id);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_fulfillments', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertSame($movements + 1, StockMovement::count());
        $this->assertDatabaseCount('tax_invoices', 0);
        $this->assertDatabaseCount('tax_invoice_payment_events', 0);
        $this->assertDatabaseHas('activity_logs', ['event' => 'inventory.reservation_converted_and_shipped', 'subject_id' => $hold->id]);
    }

    public function test_convert_and_ship_late_failure_rolls_back_deductions_order_and_reservation_adoption(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        $stock = $f['inventory']->fresh()->getRawOriginal();
        $reservation = $hold->fresh()->getRawOriginal();
        $balances = InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all();
        $movements = StockMovement::count();
        $logger = app(ActivityLogger::class);
        $this->partialMock(ActivityLogger::class, function ($mock) use ($logger): void {
            $mock->shouldReceive('log')->andReturnUsing(function (...$args) use ($logger) {
                if ($args[0] === 'inventory.reservation_converted_and_shipped') {
                    throw new \RuntimeException('Synthetic post-shipment failure');
                }

                return $logger->log(...$args);
            });
        });
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner'], ship: true);
            $this->fail('The entire conversion and shipment must roll back.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic post-shipment failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('order_fulfillments', 0);
        $this->assertDatabaseCount('order_fulfillment_items', 0);
        $this->assertSame($stock, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame($reservation, $hold->fresh()->getRawOriginal());
        $this->assertSame($balances, InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all());
        $this->assertSame($movements, StockMovement::count());
    }

    public function test_convert_and_ship_cannot_skip_renewed_qc_but_normal_conversion_still_works(): void
    {
        $f = $this->fixture();
        $f['product']->forceFill(['condition' => ProductCondition::Renewed])->save();
        $hold = $this->hold($f);
        $stock = $f['inventory']->fresh()->getRawOriginal();
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner'], ship: true);
            $this->fail('Renewed QC must not be bypassed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('qc', $exception->errors());
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_fulfillments', 0);
        $this->assertNull($hold->fresh()->converted_order_id);
        $this->assertSame($stock, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame(OrderStatus::Reserved, app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner'])->status);
    }

    public function test_convert_and_ship_missing_average_cost_is_rejected_without_using_catalog_cost(): void
    {
        $f = $this->fixture();
        $f['inventory']->forceFill(['average_cost' => null])->save();
        $f['product']->forceFill(['cost_price' => '999.00'])->save();
        $hold = $this->hold($f);
        $stock = $f['inventory']->fresh()->getRawOriginal();
        $balances = InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all();
        $movements = StockMovement::count();
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner'], ship: true);
            $this->fail('Catalog cost must never replace a missing inventory average cost.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('no Inventory Average Cost', $exception->errors()['reservation'][0]);
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_fulfillments', 0);
        $this->assertNull($hold->fresh()->converted_order_id);
        $this->assertSame($stock, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame($balances, InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all());
        $this->assertSame($movements, StockMovement::count());
    }

    public function test_convert_and_ship_does_not_promote_an_already_converted_reserved_order(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        $service = app(ManualReservationOrderConversion::class);
        $order = $service->convert($hold->id, $f['owner']);
        try {
            $service->convert($hold->id, $f['owner'], ship: true);
            $this->fail('A stale alternate button must not ship an already converted order.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reservation', $exception->errors());
        }
        $this->assertSame(OrderStatus::Reserved, $order->fresh()->status);
        $this->assertDatabaseCount('order_fulfillments', 0);
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_convert_and_ship_requires_fulfill_permission_independent_of_conversion_permission(): void
    {
        $f = $this->fixture(6);
        app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        foreach ([InventoryPermission::View, InventoryPermission::Reserve, OrderPermission::View, OrderPermission::Create, OrderPermission::Reserve, OrderPermission::ViewSellingPrice, OrderPermission::EditSellingPrice] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($f['employee'], $permission->value, EmployeePermissionEffect::Allow, 'Synthetic conversion rights', $f['owner']);
        }
        app(EmployeePermissionOverrideService::class)->change($f['employee'], OrderPermission::Fulfill->value, EmployeePermissionEffect::Deny, 'No shipment permission', $f['owner']);
        $ledger = app(InventoryAllocationService::class);
        $ledger->reconcile($f['inventory'], $ledger->employeeAccount($f['employee']->id), 4, $f['owner'], 'Synthetic own stock');
        $actor = $f['employee']->user;
        $hold = app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 1, 'No fulfillment grant', (string) Str::uuid(), sellingPrice: '100.00'), $actor)->source;
        $this->assertTrue(app(ManualReservationOrderConversion::class)->eligible($actor, $hold));
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligibleForShipment($actor, $hold));
        $this->actingAs($actor);
        Livewire::test(WorkspaceReservations::class)->call('prepareConvert', $hold->id)->assertDontSee('Convert to Order & Mark Shipped');
        $token = $actor->createToken('Synthetic denied ship')->plainTextToken;
        $this->withToken($token)->postJson('/api/mobile/v1/workspace/reservations/'.$hold->id.'/convert-and-ship', ['confirm_shipment' => true])->assertForbidden();
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $actor, ship: true);
            $this->fail('Backend fulfillment authorization is mandatory.');
        } catch (AuthorizationException) {
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(OrderStatus::Reserved, app(ManualReservationOrderConversion::class)->convert($hold->id, $actor)->status);
    }

    public function test_convert_and_ship_workspace_requires_confirmation_and_shows_open_order(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceReservations::class)->call('prepareConvert', $hold->id)
            ->assertSee('Convert to Order & Mark Shipped')->assertSee('physical units')
            ->call('confirmConvertAndShip')->assertHasErrors('confirmShipment')
            ->set('confirmShipment', true)->call('confirmConvertAndShip')->assertHasNoErrors()->assertSee('Open Sales Order');
        $this->assertSame(OrderStatus::Fulfilled, $hold->fresh()->convertedOrder->status);
    }

    public function test_convert_and_ship_resource_action_and_mobile_retry_share_the_same_fulfillment(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f, $f['platform']->id, external: 'RESOURCE-SHIP');
        $this->actingAs($f['owner']);
        Livewire::test(ViewInventoryReservation::class, ['record' => $hold->id])
            ->callAction('convertToOrder', data: ['confirm_shipment' => true], arguments: ['ship' => true])->assertHasNoActionErrors();
        $this->assertSame(OrderStatus::Fulfilled, $hold->fresh()->convertedOrder->status);
        $token = $f['owner']->createToken('Synthetic shipment retry')->plainTextToken;
        $url = '/api/mobile/v1/workspace/reservations/'.$hold->id.'/convert-and-ship';
        $this->withToken($token)->postJson($url, ['confirm_shipment' => true])->assertOk()->assertJsonPath('data.order_id', $hold->fresh()->converted_order_id)->assertJsonPath('data.status', 'fulfilled');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_fulfillments', 1);
        $this->assertSame(8, $f['inventory']->fresh()->available_quantity);
    }

    public function test_mobile_convert_and_ship_requires_confirmation_and_deducts_only_once(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f, $f['platform']->id, external: 'MOBILE-SHIP');
        $token = $f['owner']->createToken('Synthetic mobile shipment')->plainTextToken;
        $url = '/api/mobile/v1/workspace/reservations/'.$hold->id.'/convert-and-ship';
        $this->withToken($token)->postJson($url)->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $orderId = $this->withToken($token)->postJson($url, ['confirm_shipment' => true])->assertOk()->assertJsonPath('data.status', 'fulfilled')->json('data.order_id');
        $this->withToken($token)->postJson($url, ['confirm_shipment' => true])->assertOk()->assertJsonPath('data.order_id', $orderId);
        $this->assertSame('MOBILE-SHIP', $hold->fresh()->convertedOrder->external_order_number);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_fulfillments', 1);
        $this->assertSame(8, $f['inventory']->fresh()->available_quantity);
    }

    public function test_inactive_platform_and_changed_retry_metadata_are_rejected(): void
    {
        $f = $this->fixture();
        $platform = MarketplacePlatform::factory()->create(['status' => false]);
        try {
            $this->hold($f, $platform->id);
            $this->fail('Inactive platforms must be rejected.');
        } catch (ValidationException) {
        }
        $key = (string) Str::uuid();
        $first = new ReserveInventoryData($f['inventory']->id, 1, 'Stable retry', $key, sellingPrice: '100.00');
        app(ManualStockReservationService::class)->reserve($first, $f['owner']);
        app(ManualStockReservationService::class)->reserve($first, $f['owner']);
        try {
            app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 1, 'Stable retry', $key, sellingPrice: '200.00'), $f['owner']);
            $this->fail('A retry cannot change its reservation metadata.');
        } catch (DuplicateInventoryPostingException) {
        }
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertSame(1, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_current_responsibility_loss_blocks_conversion_without_moving_allocations(): void
    {
        $f = $this->fixture(6);
        $assignment = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        foreach ([InventoryPermission::View, InventoryPermission::Reserve, OrderPermission::View, OrderPermission::Create, OrderPermission::Reserve, OrderPermission::ViewSellingPrice, OrderPermission::EditSellingPrice] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($f['employee'], $permission->value, EmployeePermissionEffect::Allow, 'Synthetic conversion permissions', $f['owner']);
        }
        $ledger = app(InventoryAllocationService::class);
        $ledger->reconcile($f['inventory'], $ledger->employeeAccount($f['employee']->id), 4, $f['owner'], 'Synthetic own stock');
        $hold = app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 1, 'Current scope required', (string) Str::uuid(), sellingPrice: '100.00'), $f['employee']->user)->source;
        $this->assertTrue(app(ManualReservationOrderConversion::class)->eligible($f['employee']->user, $hold));
        app(ResponsibilityAssignmentService::class)->deactivate($assignment,
            new DeactivateResponsibilityAssignmentData('Synthetic ended responsibility', (string) Str::uuid()), $f['owner']);
        $before = InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all();
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligible($f['employee']->user, $hold));
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $f['employee']->user);
            $this->fail('An ended assignment must not authorize conversion.');
        } catch (AuthorizationException) {
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame($before, InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all());
    }

    public function test_stock_only_employee_can_hold_without_price_but_cannot_convert_or_write_a_price(): void
    {
        $f = $this->fixture(6);
        app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        $overrides = app(EmployeePermissionOverrideService::class);
        foreach ([InventoryPermission::View, InventoryPermission::Reserve] as $permission) {
            $overrides->change($f['employee'], $permission->value, EmployeePermissionEffect::Allow, 'Synthetic stock-only permissions', $f['owner']);
        }
        foreach ([OrderPermission::Create, OrderPermission::EditSellingPrice] as $permission) {
            $overrides->change($f['employee'], $permission->value, EmployeePermissionEffect::Deny, 'Synthetic stock-only permissions', $f['owner']);
        }
        $ledger = app(InventoryAllocationService::class);
        $ledger->reconcile($f['inventory'], $ledger->employeeAccount($f['employee']->id), 4, $f['owner'], 'Synthetic employee stock');
        $hold = app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 1, 'No platform or price required', (string) Str::uuid()), $f['employee']->user)->source;
        $this->assertNull($hold->marketplace_platform_id);
        $this->assertNull($hold->selling_price);
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligible($f['employee']->user, $hold));
        try {
            app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 1, 'Forbidden price', (string) Str::uuid(), sellingPrice: '100.00'), $f['employee']->user);
            $this->fail('Inventory Reserve must not confer selling-price editing.');
        } catch (AuthorizationException) {
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_reservations', 1);
    }

    public function test_r02_standalone_holds_do_not_spill_into_another_employee_allocation(): void
    {
        $f = $this->fixture(2);
        $ledger = app(InventoryAllocationService::class);
        $other = $ledger->employeeAccount($f['employee']->id);
        $ledger->reconcile($f['inventory'], $other, 8, $f['owner'], 'Other holder stock');
        $service = app(ManualStockReservationService::class);
        $this->assertSame(2, $service->available($f['owner'], $f['inventory']));
        $data = new ReserveInventoryData($f['inventory']->id, 2, 'Own stock', (string) Str::uuid());
        $hold = $service->reserve($data, $f['owner'])->source;
        $service->reserve($data, $f['owner']);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(2, (int) $f['inventory']->allocationBalances()->sum('reserved_quantity'));
        try {
            $service->reserve(new ReserveInventoryData($f['inventory']->id, 1, 'Excess hold', (string) Str::uuid()), $f['owner']);
            $this->fail('Another holder must not supply an implicit reservation.');
        } catch (ValidationException) {
        }
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseHas('inventory_allocation_balances', ['account_id' => $other->id, 'reserved_quantity' => 0]);
        $release = new ReleaseReservationData('Cancel hold', (string) Str::uuid());
        $service->release($hold, $release, $f['owner']);
        $service->release($hold->fresh(), $release, $f['owner']);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(0, (int) $f['inventory']->allocationBalances()->sum('reserved_quantity'));
    }

    public function test_transfer_hold_is_never_eligible_for_conversion(): void
    {
        $f = $this->fixture();
        $destination = Warehouse::factory()->create();
        $transfer = app(CreateStockTransfer::class)->handle(new CreateStockTransferData(
            $f['inventory']->warehouse_id, $destination->id, today()->toDateString(), [new StockTransferItemData($f['product']->id, 2)], (string) Str::uuid()), $f['owner']);
        $source = app(InventoryAllocationService::class)->employeeAccount($f['owner']->employee->id);
        $transfer = app(StockTransferReservationService::class)->reserve($transfer, (string) Str::uuid(), $f['owner'], [
            $transfer->items()->sole()->id => [$source->id => 2],
        ]);
        $hold = $transfer->reservations()->sole()->reservation;
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligible($f['owner'], $hold));
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner'], sellingPrice: '100.00');
            $this->fail('Transfer holds must not be adopted by Sales Orders.');
        } catch (ValidationException) {
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_current_responsibility_does_not_grant_consumption_of_another_holders_reserved_stock(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        foreach ([InventoryPermission::View, InventoryPermission::Reserve, OrderPermission::View, OrderPermission::Create, OrderPermission::Reserve, OrderPermission::ViewSellingPrice, OrderPermission::EditSellingPrice] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($f['employee'], $permission->value, EmployeePermissionEffect::Allow, 'Synthetic scoped conversion', $f['owner']);
        }
        app(EmployeePermissionOverrideService::class)->change($f['employee'], InventoryPermission::ConsumeFromAllAllocations->value, EmployeePermissionEffect::Deny, 'No ownership bypass', $f['owner']);
        $actor = $f['employee']->user;
        $this->assertTrue(app(ManualStockReservationService::class)->canView($actor, $hold));
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligible($actor, $hold));
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $actor);
            $this->fail('Scope is not allocation ownership.');
        } catch (ValidationException) {
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_reservation_detail_action_adopts_the_hold_and_exposes_the_order_link(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        $this->actingAs($f['owner']);
        Livewire::test(ViewInventoryReservation::class, ['record' => $hold->id])
            ->assertActionVisible('convertToOrder')->callAction('convertToOrder')
            ->assertHasNoActionErrors();
        Livewire::test(ViewInventoryReservation::class, ['record' => $hold->id])
            ->assertActionHidden('convertToOrder')->assertActionVisible('openSalesOrder');
        $this->assertNotNull($hold->fresh()->converted_order_id);
        $this->assertDatabaseCount('inventory_reservations', 1);
    }

    public function test_fulfillment_uses_the_adopted_hold_and_conversion_is_no_longer_available(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        $order = app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner']);
        $order = app(OrderService::class)->fulfill($order, (string) Str::uuid(), $f['owner']);
        $this->assertSame(OrderStatus::Fulfilled, $order->status);
        $this->assertSame(InventoryReservationStatus::Fulfilled, $hold->fresh()->status);
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligible($f['owner'], $hold->fresh()));
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertSame(8, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_duplicate_external_order_identity_rolls_back_the_second_conversion(): void
    {
        $f = $this->fixture();
        $first = $this->hold($f, $f['platform']->id, external: 'CASE-123');
        $second = $this->hold($f, $f['platform']->id, external: ' case-123 ');
        app(ManualReservationOrderConversion::class)->convert($first->id, $f['owner']);
        try {
            app(ManualReservationOrderConversion::class)->convert($second->id, $f['owner']);
            $this->fail('Existing Sales Order duplicate-identity validation must apply.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('external_order_number', $exception->errors());
        }
        $this->assertDatabaseCount('orders', 1);
        $this->assertNull($second->fresh()->order_item_id);
        $this->assertSame('case-123', $second->fresh()->external_order_number);
        $this->assertSame(4, $f['inventory']->fresh()->reserved_quantity);
    }

    private function fixture(int $ownerQuantity = 10): array
    {
        // Unique synthetic fixtures also coexist with the committed race test.
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $employee = $this->responsibilityUser(EmployeeRole::Staff)->employee;
        $suffix = substr((string) Str::uuid(), 0, 8);
        $brand = ProductBrand::factory()->create(['name' => 'HP QA '.$suffix]);
        $platform = MarketplacePlatform::factory()->create(['name' => 'Amazon UAE QA '.$suffix]);
        $product = Product::factory()->create(['name' => 'HP Series 5 527sf 27-inch FHD Monitor — Synthetic QA', 'brand' => $brand->name, 'brand_id' => $brand->id, 'category' => 'Monitor']);
        $warehouse = Warehouse::factory()->create(['name' => 'Main Warehouse QA '.$suffix, 'status' => true]);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 10, 'reserved_quantity' => 0, 'average_cost' => '125.0000']);
        $f = compact('owner', 'employee', 'brand', 'platform', 'product', 'inventory');
        $ledger = app(InventoryAllocationService::class);
        $ledger->ensureShadowCoverage($f['inventory'], $f['owner']);
        $ledger->reconcile($f['inventory'], $ledger->employeeAccount($f['owner']->employee->id), $ownerQuantity, $f['owner'], 'Synthetic reservation fixture');

        return $f;
    }

    private function hold(array $f, ?int $platform = null, ?string $price = '3350.00', ?string $external = null): InventoryReservation
    {
        return app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 2,
            'Synthetic customer hold', (string) Str::uuid(), platformId: $platform, reservationDate: '2026-11-29', sellingPrice: $price, externalOrderNumber: $external), $f['owner'])->source;
    }

    public function test_marketplace_filter_includes_unconverted_manual_and_linked_order_platforms_and_external_search(): void
    {
        $f = $this->fixture();
        $manual = $this->hold($f, $f['platform']->id, external: 'QA-MANUAL-ORDER');
        $otherPlatform = MarketplacePlatform::factory()->create();
        $linked = $this->hold($f, $otherPlatform->id);
        app(ManualReservationOrderConversion::class)->convert($linked->id, $f['owner']);
        // Exercise legacy linked Orders whose reservation has no platform metadata.
        $linked->forceFill(['marketplace_platform_id' => null])->save();
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceReservations::class)
            ->assertViewHas('platforms', fn ($options) => $options->has($f['platform']->id) && $options->has($otherPlatform->id))
            ->set('platform', (string) $f['platform']->id)->call('applyFilters')->assertSee($manual->reference)->assertDontSee($linked->reference)
            ->set('search', 'MANUAL-ORDER')->call('applyFilters')->assertSee('QA-MANUAL-ORDER');
        $token = $f['owner']->createToken('Synthetic external search')->plainTextToken;
        $this->withToken($token)->getJson('/api/mobile/v1/workspace/reservations?q=MANUAL-ORDER')
            ->assertOk()->assertJsonPath('data.0.id', $manual->id)->assertJsonPath('data.0.external_order_number', 'QA-MANUAL-ORDER');
    }

    public function test_external_id_is_carried_forward_or_corrected_atomically_before_conversion(): void
    {
        $f = $this->fixture();
        $first = $this->hold($f, $f['platform']->id, external: 'RESERVED-100');
        $order = app(ManualReservationOrderConversion::class)->convert($first->id, $f['owner']);
        $this->assertSame('RESERVED-100', $order->external_order_number);
        $this->assertSame($order->id, app(ManualReservationOrderConversion::class)->convert($first->id, $f['owner'], 'RETRY-CANNOT-REWRITE')->id);
        $this->assertSame('RESERVED-100', $first->fresh()->external_order_number);
        $second = $this->hold($f, $f['platform']->id, external: 'RESERVED-TYPO');
        $balances = InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all();
        $stock = $f['inventory']->fresh()->getRawOriginal();
        $movements = StockMovement::count();
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceReservations::class)->call('prepareConvert', $second->id)
            ->assertSet('convertExternalId', 'RESERVED-TYPO')->set('convertExternalId', 'CORRECTED-200')
            ->call('confirmConvert')->assertHasNoErrors()->assertSee('CORRECTED-200');
        $this->assertSame('CORRECTED-200', $second->fresh()->convertedOrder->external_order_number);
        $this->assertSame('CORRECTED-200', $second->fresh()->external_order_number);
        $this->assertDatabaseHas('activity_logs', ['event' => 'inventory.reservation_converted_to_order', 'subject_id' => $second->id, 'properties->reserved_external_order_number' => 'RESERVED-TYPO']);
        $this->assertSame($stock, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame($balances, InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all());
        $this->assertSame($movements, StockMovement::count());
    }

    public function test_mobile_external_id_prefill_carry_forward_and_correction_use_shared_authorization(): void
    {
        $f = $this->fixture();
        $first = $this->hold($f, $f['platform']->id, external: 'MOBILE-RESERVED');
        $token = $f['owner']->createToken('Synthetic external conversion')->plainTextToken;
        $this->withToken($token)->getJson('/api/mobile/v1/workspace/reservations/'.$first->id)
            ->assertOk()->assertJsonPath('data.fields.external_order_number', 'MOBILE-RESERVED');
        $this->withToken($token)->postJson('/api/mobile/v1/workspace/reservations/'.$first->id.'/convert-to-order')->assertOk();
        $this->assertSame('MOBILE-RESERVED', $first->fresh()->convertedOrder->external_order_number);
        $second = $this->hold($f, $f['platform']->id, external: 'MOBILE-TYPO');
        $this->withToken($token)->postJson('/api/mobile/v1/workspace/reservations/'.$second->id.'/convert-to-order', ['external_order_number' => 'MOBILE-CORRECTED'])->assertOk();
        $this->assertSame('MOBILE-CORRECTED', $second->fresh()->convertedOrder->external_order_number);
    }

    public function test_external_id_is_optional_conditional_and_cleared_when_platform_is_removed(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceStockTable::class)->call('prepareReserve', $f['inventory']->id)
            ->assertDontSee('External Order ID (optional)')->set('reservePlatform', (string) $f['platform']->id)
            ->assertSee('External Order ID (optional)')->set('reserveExternalOrderNumber', 'DISCARDED')
            ->set('reservePlatform', '')->assertSet('reserveExternalOrderNumber', '')->assertDontSee('External Order ID (optional)')
            ->set('reservePlatform', (string) $f['platform']->id)->set('reserveReason', 'Optional external ID')
            ->call('confirmReserve')->assertHasNoErrors();
        $this->assertNull(InventoryReservation::query()->sole()->external_order_number);
        $this->assertDatabaseCount('orders', 0);
    }

    public static function platforms(): array
    {
        return [[null], ['Amazon UAE'], ['Noon UAE']];
    }

    #[DataProvider('platforms')]
    public function test_metadata_hold_and_atomic_adoption_without_stock_or_ownership_changes(?string $name): void
    {
        $f = $this->fixture();
        $platform = $name === null ? null : ($name === 'Amazon UAE' ? $f['platform'] : MarketplacePlatform::factory()->create(['name' => $name]));
        $hold = $this->hold($f, $platform?->id);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame('3350.00', $hold->selling_price);
        $this->assertSame('2026-11-29', $hold->reservation_date->toDateString());
        $this->assertSame($platform?->id, $hold->marketplace_platform_id);
        $stock = $f['inventory']->fresh()->getRawOriginal();
        $balances = InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all();
        $movements = StockMovement::query()->count();
        $allocationEvents = InventoryAllocationEvent::query()->count();
        $reference = $hold->reference;
        $order = app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner'], $name === null ? null : 'SYNTHETIC-ORDER-123');
        $this->assertSame(OrderStatus::Reserved, $order->status);
        $this->assertSame($platform?->id, $order->marketplace_platform_id);
        $this->assertSame('2026-11-29', $order->order_date->toDateString());
        $this->assertSame($f['inventory']->warehouse_id, $order->warehouse_id);
        $this->assertSame(2, $order->items->sole()->ordered_quantity);
        $this->assertSame('3350.00', $order->items->sole()->selling_price);
        $this->assertSame('6700.00', $order->grand_total);
        $this->assertSame($hold->id, $order->items->sole()->reservations()->sole()->id);
        $this->assertSame($reference, $hold->fresh()->reference);
        $this->assertSame($order->id, $hold->fresh()->converted_order_id);
        $this->assertSame($order->id, app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner'])->id);
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligible($f['owner'], $hold->fresh()));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseCount('stock_movements', $movements);
        $this->assertDatabaseCount('inventory_allocation_events', $allocationEvents);
        $this->assertSame($stock, $f['inventory']->fresh()->getRawOriginal());
        $this->assertSame($balances, InventoryAllocationBalance::query()->get()->map->getRawOriginal()->all());
        $this->assertDatabaseHas('activity_logs', ['event' => 'inventory.reservation_converted_to_order', 'subject_id' => $hold->id]);
        $this->assertDatabaseCount('tax_invoices', 0);
        $this->assertDatabaseCount('order_fulfillments', 0);
    }

    public function test_legacy_price_is_requested_and_failed_validation_does_not_create_an_order(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f, price: null);
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner']);
            $this->fail('Missing price must be validated.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('selling_price', $exception->errors());
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertNull($hold->fresh()->order_item_id);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame('100.00', app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner'], sellingPrice: '100.00')->items->sole()->selling_price);
    }

    public function test_released_hold_cannot_convert_and_existing_release_stays_idempotent(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        $data = new ReleaseReservationData('Synthetic release', (string) Str::uuid());
        $manual = app(ManualStockReservationService::class);
        $manual->release($hold, $data, $f['owner']);
        $manual->release($hold->fresh(), $data, $f['owner']);
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligible($f['owner'], $hold->fresh()));
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner']);
            $this->fail('Released hold must not convert.');
        } catch (ValidationException) {
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_unauthorized_web_and_mobile_conversion_are_denied(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        $staff = $f['employee']->user;
        $this->assertFalse(app(ManualReservationOrderConversion::class)->eligible($staff, $hold));
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $staff);
            $this->fail('Staff without permissions must be denied.');
        } catch (AuthorizationException) {
        }
        $this->withToken($staff->createToken('Synthetic denied conversion')->plainTextToken)
            ->postJson('/api/mobile/v1/workspace/reservations/'.$hold->id.'/convert-to-order')->assertForbidden();
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_mobile_conversion_and_repeated_confirmation_use_the_same_order(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        $token = $f['owner']->createToken('Synthetic allowed conversion')->plainTextToken;
        $first = $this->withToken($token)->postJson('/api/mobile/v1/workspace/reservations/'.$hold->id.'/convert-to-order')->assertOk()->json('data.order_id');
        $this->withToken($token)->postJson('/api/mobile/v1/workspace/reservations/'.$hold->id.'/convert-to-order')->assertOk()->assertJsonPath('data.order_id', $first);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
    }

    public function test_late_failure_rolls_back_order_item_link_and_audit_changes(): void
    {
        $f = $this->fixture();
        $hold = $this->hold($f);
        $logger = app(ActivityLogger::class);
        $this->partialMock(ActivityLogger::class, function ($mock) use ($logger): void {
            $mock->shouldReceive('log')->andReturnUsing(function (...$args) use ($logger) {
                if ($args[0] === 'inventory.reservation_converted_to_order') {
                    throw new \RuntimeException('Synthetic late failure');
                }

                return $logger->log(...$args);
            });
        });
        $stock = $f['inventory']->fresh()->getRawOriginal();
        try {
            app(ManualReservationOrderConversion::class)->convert($hold->id, $f['owner']);
            $this->fail('Injected failure must escape and roll back.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic late failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertNull($hold->fresh()->converted_order_id);
        $this->assertNull($hold->fresh()->order_item_id);
        $this->assertSame($stock, $f['inventory']->fresh()->getRawOriginal());
    }

    public function test_wide_reserve_modal_and_workspace_conversion_are_livewire_functional(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        $component = Livewire::test(WorkspaceStockTable::class)->call('prepareReserve', $f['inventory']->id)
            // B7 intentionally replaces the former 94vw exception with the
            // Owner-approved shared 60vw form shell; retain behavior checks.
            ->assertSeeHtml('tpz-operational-form-dialog')->assertSeeHtml('width:100%;max-width:none')->assertSeeHtml('x-trap.noscroll="!$wire.quickViewId"')->assertSee('Reservation / Order date')
            ->assertSee($f['product']->name)->assertSeeHtml('aria-label="Product summary title"')
            ->set('reservePlatform', (string) $f['platform']->id)->set('reserveExternalOrderNumber', 'QA-RESERVED-123')
            ->set('reserveQuantity', '2')->set('reserveDate', '2026-11-29')->set('reserveSellingPrice', '3350.00')->set('reserveReason', 'Synthetic UI hold');
        $this->assertStringContainsString('aria-label="Product summary title">'.e($f['product']->name), $component->html());
        $this->captureComponent('reserve-stock', $component->html());
        $component->call('confirmReserve')->assertHasNoErrors()->assertSee('Convert to Order');
        $hold = InventoryReservation::query()->where('product_inventory_id', $f['inventory']->id)->sole();
        $list = Livewire::test(WorkspaceReservations::class)->call('prepareConvert', $hold->id);
        $this->captureComponent('convert-to-order', $list->html());
        $list->call('confirmConvert')->assertHasNoErrors();
        $this->captureComponent('converted-reservation', $list->html());
        $this->assertNotNull($hold->fresh()->converted_order_id);
        $this->assertSame(OrderStatus::Reserved, $hold->fresh()->convertedOrder->status);
    }

    private function captureComponent(string $name, string $html): void
    {
        if (getenv('TPZ_CAPTURE_RESERVATION_UI') !== '1') {
            return;
        }
        $directory = storage_path('app/reservation-ui-review');
        File::ensureDirectoryExists($directory);
        foreach (['build', 'css', 'fonts'] as $assets) {
            if (is_dir(public_path($assets)) && ! is_dir($directory.'/'.$assets)) {
                File::copyDirectory(public_path($assets), $directory.'/'.$assets);
            }
        }
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
        $links = '<link rel="stylesheet" href="css/filament/filament/app.css">';
        foreach ($manifest as $entry) {
            if (str_ends_with($entry['file'], '.css')) {
                $links .= '<link rel="stylesheet" href="build/'.$entry['file'].'">';
            }
        }
        File::copy(resource_path('css/filament/admin/workspace-stock.css'), $directory.'/workspace-stock.css');
        $links .= '<link rel="stylesheet" href="workspace-stock.css">';
        File::put($directory.'/'.$name.'.html', '<!doctype html><html class="tpz-native-workspace"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>TPZ Reservation UI — synthetic QA</title>'.$links.'</head><body style="margin:0;background:#f5f8fa;font-family:Arial,sans-serif"><main class="fi-main" style="padding:24px"><h1 style="color:#122b43;font-size:20px;margin-bottom:16px">TPZ Reservation Workspace — synthetic QA component preview</h1>'.$html.'</main></body></html>');
    }
}
