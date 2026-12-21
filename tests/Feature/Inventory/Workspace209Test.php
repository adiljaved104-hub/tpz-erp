<?php

namespace Tests\Feature\Inventory;

use App\Actions\Orders\SaveAndReserveOrder;
use App\Actions\StockTransfers\CreateStockTransfer;
use App\DTOs\Inventory\ReleaseReservationData;
use App\DTOs\Inventory\ReserveInventoryData;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Responsibilities\TransferResponsibilityAssignmentData;
use App\DTOs\StockTransfers\CreateStockTransferData;
use App\DTOs\StockTransfers\StockTransferItemData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\OrderStatus;
use App\Enums\ProductCondition;
use App\Enums\PurchasePermission;
use App\Enums\ResponsibilityAssignmentStatus;
use App\Exceptions\InventoryInvariantException;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\Products\ProductResource;
use App\Livewire\WorkspaceReservations;
use App\Livewire\WorkspaceStockTable;
use App\Models\EmployeePermissionOverride;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationEvent;
use App\Models\InventoryReservation;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\PurchaseAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\ManualStockReservationService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Orders\ExternalOrderIdentityService;
use App\Services\Orders\OrderReservationReleaseService;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Orders\OrderService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use App\Services\Responsibilities\ResponsibilityReadService;
use App\Services\Responsibilities\ResponsibilityStockTransitionService;
use App\Services\StockTransfers\StockTransferReservationService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class Workspace209Test extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    public function test_location_table_wraps_full_titles_filters_and_does_not_double_count_allocations(): void
    {
        $f = $this->responsibilityFoundation(10, 2);
        $f['product']->update(['name' => 'HP Series 5 527sf Complete Catalog Title with long model ABC-1234567890']);
        $this->balance($f['employee']->id, $f['inventory'], 6, 1);
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceStockTable::class)->assertSee($f['product']->name)->assertSee('ABC-1234567890')
            ->assertViewHas('summary', fn ($s) => $s['held'] === 10 && $s['reserved'] === 2 && $s['sellable'] === 8)
            ->set('search', 'not-a-product')->call('applyFilters')->assertViewHas('summary', fn ($s) => $s['rows'] === 0)
            ->call('resetFilters')->assertSee($f['product']->sku)->call('details', $f['inventory']->id)->assertSee('Stock breakdown')
            ->assertSee('Scrollable product details')->assertSeeHtml('x-trap.noscroll="!$wire.quickViewId"')
            ->call('closeDetails')->assertDontSee('Scrollable product details');
    }

    public function test_product_responsibility_display_matches_full_active_scope_and_groups_employees(): void
    {
        $f = $this->responsibilityFoundation(10, 2);
        $f['product']->update(['condition' => ProductCondition::New]);
        $other = $this->responsibilityUser(EmployeeRole::Staff)->employee;
        $unrelated = $this->responsibilityUser(EmployeeRole::Staff)->employee;
        $inactive = $this->responsibilityUser(EmployeeRole::Staff)->employee;
        $inactive->update(['status' => false]);
        $wrongCategory = ProductCategory::factory()->create();
        $wrongProduct = Product::factory()->create(['brand_id' => $f['brand']->id]);
        $wrongWarehouse = Warehouse::factory()->create();
        $make = function ($employee, array $attributes = []) use ($f): ResponsibilityAssignment {
            $assignment = ResponsibilityAssignment::factory()->create([
                'employee_id' => $employee->id,
                'assigned_by_user_id' => $f['owner']->id,
                'effective_at' => now()->subDay(),
                ...$attributes,
            ]);
            $assignment->brandScope()->create(['product_brand_id' => $f['brand']->id]);

            return $assignment;
        };

        $correct = $make($f['employee']);
        $correct->categoryScope()->create(['product_category_id' => $f['product']->category_id]);
        $correct->conditionScope()->create(['product_condition' => ProductCondition::New]);
        $duplicate = $make($f['employee']);
        $duplicate->platformScope()->create(['marketplace_platform_id' => $f['platform']->id]);
        $specific = $make($other);
        $specific->productScope()->create(['product_id' => $f['product']->id]);
        $specific->warehouseScope()->create(['warehouse_id' => $f['inventory']->warehouse_id]);

        $make($unrelated)->categoryScope()->create(['product_category_id' => $wrongCategory->id]);
        $make($unrelated)->conditionScope()->create(['product_condition' => ProductCondition::Renewed]);
        $make($unrelated)->productScope()->create(['product_id' => $wrongProduct->id]);
        $make($unrelated)->warehouseScope()->create(['warehouse_id' => $wrongWarehouse->id]);
        $make($unrelated, ['status' => ResponsibilityAssignmentStatus::Inactive, 'ended_at' => now()->subHour(), 'active_fingerprint' => null]);
        $make($unrelated, ['effective_at' => now()->addDay()]);
        $make($inactive);

        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $read = app(ResponsibilityReadService::class);
        $assignments = $read->currentProductAssignments($f['owner'], $f['product']->fresh(), [$f['inventory']->warehouse_id]);
        $this->assertEqualsCanonicalizing([$correct->id, $duplicate->id, $specific->id], $assignments->modelKeys());
        $this->assertTrue($read->currentProductAssignments($unrelated->user, $f['product']->fresh(), [$f['inventory']->warehouse_id])->isEmpty());
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
            ->call('details', $f['inventory']->id)
            ->assertViewHas('productResponsibilities', fn ($groups) => $groups->count() === 2 && $groups->get($f['employee']->id)->count() === 2 && $groups->get($other->id)->count() === 1)
            ->assertSee('Product Responsibilities')
            ->assertSee($correct->reference)
            ->assertSee($duplicate->reference)
            ->assertSee($specific->reference)
            ->assertDontSee($unrelated->name)
            ->assertDontSee($inactive->name);

        foreach ([$correct, $duplicate, $specific] as $assignment) {
            $assignment->update(['status' => ResponsibilityAssignmentStatus::Inactive, 'ended_at' => now(), 'active_fingerprint' => null]);
        }
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
            ->call('details', $f['inventory']->id)
            ->assertViewHas('productResponsibilities', fn ($groups) => $groups->isEmpty())
            ->assertSee('No matching active assignment');
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_my_inventory_is_personal_and_cost_denial_hides_values_and_history(): void
    {
        $f = $this->responsibilityFoundation(10, 2);
        app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        $this->balance($f['employee']->id, $f['inventory'], 4, 1);
        $other = ProductInventory::factory()->create(['product_id' => $f['product']->id, 'available_quantity' => 3, 'reserved_quantity' => 0]);
        $this->balance($f['employee']->id, $other, 1, 0);
        EmployeePermissionOverride::query()->create(['employee_id' => $f['employee']->id, 'permission_key' => 'inventory.view', 'effect' => 'allow', 'granted_by_user_id' => $f['owner']->id, 'reason' => 'Scoped inventory view fixture']);
        foreach (['inventory.view_financials', 'purchase.view_cost_history'] as $key) {
            EmployeePermissionOverride::query()->create(['employee_id' => $f['employee']->id, 'permission_key' => $key, 'effect' => 'deny', 'granted_by_user_id' => $f['owner']->id, 'reason' => 'Privacy fixture']);
        }
        $this->actingAs($f['employee']->user);
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'mine'])->assertViewHas('summary', fn ($s) => $s['held'] === 5 && $s['sellable'] === 4)
            ->call('details', $f['inventory']->id)
            ->assertViewHas('detailOwnAllocated', 5)
            ->assertViewHas('detailOwnReserved', 1)
            ->assertViewHas('detailOwnAvailable', 4)
            ->assertViewHas('detailOwnByLocation', fn ($balances) => $balances->get($f['inventory']->id)->reserved_quantity === 1 && $balances->get($other->id)->reserved_quantity === 0)
            ->assertSee($f['inventory']->warehouse->name)->assertSee($other->warehouse->name)
            ->assertDontSee('Weighted Avg. Cost')->assertDontSee('125.00')->call('purchaseHistory', $f['inventory']->id)->assertForbidden();
    }

    public function test_unrelated_inventory_cannot_be_opened_by_a_forged_id(): void
    {
        $f = $this->responsibilityFoundation();
        EmployeePermissionOverride::query()->create(['employee_id' => $f['employee']->id, 'permission_key' => 'inventory.view', 'effect' => 'allow', 'granted_by_user_id' => $f['owner']->id, 'reason' => 'Scoped inventory view fixture']);
        $this->actingAs($f['employee']->user);
        $this->expectException(ModelNotFoundException::class);
        Livewire::test(WorkspaceStockTable::class)->call('details', $f['inventory']->id);
    }

    public function test_complete_order_release_is_idempotent_preserves_physical_stock_and_can_be_reserved_again(): void
    {
        [$f,$order] = $this->reserved();
        $original = $order->items()->first()->reservation;
        $key = (string) Str::uuid();
        $service = app(OrderReservationReleaseService::class);
        $service->release($order, $f['owner'], 'Customer requested hold release', $key);
        $service->release($order->fresh(), $f['owner'], 'Customer requested hold release', $key);
        $this->assertSame(OrderStatus::Draft, $order->fresh()->status);
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame('released', $original->fresh()->status->value);
        $this->assertSame(1, StockMovement::query()->where('source_id', $original->id)->where('reserved_delta', '<', 0)->count());
        app(OrderService::class)->reserveDraft($order->fresh(), $f['owner']);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
        $latest = $order->fresh()->items()->first()->reservation;
        $this->assertNotSame($original->id, $latest->id);
        $this->assertSame('active', $latest->status->value);
    }

    public function test_release_denial_and_transfer_hold_cannot_be_bypassed(): void
    {
        [$f,$order] = $this->reserved();
        $other = $this->responsibilityUser(EmployeeRole::Staff);
        $this->actingAs($other);
        Livewire::test(WorkspaceReservations::class)->call('prepareRelease', $order->items()->first()->reservation->id)->assertNotFound();
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
        $this->actingAs($f['owner']);
        $standalone = InventoryReservation::factory()->create(['product_inventory_id' => $f['inventory']->id, 'product_id' => $f['product']->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'order_item_id' => null]);
        Livewire::test(WorkspaceReservations::class)->call('prepareRelease', $standalone->id)->assertForbidden();
    }

    public function test_release_requires_reason_and_does_not_release_fulfilled_orders(): void
    {
        [$f,$order] = $this->reserved();
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceReservations::class)->call('prepareRelease', $order->items()->first()->reservation->id)->call('confirmRelease')->assertHasErrors('reason');
        $order->update(['status' => OrderStatus::Fulfilled]);
        $this->assertFalse(app(OrderReservationReleaseService::class)->allows($f['owner'], $order));
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_brand_handoff_transfers_current_ledger_and_zero_stock_scope_without_touching_history(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $zero = Product::factory()->create(['brand_id' => $f['brand']->id]);
        $source = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        $this->balance($f['employee']->id, $f['inventory'], 10, 0);
        $destination = $this->responsibilityUser(EmployeeRole::Staff);
        $historical = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData($f['inventory']->warehouse_id, null, null, '2026-10-01', $f['employee']->id, 'Historical actor attribution fixture', [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid()), $f['owner']);
        $before = $historical->fresh()->toArray();
        $service = app(ResponsibilityStockTransitionService::class);
        $plan = $service->preview($source, $f['owner']);
        $data = new TransferResponsibilityAssignmentData($destination->employee->id, 'Owner reviewed brand handoff', (string) Str::uuid());
        $next = $service->transfer($source, $data, $f['owner'], $plan);
        $again = $service->transfer($source, $data, $f['owner'], $plan);
        $this->assertSame($next->id, $again->id);
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, app(InventoryAllocationService::class)->employeeAccount($f['employee']->id)->balances()->sum('allocated_quantity'));
        $this->assertSame(10, (int) app(InventoryAllocationService::class)->employeeAccount($destination->employee->id)->balances()->sum('allocated_quantity'));
        $this->assertTrue(app(ResponsibilityProductScopeService::class)->canAccessProduct($destination, $zero->id));
        $this->assertFalse(app(ResponsibilityProductScopeService::class)->canAccessProduct($f['employee']->user, $zero->id));
        $this->assertFalse(app(OrderResponsibilityScopeService::class)->canAccessProduct($f['employee']->user, $f['product']->id, null, $f['inventory']->warehouse_id));
        $this->assertTrue(app(OrderResponsibilityScopeService::class)->canAccessProduct($destination, $f['product']->id, null, $f['inventory']->warehouse_id));
        $this->assertSame(1, InventoryAllocationEvent::query()->where('event_type', 'responsibility_stock_transfer')->count());
        $this->assertSame($data->reason, InventoryAllocationEvent::query()->where('event_type', 'responsibility_stock_transfer')->sole()->reason);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame($before, $historical->fresh()->toArray());
    }

    public function test_a_failure_on_the_second_release_line_rolls_back_the_first_line(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $other = Product::factory()->create();
        $otherInventory = ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $f['inventory']->warehouse_id, 'available_quantity' => 10, 'reserved_quantity' => 0]);
        $data = new SaveAndReserveOrderData($f['inventory']->warehouse_id, null, null, today()->toDateString(), $f['owner']->employee->id, null, [new OrderItemData($f['product']->id, 2, '150.00'), new OrderItemData($other->id, 1, '150.00')], (string) Str::uuid());
        $order = app(SaveAndReserveOrder::class)->handle($data, $f['owner']);
        $otherInventory->refresh()->update(['reserved_quantity' => 0]); // Disposable inconsistent fixture only.
        try {
            app(OrderReservationReleaseService::class)->release($order, $f['owner'], 'Atomic rollback fixture', (string) Str::uuid());
            $this->fail('Inconsistent second line should fail');
        } catch (InventoryInvariantException) {
            $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
            $this->assertSame('reserved', $order->fresh()->status->value);
            $this->assertSame(0, StockMovement::query()->where('reserved_delta', '<', 0)->count());
            $this->assertSame(2, InventoryReservation::query()->whereHas('orderItem', fn ($q) => $q->where('order_id', $order->id))->where('status', 'active')->count());
        }
    }

    public function test_inline_duplicate_warning_preserves_scope_and_marketplace_identity(): void
    {
        [$f, $order] = $this->reserved();
        $platform = MarketplacePlatform::factory()->create();
        $identity = app(ExternalOrderIdentityService::class);
        $order->update(['marketplace_platform_id' => $platform->id, 'external_order_number' => ' EXTERNAL-209 ', 'external_identity_hash' => $identity->hash($platform->id, 'EXTERNAL-209')]);
        $this->assertStringContainsString($order->reference, $identity->warning($platform->id, 'external-209', $f['owner']));
        $this->assertNull($identity->warning($platform->id, 'external-209', $f['owner'], $order->id));
        $this->assertNull($identity->warning($platform->id + 1000, 'external-209', $f['owner']));
        $this->assertNull($identity->warning(null, 'external-209', $f['owner']));
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        $this->assertSame('This Platform Order Number already exists.', $identity->warning($platform->id, 'external-209', $staff));
        $this->assertNull($identity->duplicateNotice($platform->id, 'external-209', $staff)['order']);
        $this->assertSame($order->id, $identity->duplicateNotice($platform->id, 'external-209', $f['owner'])['order']->id);
    }

    public function test_real_sales_create_modal_displays_duplicate_and_rejects_submit_without_stock_changes(): void
    {
        [$f, $order] = $this->reserved();
        $platform = $f['platform'];
        $order->update(['marketplace_platform_id' => $platform->id, 'external_order_number' => 'ACTUAL-MODAL-209', 'external_identity_hash' => app(ExternalOrderIdentityService::class)->hash($platform->id, 'ACTUAL-MODAL-209')]);
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['owner'], true);
        $component = Livewire::test(SalesWorkspace::class)->mountAction('createSalesOrder')->assertActionMounted('createSalesOrder')
            ->fillForm([
                'warehouse_id' => $f['inventory']->warehouse_id, 'marketplace_platform_id' => $platform->id,
                'external_order_number' => 'actual-modal-209', 'order_date' => today()->toDateString(),
                'handled_by_employee_id' => $f['owner']->employee->id, 'idempotency_key' => (string) Str::uuid(),
                'items' => [['product_id' => $f['product']->id, 'quantity' => 1, 'selling_price' => '150.00', 'discount_total' => '0.00', 'vat_rate' => '0.0000']],
            ]);
        $notice = $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->toHtml();
        $this->assertStringContainsString('Duplicate Order Detected', $notice);
        $this->assertStringContainsString($order->reference, $notice);
        $component->callMountedAction(arguments: ['mode' => 'shipped'])->assertHasActionErrors(['external_order_number']);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_sales_workspace_rejects_removed_draft_creation_without_stock_changes(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $this->balance($f['owner']->employee->id, $f['inventory'], 10, 0);
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['owner'], true);

        Livewire::test(SalesWorkspace::class)
            ->mountAction('createSalesOrder')
            ->assertActionMounted('createSalesOrder')
            ->assertMountedActionModalSee(['Save as Shipped', 'Cancel'])
            ->assertMountedActionModalDontSee('Save Draft')
            ->assertMountedActionModalDontSee('Save & Reserve')
            ->fillForm([
                'warehouse_id' => $f['inventory']->warehouse_id,
                'order_date' => today()->toDateString(),
                'handled_by_employee_id' => $f['owner']->employee->id,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->set('mountedActions.0.data.items', ['order-line' => ['product_id' => $f['product']->id, 'quantity' => 2, 'selling_price' => '150.00', 'discount_total' => '0.00', 'vat_rate' => '0.0000', 'allocation_sources' => []]])
            ->callMountedAction(arguments: ['mode' => 'draft'])
            ->assertForbidden();

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_sales_workspace_rejects_forged_removed_reserved_creation_mode(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $this->balance($f['owner']->employee->id, $f['inventory'], 10, 0);
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['owner'], true);

        Livewire::test(SalesWorkspace::class)
            ->mountAction('createSalesOrder')
            ->fillForm([
                'warehouse_id' => $f['inventory']->warehouse_id,
                'order_date' => today()->toDateString(),
                'handled_by_employee_id' => $f['owner']->employee->id,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->set('mountedActions.0.data.items', ['order-line' => ['product_id' => $f['product']->id, 'quantity' => 2, 'selling_price' => '150.00', 'discount_total' => '0.00', 'vat_rate' => '0.0000', 'allocation_sources' => []]])
            ->callMountedAction(arguments: ['mode' => 'reserved'])
            ->assertForbidden();

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_sales_workspace_save_as_shipped_keeps_permission_checked_shipment_logic(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $this->balance($f['owner']->employee->id, $f['inventory'], 10, 0);
        $ownerAccount = app(InventoryAllocationService::class)->employeeAccount($f['owner']->employee->id);
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['owner'], true);

        Livewire::test(SalesWorkspace::class)
            ->mountAction('createSalesOrder')
            ->assertMountedActionModalSee(['Save as Shipped', 'Cancel'])
            ->assertMountedActionModalDontSee('Save Draft')
            ->fillForm([
                'warehouse_id' => $f['inventory']->warehouse_id,
                'order_date' => today()->toDateString(),
                'handled_by_employee_id' => $f['owner']->employee->id,
                'idempotency_key' => (string) Str::uuid(),
                'confirm_physical_shipment' => true,
            ])
            ->set('mountedActions.0.data.items', ['order-line' => ['product_id' => $f['product']->id, 'quantity' => 2, 'selling_price' => '150.00', 'discount_total' => '0.00', 'vat_rate' => '0.0000', 'allocation_sources' => [['account_id' => $ownerAccount->id, 'quantity' => 2]]]])
            ->callMountedAction(arguments: ['mode' => 'shipped'])
            ->assertHasNoActionErrors();

        $this->assertSame(OrderStatus::Fulfilled, Order::query()->sole()->status);
        $this->assertSame(8, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertDatabaseCount('order_fulfillments', 1);
        $this->assertDatabaseCount('inventory_reservations', 0);
    }

    public function test_reservation_filters_match_order_reference_and_reset_without_mutations(): void
    {
        [$f, $order] = $this->reserved();
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceReservations::class)->set('search', $order->reference)->call('applyFilters')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1)
            ->set('status', 'released')->call('applyFilters')->assertViewHas('rows', fn ($rows) => $rows->total() === 0)
            ->call('resetFilters')->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_inventory_kpi_filters_are_read_only_and_preserve_reserved_stock(): void
    {
        $fixture = $this->responsibilityFoundation(10, 2);
        $this->actingAs($fixture['owner']);

        Livewire::test(WorkspaceStockTable::class)
            ->call('selectMetric', 'reserved')
            ->assertSet('stock', 'reserved')
            ->call('selectMetric', 'sellable')
            ->assertSet('stock', 'in_stock')
            ->call('selectMetric', 'allocated')
            ->assertSet('stock', 'allocated')
            ->call('selectMetric', 'transit')
            ->assertSet('showTransitInfo', true)
            ->call('resetFilters')
            ->assertSet('stock', 'all')
            ->assertSet('showTransitInfo', false);

        $this->assertSame(2, (int) $fixture['inventory']->fresh()->reserved_quantity);
    }

    public function test_quick_view_has_scoped_locations_and_reserved_section_without_financial_leakage(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceStockTable::class)->call('details', $f['inventory']->id, 'reservations')
            ->assertSet('detailTab', 'reservations')->assertSee('Transfer holds and employee allocations are not released here')
            ->call('detailSection', 'allocation')->assertViewHas('detailLocations', fn ($rows) => $rows->modelKeys() === [$f['inventory']->id]);
        Livewire::test(WorkspaceStockTable::class)->call('details', $f['inventory']->id, 'unexpected')->assertNotFound();
    }

    public function test_scoped_product_locations_can_open_independently_of_table_filters(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $other = ProductInventory::factory()->create(['product_id' => $f['product']->id, 'available_quantity' => 7, 'reserved_quantity' => 0, 'average_cost' => '200.0000']);
        $this->balance($f['owner']->employee->id, $f['inventory'], 2, 0);
        $this->balance($f['owner']->employee->id, $other, 7, 0);
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'mine'])
            ->set('location', (string) $f['inventory']->warehouse_id)->call('applyFilters')
            ->assertViewHas('summary', fn ($summary) => $summary['held'] === 2)
            ->call('details', $other->id)->assertViewHas('details', fn ($record) => $record->id === $other->id)
            ->assertViewHas('detailOwnByLocation', fn ($balances) => $balances->get($f['inventory']->id)->allocated_quantity === 2 && $balances->get($other->id)->allocated_quantity === 7)
            ->assertViewHas('detailOwnAllocated', 9)
            ->assertViewHas('detailOwnReserved', 0)
            ->assertViewHas('detailOwnAvailable', 9)
            ->assertViewHas('detailCost', '200.0000')
            ->assertViewHas('detailWeightedCost', fn ($cost) => abs($cost - (2650 / 17)) < 0.0001)
            ->assertViewHas('summary', fn ($summary) => $summary['held'] === 2);
    }

    public function test_product_details_preserve_unknown_costs_across_authorized_locations(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $other = ProductInventory::factory()->create(['product_id' => $f['product']->id, 'available_quantity' => 10, 'reserved_quantity' => 0, 'average_cost' => null]);
        $this->actingAs($f['owner']);

        Livewire::test(WorkspaceStockTable::class)
            ->call('details', $f['inventory']->id)
            ->assertViewHas('detailCost', '125.0000')
            ->assertViewHas('detailWeightedCost', fn ($cost) => $cost === null)
            ->assertViewHas('detailTotalValue', fn ($value) => $value === null);

        $f['inventory']->update(['average_cost' => null]);
        Livewire::test(WorkspaceStockTable::class)
            ->call('details', $other->id)
            ->assertViewHas('detailCost', fn ($cost) => $cost === null)
            ->assertViewHas('detailWeightedCost', fn ($cost) => $cost === null)
            ->assertViewHas('detailTotalValue', fn ($value) => $value === null);
    }

    public function test_unapproved_actor_cannot_move_brand_scope_or_allocations(): void
    {
        $f = $this->responsibilityFoundation();
        $source = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        $this->expectException(HttpException::class);
        app(ResponsibilityStockTransitionService::class)->preview($source, $f['employee']->user);
    }

    public function test_reserved_brand_stock_blocks_the_entire_handoff_and_preserves_source(): void
    {
        $f = $this->responsibilityFoundation(10, 2);
        $source = app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        $this->balance($f['employee']->id, $f['inventory'], 10, 2);
        $destination = $this->responsibilityUser(EmployeeRole::Staff);
        $service = app(ResponsibilityStockTransitionService::class);
        try {
            $service->transfer($source, new TransferResponsibilityAssignmentData($destination->employee->id, 'Blocked fixture', (string) Str::uuid()), $f['owner'], $service->preview($source, $f['owner']));
            $this->fail('Blocked stock moved');
        } catch (ValidationException) {
            $this->assertSame('active', $source->fresh()->status->value);
            $this->assertSame(10, (int) app(InventoryAllocationService::class)->employeeAccount($f['employee']->id)->balances()->sum('allocated_quantity'));
        }
    }

    public function test_unified_stock_groups_locations_without_adding_personal_allocations_twice(): void
    {
        $f = $this->responsibilityFoundation(10, 2);
        $other = ProductInventory::factory()->create(['product_id' => $f['product']->id, 'available_quantity' => 7, 'reserved_quantity' => 1, 'average_cost' => '200.0000']);
        $other->warehouse->update(['name' => 'Amazon UAE']);
        $unowned = ProductInventory::factory()->create(['available_quantity' => 4, 'reserved_quantity' => 0]);
        $this->balance($f['owner']->employee->id, $f['inventory'], 3, 1);
        $this->balance($f['owner']->employee->id, $other, 2, 0);
        $this->actingAs($f['owner']);

        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
            ->assertSee('Stock Inventory')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 2)
            ->assertViewHas('summary', fn ($s) => $s['held'] === 21 && $s['my_stock'] === 5 && $s['reserved'] === 3 && $s['sellable'] === 18)
            ->set('scope', 'mine')->call('applyFilters')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->getCollection()->first()->count() === 2)
            ->assertViewHas('summary', fn ($s) => $s['held'] === 17 && $s['my_stock'] === 5 && $s['sellable'] === 14)
            ->assertSee($f['inventory']->warehouse->name)->assertSee($other->warehouse->name)
            ->set('search', 'unapplied-search')
            ->set('stock', 'zero_stock')
            ->set('location', (string) $other->warehouse_id)
            ->assertSet('applied.location', (string) $other->warehouse_id)
            ->assertSet('applied.search', '')
            ->assertSet('applied.stock', 'all')
            ->assertSee('Location: Amazon UAE')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->getCollection()->first()->modelKeys() === [$other->id])
            ->assertViewHas('summary', fn ($s) => $s['held'] === 7 && $s['my_stock'] === 2 && $s['reserved'] === 1 && $s['sellable'] === 6)
            ->set('location', '')
            ->assertViewHas('summary', fn ($s) => $s['held'] === 17 && $s['my_stock'] === 5)
            ->set('location', (string) $other->warehouse_id)
            ->call('details', $f['inventory']->id, 'reservations')
            ->assertViewHas('details', fn ($row) => $row->id === $f['inventory']->id)
            ->assertSee('Select reservation location')
            ->call('resetFilters')->call('selectMetric', 'allocated')
            ->assertViewHas('summary', fn ($s) => $s['held'] === 17 && $s['my_stock'] === 5);

        $this->assertSame(10, (int) $f['inventory']->fresh()->available_quantity);
        $this->assertSame(7, (int) $other->fresh()->available_quantity);
        $this->assertSame(4, (int) $unowned->fresh()->available_quantity);
        $this->assertSame(2, (int) $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_unified_stock_hides_out_of_scope_custody_and_preserves_cost_privacy(): void
    {
        $f = $this->responsibilityFoundation(10, 2);
        $this->balance($f['employee']->id, $f['inventory'], 4, 1);
        $hidden = ProductInventory::factory()->create(['product_id' => $f['product']->id, 'available_quantity' => 97, 'reserved_quantity' => 0]);
        foreach (['inventory.view' => 'allow', 'inventory.view_location_balances' => 'allow', 'inventory.view_financials' => 'deny', 'purchase.view_cost_history' => 'deny'] as $key => $effect) {
            EmployeePermissionOverride::query()->create(['employee_id' => $f['employee']->id, 'permission_key' => $key, 'effect' => $effect, 'granted_by_user_id' => $f['owner']->id, 'reason' => 'Unified stock privacy fixture']);
        }
        $this->actingAs($f['employee']->user);

        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
            ->assertViewHas('summary', fn ($s) => $s['held'] === 0 && $s['my_stock'] === 0 && $s['reserved'] === 0 && $s['sellable'] === 0)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0)
            ->assertDontSee($hidden->warehouse->name)
            ->assertDontSee('Avg. Cost')->assertDontSee('Latest Cost')
            ->set('location', (string) $hidden->warehouse_id)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0)
            ->assertViewHas('summary', fn ($s) => $s['held'] === 0 && $s['my_stock'] === 0)
            ->set('location', '')
            ->assertViewHas('summary', fn ($s) => $s['held'] === 0)
            ->call('purchaseHistory', $f['inventory']->id)->assertForbidden();
    }

    public function test_manual_stock_reserve_and_release_without_creating_an_order(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $this->balance($f['owner']->employee->id, $f['inventory'], 10, 0);
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
            ->call('prepareReserve', $f['inventory']->id)
            ->assertSee('Temporarily hold existing stock')
            ->assertSet('reserveLocation', (string) $f['inventory']->id)
            ->set('reserveQuantity', '3')->set('reserveReason', 'Temporary customer hold')
            ->call('confirmReserve')->assertHasNoErrors()->assertSet('detailTab', 'reservations');
        $hold = InventoryReservation::query()->where('product_inventory_id', $f['inventory']->id)->sole();
        $this->assertNull($hold->order_item_id);
        $this->assertSame(3, $hold->quantity);
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(3, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(3, InventoryAllocationBalance::query()->where('product_inventory_id', $f['inventory']->id)->sole()->reserved_quantity);
        $this->assertDatabaseCount('orders', 0);
        Livewire::test(WorkspaceReservations::class, ['inventoryId' => $f['inventory']->id, 'manualContext' => true])
            ->assertSee('Manual Stock')->assertSee('Temporary customer hold')
            ->call('prepareRelease', $hold->id)->assertSee('Release temporary stock')
            ->set('reason', 'Customer hold ended')->call('confirmRelease')->assertHasNoErrors();
        $this->assertSame('released', $hold->fresh()->status->value);
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(0, InventoryAllocationBalance::query()->where('product_inventory_id', $f['inventory']->id)->sole()->reserved_quantity);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_manual_hold_retries_and_overallocation_are_safe(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $this->balance($f['owner']->employee->id, $f['inventory'], 4, 0);
        $service = app(ManualStockReservationService::class);
        $data = new ReserveInventoryData($f['inventory']->id, 3, 'Temporary hold', (string) Str::uuid());
        $first = $service->reserve($data, $f['owner'])->source;
        $second = $service->reserve($data, $f['owner'])->source;
        $this->assertSame($first->id, $second->id);
        try {
            $service->reserve(new ReserveInventoryData($f['inventory']->id, 2, 'Exceeds allocation', (string) Str::uuid()), $f['owner']);
            $this->fail('Expected allocation validation.');
        } catch (ValidationException) {
            $this->assertSame(3, $f['inventory']->fresh()->reserved_quantity);
        }
        $release = new ReleaseReservationData('Hold ended', (string) Str::uuid());
        $service->release($first, $release, $f['owner']);
        $service->release($first->fresh(), $release, $f['owner']);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(4, InventoryAllocationBalance::query()->where('product_inventory_id', $f['inventory']->id)->sole()->allocated_quantity);
        $this->assertSame(1, StockMovement::query()->where('source_id', $first->id)->where('reserved_delta', '<', 0)->count());
    }

    public function test_order_reservation_counts_existing_independent_hold_once_and_rejects_overallocation(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $this->balance($f['owner']->employee->id, $f['inventory'], 10, 0);
        $this->actingAs($f['owner']);

        $draft = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, now()->toDateString(), $f['owner']->employee->id, null,
            [new OrderItemData($f['product']->id, 8, '100.00')], (string) Str::uuid(),
        ), $f['owner']);
        $manualHold = app(ManualStockReservationService::class)->reserve(
            new ReserveInventoryData($f['inventory']->id, 3, 'Temporary customer hold', (string) Str::uuid()),
            $f['owner'],
        )->source;

        try {
            app(OrderService::class)->reserveDraft($draft, $f['owner']);
            $this->fail('Order reservation must include the existing independent hold in sellable stock.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }

        $this->assertSame(OrderStatus::Draft, $draft->fresh()->status);
        $this->assertSame(3, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(1, InventoryReservation::query()->whereKey($manualHold->id)->whereNull('order_item_id')->count());
        $this->assertSame(1, InventoryReservation::query()->where('product_inventory_id', $f['inventory']->id)->count());

        $validDraft = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, now()->toDateString(), $f['owner']->employee->id, null,
            [new OrderItemData($f['product']->id, 7, '100.00')], (string) Str::uuid(),
        ), $f['owner']);
        app(OrderService::class)->reserveDraft($validDraft, $f['owner']);

        $this->assertSame(10, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(2, InventoryReservation::query()->where('product_inventory_id', $f['inventory']->id)->where('status', 'active')->count());
        $this->assertSame(1, $validDraft->items()->sole()->reservations()->where('status', 'active')->count());
        $this->assertSame(OrderStatus::Reserved, $validDraft->fresh()->status);
    }

    public function test_stock_inventory_cannot_release_an_order_reservation(): void
    {
        [$f, $order] = $this->reserved();
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceReservations::class, ['inventoryId' => $f['inventory']->id, 'manualContext' => true])
            ->call('prepareRelease', $order->items()->first()->reservation->id)->assertForbidden();
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(OrderStatus::Reserved, $order->fresh()->status);
    }

    public function test_audited_transfer_hold_is_not_a_manual_reservation(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $destination = Warehouse::factory()->create(['status' => true]);
        $transfer = app(CreateStockTransfer::class)->handle(new CreateStockTransferData(
            $f['inventory']->warehouse_id, $destination->id, today()->toDateString(),
            [new StockTransferItemData($f['product']->id, 2)], (string) Str::uuid(),
        ), $f['owner']);
        $transfer = app(StockTransferReservationService::class)->reserve($transfer, (string) Str::uuid(), $f['owner']);
        $hold = $transfer->reservations()->sole()->reservation;
        $this->assertFalse(app(ManualStockReservationService::class)->isManual($hold));
        $this->actingAs($f['owner']);
        Livewire::test(WorkspaceReservations::class, ['inventoryId' => $f['inventory']->id, 'manualContext' => true])
            ->assertSee('Transfer Hold')->call('prepareRelease', $hold->id)->assertForbidden();
        $this->assertSame(2, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_staff_cannot_consume_other_allocations_and_manual_release_requires_current_scope_and_permission(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        app(ResponsibilityAssignmentService::class)->create($this->assignmentData($f), $f['owner']);
        $this->balance($f['employee']->id, $f['inventory'], 3, 0);
        $this->balance($f['owner']->employee->id, $f['inventory'], 7, 0);
        foreach (['inventory.view' => 'allow', 'inventory.view_location_balances' => 'allow', 'inventory.reserve' => 'allow', 'inventory.release_reservation' => 'allow', 'inventory.consume_from_all_allocations' => 'deny'] as $key => $effect) {
            EmployeePermissionOverride::query()->create(['employee_id' => $f['employee']->id, 'permission_key' => $key, 'effect' => $effect, 'granted_by_user_id' => $f['owner']->id, 'reason' => 'Manual stock fixture']);
        }
        $actor = $f['employee']->user;
        $service = app(ManualStockReservationService::class);
        $this->assertSame(3, $service->available($actor, $f['inventory']));
        try {
            $service->reserve(new ReserveInventoryData($f['inventory']->id, 4, 'Exceeds owned quantity', (string) Str::uuid()), $actor);
            $this->fail('Expected allocation validation.');
        } catch (ValidationException) {
            $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        }
        $ownerHold = $service->reserve(new ReserveInventoryData($f['inventory']->id, 2, 'Private owner hold', (string) Str::uuid()), $f['owner'])->source;
        $this->assertTrue($service->allowsRelease($actor, $ownerHold));
        $this->actingAs($actor);
        Livewire::test(WorkspaceReservations::class, ['inventoryId' => $f['inventory']->id, 'manualContext' => true])
            ->assertSee('Private owner hold')->call('prepareRelease', $ownerHold->id)
            ->set('reason', 'Current responsible staff releasing temporary hold')->call('confirmRelease')->assertHasNoErrors();
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertSame(3, InventoryAllocationBalance::query()->whereHas('account', fn ($q) => $q->where('employee_id', $f['employee']->id))->sole()->allocated_quantity);
        $ownerBalance = InventoryAllocationBalance::query()->whereHas('account', fn ($q) => $q->where('employee_id', $f['owner']->employee->id))->sole();
        $this->assertSame(7, $ownerBalance->allocated_quantity);
        $this->assertSame(0, $ownerBalance->reserved_quantity);
        $secondHold = $service->reserve(new ReserveInventoryData($f['inventory']->id, 1, 'Permission-protected owner hold', (string) Str::uuid()), $f['owner'])->source;
        app(EmployeePermissionOverrideService::class)->change($f['employee'], 'inventory.release_reservation', EmployeePermissionEffect::Deny, 'Synthetic explicit release denial', $f['owner']);
        $this->assertFalse($service->allowsRelease($actor, $secondHold));
        Livewire::test(WorkspaceReservations::class, ['inventoryId' => $f['inventory']->id, 'manualContext' => true])
            ->call('prepareRelease', $secondHold->id)->assertForbidden();
        $this->assertSame(1, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_b5_inventory_financial_columns_are_independent_owner_configurable_grants(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $actor = $f['employee']->user;
        $this->grantInventoryResponsibility($f['employee'], $f['inventory'], $f['owner']);
        $this->balance($f['employee']->id, $f['inventory'], 4, 0);
        $overrides = app(EmployeePermissionOverrideService::class);
        foreach (['inventory.view', 'inventory.view_location_balances'] as $key) {
            $overrides->change($f['employee'], $key, EmployeePermissionEffect::Allow, 'Synthetic B5 inventory view', $f['owner']);
        }
        $this->actingAs($actor);
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$financial, $history]) {
            foreach (['inventory.view_financials' => $financial, 'purchase.view_cost_history' => $history] as $key => $allow) {
                $overrides->change($f['employee'], $key, $allow ? EmployeePermissionEffect::Allow : EmployeePermissionEffect::Deny, 'Synthetic B5 independent financial grant', $f['owner']);
            }
            $component = Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])
                ->assertSee($f['product']->name)->assertSee('Sellable')->assertSee('View product')->assertSee('View / Release')
                ->assertViewHas('financial', $financial)->assertViewHas('costHistory', $history);
            if ($financial) {
                $component->assertSee('Avg. Cost')->assertSee('Inventory Value');
            } else {
                $component->assertDontSee('Avg. Cost')->assertDontSee('Inventory Value');
            }
            if ($history) {
                $component->assertSee('Latest Cost')->assertSee('Purchase history')->call('purchaseHistory', $f['inventory']->id)->assertSet('history', true);
            } else {
                $component->assertDontSee('Latest Cost')->assertDontSee('Purchase history');
            }
            foreach ([PurchasePermission::Create, PurchasePermission::UpdateDraft, PurchasePermission::Cancel, PurchasePermission::Receive] as $permission) {
                $this->assertFalse(app(PurchaseAuthorization::class)->allows($actor, $permission));
            }
            foreach ([InventoryPermission::Reserve, InventoryPermission::ReleaseReservation, InventoryPermission::AdjustStock, InventoryPermission::ManageAllocations, InventoryPermission::PostOpeningStock] as $permission) {
                $this->assertFalse(app(InventoryAuthorization::class)->allows($actor, $permission, $f['inventory']));
            }
        }
        $overrides->change($f['employee'], 'purchase.view_cost_history', EmployeePermissionEffect::Deny, 'Synthetic cost history revocation', $f['owner']);
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])->call('purchaseHistory', $f['inventory']->id)->assertForbidden();
        $this->assertSame(10, $f['inventory']->fresh()->available_quantity);
        $this->assertSame(0, $f['inventory']->fresh()->reserved_quantity);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_b5_inventory_action_grants_never_replace_scope_or_release_permissions(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $actor = $f['employee']->user;
        $this->grantInventoryResponsibility($f['employee'], $f['inventory'], $f['owner']);
        $this->balance($f['employee']->id, $f['inventory'], 4, 0);
        $overrides = app(EmployeePermissionOverrideService::class);
        foreach (['inventory.view', 'inventory.view_location_balances', 'inventory.reserve', 'inventory.view_financials', 'purchase.view_cost_history'] as $key) {
            $overrides->change($f['employee'], $key, EmployeePermissionEffect::Allow, 'Synthetic B5 scoped action grant', $f['owner']);
        }
        $hidden = ProductInventory::factory()->create(['available_quantity' => 9]);
        $this->actingAs($actor);
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])->assertSee('Reserve stock')
            ->assertDontSee($hidden->product->name)->call('prepareReserve', $f['inventory']->id)->assertSet('detailTab', 'reserve');
        $this->withToken($actor->createToken('Synthetic B5 scope')->plainTextToken);
        $this->getJson('/api/mobile/v1/workspace/inventory/'.$f['inventory']->id)->assertOk()->assertJsonPath('data.fields.sellable_quantity', 10);
        $this->getJson('/api/mobile/v1/workspace/inventory/'.$hidden->id)->assertNotFound();
        // Scope is rechecked at the backend even when financial and action grants remain enabled.
        $this->expectException(ModelNotFoundException::class);
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])->call('purchaseHistory', $hidden->id);
    }

    public function test_b5_financial_grants_cannot_mutate_reservations_or_open_denied_product_urls(): void
    {
        $f = $this->responsibilityFoundation(10, 0);
        $actor = $f['employee']->user;
        $this->grantInventoryResponsibility($f['employee'], $f['inventory'], $f['owner']);
        $this->balance($f['owner']->employee->id, $f['inventory'], 10, 0);
        $hold = app(ManualStockReservationService::class)->reserve(new ReserveInventoryData($f['inventory']->id, 1, 'Synthetic B5 existing hold', (string) Str::uuid()), $f['owner'])->source;
        $overrides = app(EmployeePermissionOverrideService::class);
        foreach (['inventory.view', 'inventory.view_location_balances', 'inventory.view_financials', 'purchase.view_cost_history'] as $key) {
            $overrides->change($f['employee'], $key, EmployeePermissionEffect::Allow, 'Synthetic B5 financial reader', $f['owner']);
        }
        foreach (['inventory.reserve', 'inventory.release_reservation', 'product.view'] as $key) {
            $overrides->change($f['employee'], $key, EmployeePermissionEffect::Deny, 'Synthetic B5 separate action denial', $f['owner']);
        }
        $before = [$f['inventory']->fresh()->getRawOriginal(), InventoryAllocationBalance::query()->get()->toArray(), StockMovement::query()->count()];
        $this->actingAs($actor)->withToken($actor->createToken('Synthetic B5 reader')->plainTextToken);
        $this->getJson('/api/mobile/v1/workspace/reservations/'.$hold->id)->assertOk();
        $this->postJson('/api/mobile/v1/workspace/reservations/'.$hold->id.'/release', ['reason' => 'Forbidden B5 release', 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        // Mobile retains its independently authorized My Responsibility read path.
        $this->getJson('/api/mobile/v1/workspace/products/'.$f['product']->id)->assertOk()->assertJsonMissingPath('data.fields.cost_price');
        $overrides->change($f['employee'], 'responsibility.view_own', EmployeePermissionEffect::Deny, 'Synthetic B5 independent read-path denial', $f['owner']);
        $this->getJson('/api/mobile/v1/workspace/products/'.$f['product']->id)->assertForbidden();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get(ProductResource::getUrl('view', ['record' => $f['product']], panel: 'employee'))->assertForbidden();
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])->assertSee('View product')
            ->assertDontSee('Reserve stock')->call('details', $f['inventory']->id)->assertSet('detailsId', $f['inventory']->id);
        Livewire::test(WorkspaceReservations::class, ['inventoryId' => $f['inventory']->id, 'manualContext' => true])->call('prepareRelease', $hold->id)->assertForbidden();
        Livewire::test(WorkspaceStockTable::class, ['mode' => 'unified'])->call('prepareReserve', $f['inventory']->id)->assertForbidden();
        $this->assertSame($before, [$f['inventory']->fresh()->getRawOriginal(), InventoryAllocationBalance::query()->get()->toArray(), StockMovement::query()->count()]);
    }

    private function reserved(): array
    {
        $f = $this->responsibilityFoundation(10, 0);
        $data = new SaveAndReserveOrderData($f['inventory']->warehouse_id, null, null, today()->toDateString(), $f['owner']->employee->id, null, [new OrderItemData($f['product']->id, 2, '150.00')], (string) Str::uuid());

        return [$f, app(SaveAndReserveOrder::class)->handle($data, $f['owner'])];
    }

    private function balance(int $employeeId, ProductInventory $inventory, int $held, int $reserved): void
    {
        $account = app(InventoryAllocationService::class)->employeeAccount($employeeId);
        InventoryAllocationBalance::query()->create(['account_id' => $account->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => $held, 'reserved_quantity' => $reserved]);
    }
}
