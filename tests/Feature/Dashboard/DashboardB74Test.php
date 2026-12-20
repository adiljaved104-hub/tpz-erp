<?php

namespace Tests\Feature\Dashboard;

use App\Actions\Orders\SaveAsShippedOrder;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\DTOs\Responsibilities\DeactivateResponsibilityAssignmentData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\InvoicePermission;
use App\Enums\OrderPermission;
use App\Enums\WebSalesPermission;
use App\Filament\Pages\CustomizeNavigation;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Widgets\ErpDashboardOverview;
use App\Livewire\EmployeeStockHoldings;
use App\Livewire\InventoryQuickView;
use App\Livewire\Workspaces\Records\EmbeddedCreateCustomerReturn;
use App\Livewire\Workspaces\Records\EmbeddedCreateOrder;
use App\Livewire\Workspaces\Records\EmbeddedCreatePurchase;
use App\Livewire\Workspaces\Records\EmbeddedCreateStockRequest;
use App\Livewire\Workspaces\Records\EmbeddedCreateStockTransfer;
use App\Livewire\WorkspaceStockTable;
use App\Models\InventoryAllocationBalance;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\BusinessTimezone;
use App\Services\Dashboard\EmployeeStockHoldingsReadService;
use App\Services\Inventory\InventoryAllocationBreakdownReadService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Preferences\UserUiPreferenceService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class DashboardB74Test extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    public function test_new_dashboard_is_default_and_legacy_mode_links_cannot_restore_classic(): void
    {
        $this->withoutVite();
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $navigation = app(NavigationPreferenceService::class);
        $preferences = app(UserUiPreferenceService::class);
        $this->actingAs($owner);
        $this->assertTrue($navigation->workspaceModeEnabled($owner));
        $this->get('/management')->assertOk()->assertSee('Recent Activity')->assertSee('Quick Actions')
            ->assertSee('Sales Orders')->assertSeeHtml('tpz-b74-dashboard')->assertDontSeeHtml('class="tpz-interface-switcher"');

        $preferences->put($owner, UserUiPreferenceService::NAVIGATION_WORKSPACE_MODE, []);
        $this->get('/management?mode=classic&view=classic')->assertOk()->assertSee('Recent Activity')->assertSee('Quick Actions');
        $this->get('/admin/dashboard?view=classic')->assertRedirect(route('filament.admin.pages.dashboard'));
        $this->post(route('erp.interface-mode'), ['mode' => 'classic'])->assertRedirect();
        $this->assertSame([], $preferences->get($owner, UserUiPreferenceService::NAVIGATION_WORKSPACE_MODE));
        $this->assertTrue($navigation->workspaceModeEnabled($owner));
        $this->assertTrue(SalesWorkspace::canAccess());
        $this->assertTrue(InventoryWorkspace::canAccess());
        $this->get(CustomizeNavigation::getUrl())->assertOk()->assertDontSee('Enable for me')->assertDontSee('Switch to Classic');
    }

    public function test_restricted_employees_receive_new_dashboard_without_denied_data_or_actions(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        foreach ([EmployeeRole::Manager, EmployeeRole::Staff] as $role) {
            $employee = $this->responsibilityUser($role);
            $overrides = app(EmployeePermissionOverrideService::class);
            foreach ([OrderPermission::View, OrderPermission::Create, InventoryPermission::ViewMovements, InventoryPermission::AdjustStock] as $permission) {
                $overrides->change($employee->employee, $permission->value, EmployeePermissionEffect::Deny, 'Synthetic B7.4 role denial', $owner);
            }
            $employee->refresh();
            $this->assertTrue(app(NavigationPreferenceService::class)->workspaceModeEnabled($employee));
            Livewire::actingAs($employee)->test(ErpDashboardOverview::class)
                ->assertSee('Recent Activity')->assertSee('Quick Actions')->assertSee('No authorized activity available.')
                ->assertDontSee('Create Sales Order')->assertDontSee('Inventory Value')->assertDontSee('Stock Adjustment')
                ->assertViewHas('reference_kpis', fn ($kpis) => ! collect($kpis)->contains('label', 'Sales Orders'))
                ->call('openWorkspaceRecordDialog', 'orders', 'create')->assertForbidden();
        }
        $technician = $this->responsibilityUser(EmployeeRole::Technician);
        $this->actingAs($technician);
        $this->assertFalse(app(NavigationPreferenceService::class)->workspaceModeEnabled($technician));
        $this->assertFalse(ErpDashboardOverview::canView());
    }

    public function test_sales_overview_period_and_financial_visibility_preserve_existing_scopes(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->actingAs($owner);
        $workspace = Livewire::test(SalesWorkspace::class)
            ->assertSee('Active Sales Reservations')
            ->assertSee('Fulfilled Sales Value')
            ->assertViewHas('overviewSalesValue', '0.00')
            ->call('setOverviewPeriod', 'today')
            ->assertSet('from', now(app(BusinessTimezone::class)->name())->toDateString())
            ->assertSet('to', now(app(BusinessTimezone::class)->name())->toDateString())
            ->call('setOverviewPeriod', 'all')
            ->assertSet('from', '')
            ->assertSet('to', '');
        $workspace->call('setOverviewPeriod', 'invalid')->assertForbidden();

        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        Livewire::actingAs($staff)->test(SalesWorkspace::class)
            ->assertDontSee('Fulfilled Sales Value')
            ->assertViewHas('overviewSalesValue', null)
            ->assertViewHas('canSeeOverviewAmounts', false);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_dashboard_quick_actions_mount_existing_forms_without_navigation_or_records(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        app(UserUiPreferenceService::class)->put($owner, UserUiPreferenceService::NAVIGATION_WORKSPACE_MODE, []);
        $this->actingAs($owner);
        $widget = Livewire::test(ErpDashboardOverview::class)->assertSee('Quick Actions');
        foreach (['orders', 'purchases', 'stock-requests', 'stock-transfers', 'customer-returns'] as $module) {
            $widget->call('openWorkspaceRecordDialog', $module, 'create')
                ->assertSet('recordDialogModule', $module)->assertNoRedirect()
                ->call('closeWorkspaceRecordDialog')->assertSet('recordDialogModule', null)->assertNoRedirect();
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_dashboard_additional_quick_links_reuse_sales_forms_and_open_stock_tab(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->actingAs($owner);
        $widget = Livewire::test(ErpDashboardOverview::class)
            ->assertSee('Create Web Sales Order')->assertSee('Create Tax Invoice')
            ->assertSee('Stock Inventory')
            ->assertSeeHtml(InventoryWorkspace::getUrl(['tab' => 'locations']))
            ->mountAction('createWorkspaceWebSale')->assertActionMounted('createWorkspaceWebSale');
        // Filament renders action modals in a separate Livewire partial.
        $webSale = $widget->instance()->getMountedAction();
        $this->assertSame('Save & Confirm', $webSale->getModalSubmitAction()->getLabel());
        $widget->assertSet('mountedActions.0.data.idempotency_key', fn ($key): bool => filled($key));
        $widget->call('unmountAction')
            ->mountAction('createWorkspaceTaxInvoice')->assertActionMounted('createWorkspaceTaxInvoice')
            ->assertSet('mountedActions.0.data.payment_status', 'paid')
            ->assertSet('mountedActions.0.data.idempotency_key', fn ($key): bool => filled($key));
        $invoiceAction = $widget->instance()->getMountedAction();
        $labels = collect($invoiceAction->getModalFooterActions())->map(fn ($action) => $action->getLabel())->all();
        $this->assertContains('Save, Download & New', $labels);
        $this->assertContains('Save Invoice', $labels);
        Livewire::withQueryParams(['tab' => 'locations'])->test(InventoryWorkspace::class)
            ->assertSet('activeTab', 'locations');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tax_invoices', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_dashboard_additional_quick_links_respect_create_permissions(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        foreach ([WebSalesPermission::Create, InvoicePermission::Create] as $permission) {
            app(EmployeePermissionOverrideService::class)->change($staff->employee, $permission->value, EmployeePermissionEffect::Deny, 'Synthetic B7.5 denial', $owner);
        }
        Livewire::actingAs($staff->fresh())->test(ErpDashboardOverview::class)
            ->assertDontSee('Create Web Sales Order')->assertDontSee('Create Tax Invoice')
            ->assertActionHidden('createWorkspaceWebSale')->assertActionHidden('createWorkspaceTaxInvoice');
    }

    public function test_dashboard_rejects_arbitrary_module_or_operation(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        Livewire::actingAs($owner)->test(ErpDashboardOverview::class)
            ->call('openWorkspaceRecordDialog', 'arbitrary-component', 'create')->assertForbidden();
    }

    public function test_embedded_order_submits_through_original_shipped_path_and_emits_refresh_without_redirect(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $main = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $product = Product::factory()->create(['condition' => 'new', 'selling_price' => '300.00']);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $main->id, 'available_quantity' => 5, 'reserved_quantity' => 0, 'average_cost' => '100.0000']);
        Livewire::actingAs($owner)->test(EmbeddedCreateOrder::class)->assertDontSee('Save Draft')
            ->fillForm(['warehouse_id' => $main->id, 'order_date' => now()->toDateString(), 'handled_by_employee_id' => $owner->employee->id,
                'confirm_physical_shipment' => true, 'items' => [['product_id' => $product->id, 'quantity' => 1, 'selling_price' => '300.00']]])
            ->call('create')->assertHasNoFormErrors()->assertNoRedirect()
            ->assertDispatched('workspace-record-page-finished')->assertDispatched('workspace-records-updated');
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(4, $inventory->fresh()->available_quantity);
        $this->assertDatabaseCount('order_fulfillments', 1);
    }

    public function test_main_holdings_are_dynamic_reconcile_without_double_counting_and_exclude_other_locations(): void
    {
        [$owner, $a, $b, $inventory, $hidden] = $this->holdingsFixture();
        $service = app(EmployeeStockHoldingsReadService::class);
        $cards = $service->cards($owner)->keyBy('employee_id');
        $this->assertSame(6, $cards[$a->employee->id]['allocated']);
        $this->assertSame(2, $cards[$a->employee->id]['reserved']);
        $this->assertSame(4, $cards[$a->employee->id]['available']);
        $this->assertSame(4, $cards[$b->employee->id]['allocated']);
        $this->assertSame(10, $cards->sum('allocated'));
        $this->assertSame(10, $inventory->fresh()->available_quantity);
        $this->assertTrue(app(InventoryAllocationBreakdownReadService::class)->forInventory($owner, $inventory)['reconciled']);
        Livewire::actingAs($owner)->test(EmployeeStockHoldings::class)->assertSee($inventory->product->sku)
            ->assertDontSee($hidden->product->sku)->set('search', 'no-such-product')->assertSee('No holdings within your authorized scope.');
    }

    public function test_shared_product_holders_are_visible_but_unrelated_inventory_and_financials_are_not(): void
    {
        [$owner, $a, $b, $inventory, $hidden] = $this->holdingsFixture();
        $this->grantInventoryResponsibility($a->employee, $inventory, $owner);
        $this->allow($owner, $a, InventoryPermission::View);
        $this->allow($owner, $a, InventoryPermission::ViewLocationBalances);
        $a->refresh();
        $cards = app(EmployeeStockHoldingsReadService::class)->cards($a)->keyBy('employee_id');
        $this->assertSame(6, $cards[$a->employee->id]['allocated']);
        $this->assertSame(4, $cards[$b->employee->id]['allocated']);
        Livewire::actingAs($a)->test(EmployeeStockHoldings::class, ['employeeId' => $b->employee->id])
            ->assertSee($inventory->product->sku)->assertDontSee($hidden->product->sku)->assertDontSee('Avg. Cost');
        try {
            Livewire::test(InventoryQuickView::class, ['inventoryId' => $hidden->id]);
            $this->fail('Unrelated inventory was exposed');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(10, $inventory->fresh()->available_quantity);
    }

    public function test_ended_responsibility_and_revoked_permission_reject_holdings(): void
    {
        [$owner, $a, $b, $inventory] = $this->holdingsFixture();
        $this->grantInventoryResponsibility($a->employee, $inventory, $owner);
        $this->allow($owner, $a, InventoryPermission::View);
        $this->allow($owner, $a, InventoryPermission::ViewLocationBalances);
        $a->refresh();
        $assignment = ResponsibilityAssignment::query()->where('employee_id', $a->employee->id)->firstOrFail();
        app(ResponsibilityAssignmentService::class)->deactivate(
            $assignment, new DeactivateResponsibilityAssignmentData('Synthetic scope ended'), $owner,
        );
        $remaining = app(EmployeeStockHoldingsReadService::class)->cards($a);
        $this->assertCount(1, $remaining);
        $this->assertSame($a->employee->id, $remaining->first()['employee_id']);
        Livewire::actingAs($a)->test(EmployeeStockHoldings::class, ['employeeId' => $b->employee->id])->assertForbidden();
        app(EmployeePermissionOverrideService::class)->change($a->employee, InventoryPermission::ViewLocationBalances->value, EmployeePermissionEffect::Deny, 'Synthetic denial', $owner);
        Livewire::actingAs($a->fresh())->test(EmployeeStockHoldings::class)->assertForbidden();
    }

    public function test_quick_view_opens_for_selected_location_independently_from_product_details(): void
    {
        [$owner, $a, $b, $inventory, $other] = $this->holdingsFixture();
        $this->actingAs($owner);
        Livewire::test(WorkspaceStockTable::class)->call('details', $inventory->id)
            ->call('quickView', $inventory->id)->assertSet('detailsId', $inventory->id)->assertSet('quickViewId', $inventory->id)
            ->assertSee('Inventory — Quick View')->assertSee('Employee allocations')
            ->call('closeQuickView')->assertSet('quickViewId', null)->assertSet('detailsId', $inventory->id)
            ->call('quickView', $other->id)->assertSet('quickViewId', $other->id);
        Livewire::test(InventoryQuickView::class, ['inventoryId' => $inventory->id])
            ->assertViewHas('row', fn ($r) => $r->id === $inventory->id && $r->available_quantity === 10 && $r->reserved_quantity === 3);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_dashboard_refresh_retains_period_and_uses_new_real_allocations(): void
    {
        [$owner, $a, $b, $inventory] = $this->holdingsFixture();
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $this->actingAs($owner);
        $widget = Livewire::test(ErpDashboardOverview::class)->call('setPeriod', 'week');
        InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)->whereHas('account', fn ($q) => $q->where('employee_id', $a->employee->id))->update(['allocated_quantity' => 7]);
        $widget->dispatch('workspace-records-updated')->assertSet('period', 'week')
            ->assertViewHas('employee_holdings', fn ($cards) => $cards->firstWhere('employee_id', $a->employee->id)['allocated'] === 7);
    }

    public function test_embedded_purchase_creates_through_original_service_and_refreshes_without_navigation(): void
    {
        [$owner, $a, $b, $inventory] = $this->holdingsFixture();
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $supplier = Supplier::factory()->create();
        Livewire::actingAs($owner)->test(EmbeddedCreatePurchase::class)
            ->fillForm(['supplier_id' => $supplier->id, 'warehouse_id' => $inventory->warehouse_id,
                'purchase_date' => now()->toDateString(), 'handled_by_employee_id' => $owner->employee->id,
                'items' => [['product_id' => $inventory->product_id, 'ordered_quantity' => 1, 'unit_cost' => '100.00']]])
            ->call('create')->assertHasNoFormErrors()->assertNoRedirect()->assertDispatched('workspace-records-updated');
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_embedded_stock_request_preserves_request_only_semantics_and_emits_refresh(): void
    {
        [$owner, $a, $b, $inventory] = $this->holdingsFixture();
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        Livewire::actingAs($owner)->test(EmbeddedCreateStockRequest::class)
            ->fillForm(['purpose' => 'permanent_transfer', 'reason' => 'Synthetic normal stock request',
                'items' => [['product_inventory_id' => $inventory->id, 'quantity' => 1]]])
            ->call('create')->assertHasNoFormErrors()->assertNoRedirect()->assertDispatched('workspace-records-updated');
        $this->assertDatabaseCount('stock_requests', 1);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(10, $inventory->fresh()->available_quantity);
    }

    public function test_embedded_transfer_keeps_original_draft_and_dispatch_options_without_moving_stock_on_create(): void
    {
        [$owner, $a, $b, $inventory, $other] = $this->holdingsFixture();
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        Livewire::actingAs($owner)->test(EmbeddedCreateStockTransfer::class)
            ->assertSee('Create & Ship')->assertSee('Create & Reserve')
            ->fillForm(['source_warehouse_id' => $inventory->warehouse_id, 'destination_warehouse_id' => $other->warehouse_id,
                'transfer_date' => now()->toDateString(), 'handled_by_employee_id' => $owner->employee->id,
                'items' => [['product_id' => $inventory->product_id, 'quantity' => 1]]])
            ->call('create')->assertHasNoFormErrors()->assertNoRedirect()->assertDispatched('workspace-records-updated');
        $this->assertDatabaseHas('stock_transfers', ['status' => 'draft']);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_embedded_customer_return_preserves_pending_option_and_original_workflow(): void
    {
        [$owner, $a, $b, $inventory] = $this->holdingsFixture();
        $inventory->product->update(['condition' => 'new']);
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $order = app(SaveAsShippedOrder::class)->handle(new SaveAndReserveOrderData(
            warehouseId: $inventory->warehouse_id, platformId: null, externalOrderNumber: null,
            orderDate: now()->toDateString(), handledByEmployeeId: $owner->employee->id, notes: null,
            items: [new OrderItemData(productId: $inventory->product_id, quantity: 1, sellingPrice: '300.00', allocationSources: [app(InventoryAllocationService::class)->employeeAccount($a->employee->id)->id => 1])],
            idempotencyKey: (string) str()->uuid(),
        ), $owner);
        Livewire::actingAs($owner)->test(EmbeddedCreateCustomerReturn::class)
            ->assertSee('Save Pending')
            ->fillForm(['order_id' => $order->id, 'receiving_warehouse_id' => $inventory->warehouse_id, 'physical_received' => false,
                'items' => [['order_fulfillment_item_id' => $order->fulfillment->items()->sole()->id, 'quantity' => 1, 'return_reason' => 'other']]])
            ->call('savePending')->assertHasNoFormErrors()->assertNoRedirect()->assertDispatched('workspace-records-updated');
        $this->assertDatabaseCount('customer_returns', 1);
        $this->assertSame(9, $inventory->fresh()->available_quantity);
    }

    public function test_employee_cards_use_one_grouped_query_without_per_employee_ledger_reads(): void
    {
        [$owner] = $this->holdingsFixture();
        $service = app(EmployeeStockHoldingsReadService::class);
        $service->cards($owner); // Warm the existing permission resolver.
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $cards = $service->cards($owner);
            $queries = DB::getQueryLog();
            $this->assertCount(2, $cards);
            $this->assertCount(1, $queries);
            $this->assertStringContainsString('SUM(allocated_quantity)', $queries[0]['query']);
        } finally {
            DB::disableQueryLog();
        }
    }

    private function holdingsFixture(): array
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $a = $this->responsibilityUser(EmployeeRole::Staff);
        $b = $this->responsibilityUser(EmployeeRole::Staff);
        $main = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $inventory = ProductInventory::factory()->create(['warehouse_id' => $main->id, 'available_quantity' => 10, 'reserved_quantity' => 3, 'average_cost' => '100.0000']);
        $other = ProductInventory::factory()->create(['warehouse_id' => Warehouse::factory(), 'available_quantity' => 40, 'reserved_quantity' => 0]);
        foreach ([[$a, $inventory, 6, 2], [$b, $inventory, 4, 1], [$b, $other, 40, 0]] as [$holder, $row, $allocated, $reserved]) {
            InventoryAllocationBalance::query()->create(['account_id' => app(InventoryAllocationService::class)->employeeAccount($holder->employee->id)->id,
                'product_inventory_id' => $row->id, 'allocated_quantity' => $allocated, 'reserved_quantity' => $reserved]);
        }

        return [$owner, $a, $b, $inventory, $other];
    }

    private function allow($owner, $user, InventoryPermission $permission): void
    {
        app(EmployeePermissionOverrideService::class)->change($user->employee, $permission->value, EmployeePermissionEffect::Allow, 'Synthetic B7.4 scope fixture', $owner);
    }
}
