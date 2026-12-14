<?php

namespace Tests\Feature\Inventory;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\StockRequests\CreateStockRequestData;
use App\DTOs\StockRequests\StockRequestItemData;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\StockRequestPurpose;
use App\Enums\StockRequestSourceStatus;
use App\Enums\StockRequestStatus;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Resources\StockRequests\Pages\CreateStockRequest;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\StockRequest;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\StockRequestApprovalService;
use App\Services\Inventory\StockRequestExecutionService;
use App\Services\Inventory\StockRequestOrderService;
use App\Services\Inventory\StockRequestService;
use App\Services\Orders\OrderService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class StockRequestMarketplaceOrderTest extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    public function test_existing_order_selection_populates_required_products_and_outstanding_quantities(): void
    {
        $f = $this->foundation();
        $order = $this->order($f);
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CreateStockRequest::class)->set('data.order_id', $order->id)
            ->assertSet('data.items.0.product_inventory_id', $f['inventory']->id)
            ->assertSet('data.items.0.quantity', 2);
    }

    public function test_ambiguous_legacy_marketplace_orders_require_review_without_linking_or_stock_changes(): void
    {
        $f = $this->foundation();
        $request = $this->request($f);
        $first = $this->order($f);
        $this->order($f);
        app(StockRequestOrderService::class)->reconcile($first->id);
        app(StockRequestOrderService::class)->reconcile($first->id);
        $this->assertNull($request->refresh()->order_id);
        $this->assertDatabaseHas('activity_logs', ['event' => 'stock_request.order_link_review_required', 'subject_id' => $request->id]);
        $this->assertDatabaseCount('stock_request_executions', 0);
    }

    public function test_completed_transfer_keeps_its_identity_claimed_until_sales_order_linkage(): void
    {
        $f = $this->foundation();
        $request = $this->request($f);
        $this->approve($request, $f);
        app(StockRequestExecutionService::class)->execute($request->fresh(), (string) Str::uuid(), $f['owner']);
        $this->expectException(ValidationException::class);
        $this->request($f, ' amz-123 ');
    }

    public function test_stale_approved_parent_cannot_bypass_incomplete_source_approvals(): void
    {
        $f = $this->foundation();
        $request = $this->request($f);
        app(StockRequestApprovalService::class)->decide($request->sourceLines()->sole(), StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $f['owner'], 1);
        $request->forceFill(['status' => StockRequestStatus::Approved])->save();
        try {
            app(StockRequestExecutionService::class)->execute($request, (string) Str::uuid(), $f['owner']);
            $this->fail('The parent status cannot authorize unapproved quantities.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('stock_request_executions', 0);
            $this->assertSame(5, $f['inventory']->refresh()->available_quantity);
        }
    }

    public function test_classic_form_creates_new_marketplace_request_with_selected_source(): void
    {
        $f = $this->foundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $source = app(StockRequestService::class)->sourceAvailability($f['owner'], $f['inventory']->id)['system_account_id'];
        Livewire::test(CreateStockRequest::class)->fillForm([
            'purpose' => StockRequestPurpose::ForOrder->value, 'order_context' => 'marketplace',
            'marketplace_platform_id' => $f['platform']->id, 'marketplace_order_number' => 'UI-123',
            'reason' => 'Stock for marketplace form order',
            'items' => [['product_inventory_id' => $f['inventory']->id, 'quantity' => 2, 'sources' => [['account_id' => $source, 'quantity' => 2]]]],
        ])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('stock_requests', ['marketplace_order_number' => 'UI-123', 'order_id' => null]);
        $this->assertDatabaseHas('stock_request_source_lines', ['inventory_allocation_account_id' => $source, 'proposed_quantity' => 2]);
    }

    public function test_workspace_action_accepts_new_marketplace_order_without_sales_order(): void
    {
        $f = $this->foundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(InventoryWorkspace::class)->callAction('createStockRequest', [
            'purpose' => StockRequestPurpose::ForOrder->value, 'order_context' => 'marketplace',
            'marketplace_platform_id' => $f['platform']->id, 'marketplace_order_number' => 'WS-123',
            'reason' => 'Stock for workspace marketplace order',
            'items' => [['product_inventory_id' => $f['inventory']->id, 'quantity' => 2]],
        ])->assertHasNoActionErrors();
        $this->assertDatabaseHas('stock_requests', ['marketplace_order_number' => 'WS-123', 'order_id' => null]);
    }

    public function test_subsequent_normal_sales_creation_links_and_reserves_only_once(): void
    {
        $f = $this->foundation();
        $request = $this->request($f);
        $this->approve($request, $f);
        app(StockRequestExecutionService::class)->execute($request->fresh(), (string) Str::uuid(), $f['owner']);
        $data = new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, $f['platform']->id, ' AMZ-123 ', today()->toDateString(),
            $f['owner']->employee->id, null, [new OrderItemData($f['product']->id, 2, '100.00')], (string) Str::uuid(),
        );
        $order = app(OrderService::class)->saveAndReserve($data, $f['owner']);
        app(OrderService::class)->saveAndReserve($data, $f['owner']);
        $this->assertSame($order->id, $request->refresh()->order_id);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseCount('stock_request_execution_lines', 1);
        $this->assertSame(5, $f['inventory']->refresh()->available_quantity);
        $this->assertSame(2, $f['inventory']->reserved_quantity);
    }

    public function test_approved_marketplace_request_transfers_once_then_links_without_reserving_or_deducting(): void
    {
        $f = $this->foundation();
        $request = $this->request($f);
        $this->approve($request, $f);
        $service = app(StockRequestExecutionService::class);
        $first = $service->execute($request->fresh(), (string) Str::uuid(), $f['owner']);
        $retry = $service->execute($request->fresh(), (string) Str::uuid(), $f['owner']);
        $this->assertSame($first->id, $retry->id);
        $this->assertSame(StockRequestStatus::Completed, $request->refresh()->status);
        $this->assertSame(5, $f['inventory']->refresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->reserved_quantity);
        $this->assertDatabaseCount('stock_request_execution_lines', 1);
        $order = $this->order($f);
        app(StockRequestOrderService::class)->reconcile($order->id);
        app(StockRequestOrderService::class)->reconcile($order->id);
        $this->assertSame($order->id, $request->refresh()->order_id);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_request_execution_lines', 1);
        $this->assertDatabaseHas('activity_logs', ['event' => 'stock_request.order_linked', 'subject_id' => $request->id]);
    }

    public function test_case_folded_trimmed_reference_blocks_duplicate_request_from_another_employee(): void
    {
        $f = $this->foundation();
        $this->request($f, ' AmZ-123 ');
        $this->expectException(ValidationException::class);
        $this->request($f, 'amz-123');
    }

    public function test_partial_approval_cannot_move_any_stock_or_be_bypassed_with_a_new_request(): void
    {
        $f = $this->foundation();
        $request = $this->request($f);
        app(StockRequestApprovalService::class)->decide($request->sourceLines()->sole(), StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $f['owner'], 1);
        try {
            app(StockRequestExecutionService::class)->execute($request->fresh(), (string) Str::uuid(), $f['owner']);
            $this->fail('Partial approvals must not transfer stock.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('stock_request_executions', 0);
            $this->assertSame(5, $f['inventory']->refresh()->available_quantity);
        }
        $this->expectException(ValidationException::class);
        $this->request($f);
    }

    public function test_cancelled_matching_order_blocks_further_approval_and_transfer(): void
    {
        $f = $this->foundation();
        $request = $this->request($f);
        $this->approve($request, $f);
        $order = $this->order($f);
        app(StockRequestOrderService::class)->reconcile($order->id);
        $order->forceFill(['status' => OrderStatus::Cancelled])->save();
        $this->assertFalse(app(StockRequestService::class)->requesterStillEligible($request->fresh()));
        $this->expectException(ValidationException::class);
        app(StockRequestExecutionService::class)->execute($request->fresh(), (string) Str::uuid(), $f['owner']);
    }

    public function test_existing_marketplace_reference_cannot_be_used_as_a_new_order_even_when_cancelled(): void
    {
        $f = $this->foundation();
        $order = $this->order($f);
        $order->forceFill(['status' => OrderStatus::Cancelled])->save();
        $this->expectException(ValidationException::class);
        $this->request($f, ' amz-123 ');
    }

    public function test_product_or_quantity_mismatch_does_not_link_and_blocks_transfer(): void
    {
        $f = $this->foundation();
        $request = $this->request($f);
        $this->approve($request, $f);
        $order = $this->order($f, 3);
        app(StockRequestOrderService::class)->reconcile($order->id);
        $this->assertNull($request->refresh()->order_id);
        $this->expectException(ValidationException::class);
        app(StockRequestExecutionService::class)->execute($request->fresh(), (string) Str::uuid(), $f['owner']);
    }

    public function test_multiple_products_link_only_after_the_complete_order_matches(): void
    {
        $f = $this->foundation();
        $product = Product::factory()->create(['brand_id' => $f['brand']->id]);
        $second = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 5]);
        app(InventoryAllocationService::class)->ensureShadowCoverage($second, $f['owner']);
        $request = app(StockRequestService::class)->create(new CreateStockRequestData(
            StockRequestPurpose::ForOrder, null,
            [new StockRequestItemData($f['inventory']->id, 2), new StockRequestItemData($second->id, 1)],
            'Two products for marketplace order', (string) Str::uuid(), $f['platform']->id, 'AMZ-123',
        ), $f['owner']);
        $order = $this->order($f);
        app(StockRequestOrderService::class)->reconcile($order->id);
        $this->assertNull($request->refresh()->order_id);
        $order->items()->create(['product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku, 'ordered_quantity' => 1, 'selling_price' => 100, 'discount_total' => 0, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 100]);
        app(StockRequestOrderService::class)->reconcile($order->id);
        $this->assertSame($order->id, $request->refresh()->order_id);
    }

    public function test_selected_source_must_exist_have_stock_and_total_the_requested_quantity(): void
    {
        $f = $this->foundation();
        $this->expectException(ValidationException::class);
        $this->request($f, sources: [['account_id' => 999999, 'quantity' => 2]]);
    }

    public function test_explicit_sources_preserve_owner_approval_and_exact_attribution(): void
    {
        $f = $this->foundation();
        $source = app(StockRequestService::class)->sourceAvailability($f['owner'], $f['inventory']->id)['system_account_id'];
        $request = $this->request($f, sources: [['account_id' => $source, 'quantity' => 2]]);
        $line = $request->sourceLines()->sole();
        $this->assertSame($source, $line->inventory_allocation_account_id);
        $this->assertSame(StockRequestSourceStatus::Pending, $line->status);
        $this->assertSame(0, (int) $line->approved_quantity);
    }

    public function test_marketplace_product_scope_is_required_even_with_generic_inventory_visibility(): void
    {
        $f = $this->foundation();
        $staff = $f['employee']->user;
        $otherPlatform = MarketplacePlatform::factory()->create();
        $this->grantInventoryResponsibility($staff->employee, $f['inventory'], $f['owner'], $otherPlatform->id);
        $f['owner'] = $staff;
        $this->expectException(AuthorizationException::class);
        $this->request($f);
    }

    public function test_existing_order_autofill_groups_products_and_rejects_excessive_quantities(): void
    {
        $f = $this->foundation();
        $order = $this->order($f);
        $this->assertSame([['product_inventory_id' => $f['inventory']->id, 'quantity' => 2]], app(StockRequestOrderService::class)->outstandingItems($f['owner'], $order));
        $this->expectException(ValidationException::class);
        app(StockRequestService::class)->create(new CreateStockRequestData(StockRequestPurpose::ForOrder, $order->id, [new StockRequestItemData($f['inventory']->id, 3)], 'Existing order excessive request', (string) Str::uuid()), $f['owner']);
    }

    private function foundation(): array
    {
        $f = $this->responsibilityFoundation(5);
        app(InventoryAllocationService::class)->ensureShadowCoverage($f['inventory'], $f['owner']);

        return $f;
    }

    private function request(array $f, string $number = 'AMZ-123', ?array $sources = null): StockRequest
    {
        return app(StockRequestService::class)->create(new CreateStockRequestData(
            StockRequestPurpose::ForOrder, null, [new StockRequestItemData($f['inventory']->id, 2, $sources)],
            'Stock for new marketplace order', (string) Str::uuid(), $f['platform']->id, $number,
        ), $f['owner']);
    }

    private function approve(StockRequest $request, array $f): void
    {
        foreach ($request->sourceLines()->get() as $line) {
            app(StockRequestApprovalService::class)->decide($line, StockRequestSourceStatus::Approved, null, (string) Str::uuid(), $f['owner']);
        }
    }

    private function order(array $f, int $quantity = 2): Order
    {
        $order = Order::query()->create([
            'reference' => 'SO-'.Str::random(10), 'source' => OrderSource::Manual, 'status' => OrderStatus::Draft,
            'warehouse_id' => $f['inventory']->warehouse_id, 'marketplace_platform_id' => $f['platform']->id, 'external_order_number' => 'amz-123',
            'order_date' => today(), 'subtotal' => 200, 'discount_total' => 0, 'vat_total' => 0, 'grand_total' => 200,
            'idempotency_key' => (string) Str::uuid(), 'created_by_user_id' => $f['owner']->id,
        ]);
        $order->items()->create(['product_id' => $f['product']->id, 'product_name' => $f['product']->name, 'sku' => $f['product']->sku, 'ordered_quantity' => $quantity, 'selling_price' => 100, 'discount_total' => 0, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 100 * $quantity]);

        return $order;
    }
}
