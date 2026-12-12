<?php

namespace Tests\Feature\Navigation;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InvoicePermission;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\QuotationPermission;
use App\Filament\Pages\MarketplaceOperations;
use App\Filament\Pages\SalesWorkspace;
use App\Livewire\OperationalResourceTable;
use App\Livewire\WorkspaceReservations;
use App\Livewire\Workspaces\Records\EmbeddedCreateCustomerReturn;
use App\Livewire\Workspaces\Records\EmbeddedEditQuotation;
use App\Livewire\Workspaces\Records\EmbeddedViewOrder;
use App\Livewire\Workspaces\Records\EmbeddedViewQuotation;
use App\Livewire\Workspaces\Records\EmbeddedViewSalesReservation;
use App\Livewire\Workspaces\Records\EmbeddedViewTaxInvoice;
use App\Livewire\Workspaces\Records\EmbeddedViewWebSalesOrder;
use App\Models\EmployeePermissionOverride;
use App\Models\InventoryReservation;
use App\Models\MarketplaceMonitorObservation;
use App\Models\OrderFulfillment;
use App\Models\ProductMarketplaceListing;
use App\Services\CompanyProfileService;
use App\Services\Invoices\TaxInvoiceService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Orders\OrderService;
use App\Services\Quotations\QuotationService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;
use TypeError;

class WorkspaceRecordDialogRuntimeTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    public function test_filament_cancel_customization_must_return_an_action_not_true(): void
    {
        $this->assertInstanceOf(Action::class, Action::make('safe')->modalCancelAction(fn (Action $action) => $action->label('Back to Workspace'))->getModalCancelAction());
        $this->assertNull(Action::make('hidden')->modalCancelAction(false)->getModalCancelAction());
        $this->expectException(TypeError::class);
        Action::make('regression')->modalCancelAction(fn () => true)->getModalCancelAction();
    }

    public function test_real_order_web_sale_and_reservation_dialogs_mount_render_and_close_without_mutations(): void
    {
        $f = $this->responsibilityFoundation(10, 1);
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($f['owner'], true);
        $makeOrder = fn () => app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, now()->toDateString(), $f['owner']->employee->id,
            'Synthetic runtime dialog regression', [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid(),
        ), $f['owner']);
        $order = $makeOrder();
        $web = $makeOrder();
        $web->forceFill(['web_sales_channel' => 'whatsapp', 'customer_name' => 'Synthetic runtime customer', 'customer_phone' => '0000000000'])->save();
        $reservation = InventoryReservation::factory()->create([
            'product_inventory_id' => $f['inventory']->id, 'product_id' => $f['product']->id,
            'warehouse_id' => $f['inventory']->warehouse_id, 'order_item_id' => $order->items()->firstOrFail()->id,
            'converted_order_id' => $order->id,
            'reserved_by_user_id' => $f['owner']->id,
        ]);
        $f['product']->update(['name' => 'CHANGED CATALOG MUST NOT REPLACE ORDER SNAPSHOT']);
        $before = DB::table('product_inventories')->where('id', $f['inventory']->id)->first();
        foreach ([['orders', $order, EmbeddedViewOrder::class], ['web-sales-orders', $web, EmbeddedViewWebSalesOrder::class],
            ['sales-reservations', $reservation, EmbeddedViewSalesReservation::class]] as [$module, $record, $component]) {
            $workspace = Livewire::test(SalesWorkspace::class)->set('activeTab', 'orders')->set('search', 'retained-search')
                ->call('openWorkspaceRecordDialog', $module, 'process', $record->id)
                ->assertOk()->assertSet('recordDialogId', $record->id)->assertActionMounted('workspaceRecordDialog')
                ->assertNoRedirect();
            // Filament renders mounted actions through a separate partial request.
            // Exercise its cancel-action contract explicitly, then render the real
            // nested record component instead of asserting only registration.
            $cancel = $workspace->instance()->getAction('workspaceRecordDialog')->getModalCancelAction();
            $this->assertInstanceOf(Action::class, $cancel);
            $this->assertSame('Back to Workspace', $cancel->getLabel());
            $rendered = Livewire::test($component, ['record' => $record->id])->assertOk()->assertSee($record->reference)
                ->assertDontSee('CHANGED CATALOG MUST NOT REPLACE ORDER SNAPSHOT')->assertNoRedirect();
            if ($module !== 'sales-reservations') {
                $rendered->assertSeeInOrder(['Order Items', 'Order Summary', 'Additional Information'])->assertSee('Payment &amp; Fulfillment', false)
                    ->assertSee('tpz-record-context', false)->assertSee('Recorded Order Timeline');
                $recordedTotals = Str::between($rendered->html(), 'aria-label="Order Summary"', '</dl>');
                $this->assertStringNotContainsString('Not recorded', $recordedTotals);
                $this->assertStringContainsString('AED 150.00', $recordedTotals);
            }
            if ($module === 'orders') {
                $rendered->assertSee('Order Summary')->assertSee('Recorded VAT');
            }
            if ($module === 'sales-reservations') {
                $rendered->assertSeeInOrder(['Recorded reservation quantities', 'Customer Information', 'Delivery & Order Information', 'Reserved Items'])
                    ->assertSee('Related Sales Order')->assertSee('View Order')->assertSee('tpz-native-sales-document', false)
                    ->assertDontSee('Convert to Order');
            }
            $workspace->call('closeWorkspaceRecordDialog')->assertSet('recordDialogId', null)
                ->assertSet('activeTab', 'orders')->assertSet('search', 'retained-search')->assertNoRedirect();
        }
        $native = Livewire::test(SalesWorkspace::class)->call('openOrderQuickView', 'orders', $order->id)
            ->call('openSalesRecord', 'orders', $order->id)->assertSet('quickViewOrderId', null)
            ->assertSet('recordDialogId', $order->id)->assertNoRedirect();
        $this->assertCount(1, $native->get('mountedActions'));
        Livewire::test(WorkspaceReservations::class, ['salesOnly' => true, 'includeIndependentSalesHolds' => true])
            ->assertOk()->assertSee('Total Reservations')->assertSee('sales-workspace-linked-order', false)
            ->assertDontSee('/admin/orders/'.$order->id, false)->call('selectStatus', 'active')->assertOk();
        $native->call('openSalesRecord', 'webSales', $web->id)->assertSet('recordDialogModule', 'web-sales-orders');
        $this->assertCount(1, $native->get('mountedActions'));
        $this->assertEquals($before, DB::table('product_inventories')->where('id', $f['inventory']->id)->first());
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_marketplace_tables_and_observation_history_are_read_only_and_filter_unknown_separately(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        foreach (['yes', 'no', 'unknown'] as $state) {
            $listing = ProductMarketplaceListing::query()->create([
                'product_id' => $f['product']->id, 'marketplace_platform_id' => $f['platform']->id,
                'marketplace_identifier' => 'SYNTHETIC-'.$state, 'listing_sku' => 'SYNTHETIC-'.$state,
                'listing_title' => 'Synthetic listing', 'monitor_enabled' => true,
            ]);
            $listing->forceFill(['featured_offer_state' => $state])->save();
            MarketplaceMonitorObservation::query()->create([
                'listing_id' => $listing->id, 'source' => 'synthetic', 'listing_active_state' => 'yes',
                'featured_offer_state' => $state, 'observed_at' => now(), 'safe_error' => 'DO-NOT-EXPOSE-RAW-SOURCE',
            ]);
        }
        $page = Livewire::test(MarketplaceOperations::class)->assertOk()->assertSee('Activity History')
            ->assertViewHas('monitoredListings', fn ($rows): bool => $rows->total() === 3)
            ->set('listingOffer', 'unknown')->assertOk()
            ->assertViewHas('monitoredListings', fn ($rows): bool => $rows->total() === 1 && $rows->first()->featured_offer_state === 'unknown')
            ->assertViewHas('monitoringHistory', fn ($rows): bool => $rows->total() === 1 && $rows->first()->featured_offer_state === 'unknown')
            ->assertDontSee('DO-NOT-EXPOSE-RAW-SOURCE');
        $page->call('setPage', 2, 'listings-page')->set('listingSearch', 'SYNTHETIC-unknown')
            ->assertSet('paginators.listings-page', 1)->assertOk();
        $this->assertDatabaseCount('marketplace_monitor_observations', 3);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_web_sale_edit_uses_the_original_action_inline_and_preserves_stock_and_snapshots(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $order = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, today()->toDateString(), $f['owner']->employee->id,
            'Synthetic inline edit fixture', [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid(),
        ), $f['owner']);
        $order->forceFill(['web_sales_channel' => 'whatsapp', 'customer_name' => 'Before edit', 'customer_phone' => '0000000000'])->save();
        $stock = $f['inventory']->fresh()->getAttributes();
        $items = $order->items()->get()->toArray();
        $this->assertTrue(EmbeddedViewWebSalesOrder::canEditWorkspaceRecord($order));
        $panel = Livewire::test(EmbeddedViewWebSalesOrder::class, ['record' => $order->id, 'workspaceEditRequested' => true])
            ->call('startWorkspaceEdit')->assertActionMounted('editWebSale')->assertOk()
            ->assertSee('Edit Web Sale')->assertSee('wire:submit="callMountedAction"', false)
            ->assertNoRedirect();
        $this->assertStringNotContainsString('wire:partial="action-modals"', $panel->html());
        $panel->call('unmountAction')->assertOk()->assertSee('Order Details')->assertNoRedirect();
        $panel->callAction('editWebSale', data: [
            'customer_name' => 'After authorized edit', 'customer_phone' => '0000000000',
            'customer_address' => 'Synthetic address', 'notes' => 'Synthetic updated notes',
        ])->assertHasNoActionErrors()->assertSee('After authorized edit')->assertNoRedirect();
        $this->assertSame('After authorized edit', $order->fresh()->customer_name);
        $this->assertSame($stock, $f['inventory']->fresh()->getAttributes());
        $this->assertSame($items, $order->items()->get()->toArray());
        $this->assertDatabaseCount('stock_movements', 0);
        $workspace = Livewire::test(SalesWorkspace::class)->set('search', 'retained-search')
            ->call('openSalesRecord', 'webSales', $order->id, true)->assertSet('recordDialogEditRequested', true)
            ->call('closeWorkspaceRecordDialog')->assertSet('recordDialogEditRequested', false)
            ->assertSet('search', 'retained-search')->assertNoRedirect();
        $this->assertSame([], $workspace->get('mountedActions'));
    }

    public function test_standard_amendment_renders_inline_and_stale_edit_requests_are_rejected(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $order = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, $f['platform']->id, null, today()->toDateString(), $f['owner']->employee->id,
            'Synthetic native amendment', [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid(),
        ), $f['owner']);
        $order = app(OrderService::class)->reserveDraft($order, $f['owner']);
        $before = $f['inventory']->fresh()->getAttributes();
        $movements = DB::table('stock_movements')->count();
        $panel = Livewire::test(EmbeddedViewOrder::class, ['record' => $order->id])
            ->call('startWorkspaceEdit')->assertActionMounted('amendOrder')->assertSee('Edit Sales Order')
            ->assertSee('Reason for amendment')->assertNoRedirect();
        $this->assertStringNotContainsString('wire:partial="action-modals"', $panel->html());
        $panel->call('unmountAction')->assertSee('Order Details')->assertNoRedirect();
        $this->assertSame($before, $f['inventory']->fresh()->getAttributes());
        $this->assertSame($movements, DB::table('stock_movements')->count());
        // Simulate a state transition in this disposable fixture between View and Edit.
        DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']);
        $panel->call('startWorkspaceEdit')->assertForbidden();
        $this->assertSame($movements, DB::table('stock_movements')->count());
    }

    public function test_unauthorized_employee_cannot_mount_an_out_of_scope_order_dialog(): void
    {
        $f = $this->responsibilityFoundation();
        $order = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, today()->toDateString(), $f['owner']->employee->id,
            'Out-of-scope synthetic order', [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid(),
        ), $f['owner']);
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        $this->actingAs($staff);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->expectException(ModelNotFoundException::class);
        Livewire::test(SalesWorkspace::class)->call('openWorkspaceRecordDialog', 'orders', 'process', $order->id);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_quotation_view_edit_and_invoice_processing_render_native_actions(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(CompanyProfileService::class)->save([
            'company_name_en' => 'Synthetic dialog company', 'address_en' => 'Demo office',
            'trn' => '100000000000001', 'phone' => '+9714000000', 'email' => 'demo@example.test',
        ], $f['owner']);
        $items = [['product_id' => $f['product']->id, 'description' => 'Historical synthetic description',
            'quantity' => 1, 'unit_price_including_vat' => '105.00', 'discount_amount' => '0.00', 'vat_rate' => '5.0000']];
        $quote = app(QuotationService::class)->create([
            'warehouse_id' => $f['inventory']->warehouse_id, 'document_type' => 'quotation',
            'quotation_date' => today()->toDateString(), 'valid_until' => today()->addDays(14)->toDateString(),
            'customer_name' => 'Synthetic customer', 'customer_address' => 'Demo address',
            'idempotency_key' => (string) Str::uuid(), 'items' => $items,
        ], $f['owner']);
        $invoice = app(TaxInvoiceService::class)->create([
            'customer_name' => 'Synthetic customer', 'customer_address' => 'Demo address',
            'invoice_date' => today()->toDateString(), 'order_reference' => 'SYNTHETIC-RUNTIME',
            'idempotency_key' => (string) Str::uuid(), 'title_mode' => 'auto', 'terms_profile' => 'auto',
            'include_stamp' => '0', 'payment_status' => 'unpaid', 'items' => $items,
        ], $f['owner']);
        $quoteBefore = $quote->fresh()->toArray();
        $invoiceBefore = $invoice->fresh()->toArray();
        Livewire::test(SalesWorkspace::class)->set('activeTab', 'quotations')
            ->set('quotationSearch', 'Historical synthetic')->assertOk()->assertSee($quote->reference)
            ->assertViewHas('quotationMetrics', fn ($metrics): bool => $metrics[0]['value'] === '1');
        Livewire::test(EmbeddedViewQuotation::class, ['record' => $quote->id])->assertOk()
            ->assertSee($quote->reference)->callAction('edit')->assertNoRedirect()
            ->assertDispatched('workspace-record-page-open', module: 'quotations', operation: 'edit', recordId: $quote->id);
        Livewire::test(EmbeddedEditQuotation::class, ['record' => $quote->id])->assertOk()->assertSee('Save');
        Livewire::test(SalesWorkspace::class)->set('activeTab', 'quotations')->set('quotationCustomer', 'Synthetic customer')
            ->assertSee($quote->reference)->call('exportQuotationPage')->assertFileDownloaded('quotations-current-page.csv');
        $workspace = Livewire::test(SalesWorkspace::class)->set('activeTab', 'quotations')->set('quotationSearch', 'retained')
            ->call('openWorkspaceRecordDialog', 'quotations', 'process', $quote->id)
            ->call('openWorkspaceRecordDialog', 'quotations', 'edit', $quote->id)
            ->assertSet('recordDialogOperation', 'edit')->assertSet('quotationSearch', 'retained')->assertNoRedirect();
        $this->assertCount(1, $workspace->get('mountedActions'));
        Livewire::test(EmbeddedViewTaxInvoice::class, ['record' => $invoice->id])->assertOk()->assertSee($invoice->invoice_number)
            ->assertSee('Invoice Information')->assertSee('Status &amp; Payment', false)->assertSee('Related Records')->assertSee('Activity &amp; History', false);
        $table = Livewire::test(OperationalResourceTable::class, ['module' => 'tax-invoices'])
            ->assertViewHas('invoiceMetrics', fn ($metrics): bool => (int) $metrics->total === 1 && (int) $metrics->unpaid === 1 && (int) $metrics->paid === 0)
            ->mountTableAction('workspace_process', $invoice)->assertOk()->assertNoRedirect();
        Livewire::test(OperationalResourceTable::class, ['module' => 'tax-invoices'])->call('exportInvoicePage')->assertFileDownloaded('tax-invoices-current-page.csv');
        $this->assertInstanceOf(Action::class, $table->instance()->getTable()->getFlatRecordActions()['workspace_process']->getModalCancelAction());
        $this->assertSame($quoteBefore, $quote->fresh()->toArray());
        $this->assertSame($invoiceBefore, $invoice->fresh()->toArray());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_native_document_exports_do_not_grant_employee_export_permissions(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        foreach ([QuotationPermission::Export, InvoicePermission::Export, OrderPermission::Export] as $permission) {
            EmployeePermissionOverride::query()->create([
                'employee_id' => $staff->employee->id,
                'permission_key' => $permission->value,
                'effect' => EmployeePermissionEffect::Deny,
                'granted_by_user_id' => $owner->id,
                'reason' => 'Synthetic explicit export denial',
            ]);
        }
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($staff->employee->id);
        $this->actingAs($staff);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(SalesWorkspace::class)->set('activeTab', 'quotations')->call('exportQuotationPage')->assertForbidden();
        Livewire::test(OperationalResourceTable::class, ['module' => 'tax-invoices'])->call('exportInvoicePage')->assertForbidden();
        foreach (['orders', 'webSales'] as $tab) {
            Livewire::test(SalesWorkspace::class)->set('activeTab', $tab)->call('exportSalesPage')->assertForbidden();
        }
    }

    public function test_authorized_sales_exports_use_filtered_pages_without_inventory_writes(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $order = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, today()->toDateString(), $f['owner']->employee->id,
            'Synthetic CSV presentation', [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid(),
        ), $f['owner']);
        Livewire::test(SalesWorkspace::class)->set('activeTab', 'orders')->set('search', $order->reference)
            ->call('exportSalesPage')->assertFileDownloaded('sales-orders-current-page.csv');
        $order->forceFill(['web_sales_channel' => 'whatsapp'])->save();
        Livewire::test(SalesWorkspace::class)->set('activeTab', 'webSales')->set('search', $order->reference)
            ->call('exportSalesPage')->assertFileDownloaded('web-sales-current-page.csv');
        Livewire::test(WorkspaceReservations::class, ['salesOnly' => true, 'includeIndependentSalesHolds' => true])
            ->set('dateFrom', '2026-12-10')->set('dateTo', '2026-12-01')->call('applyFilters')->assertHasErrors(['dateTo'])
            ->call('resetFilters')->assertSet('dateFrom', '')->assertSet('dateTo', '');
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_compact_shipped_editor_keeps_reason_required_and_does_not_rewrite_history(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $order = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, today()->toDateString(), $f['owner']->employee->id,
            'Synthetic shipped editor UI', [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid(),
        ), $f['owner']);
        // Disposable UI fixture only: no shipping or stock mutation service is called.
        $order->forceFill(['status' => OrderStatus::Fulfilled, 'web_sales_channel' => 'whatsapp', 'reserved_at' => now()])->save();
        $fulfillment = OrderFulfillment::query()->create([
            'order_id' => $order->id, 'reference' => 'SYNTHETIC-UI-'.Str::uuid(),
            'movement_group' => Str::uuid(), 'idempotency_key' => Str::uuid(),
            'fulfilled_by_user_id' => $f['owner']->id, 'fulfilled_at' => now(),
        ]);
        $shipmentBefore = $fulfillment->fresh()->getAttributes();
        $stockBefore = $f['inventory']->fresh()->getAttributes();
        $itemsBefore = $order->items()->get()->toArray();
        $panel = Livewire::test(EmbeddedViewWebSalesOrder::class, ['record' => $order->id])
            ->call('startWorkspaceEdit')->assertActionMounted('postShipmentCorrection')
            ->assertSee('data-native-sales-editor', false)->assertSee('Selling Prices (locked quantities)')
            ->assertSee('Reason for correction')->assertSee('snapshots will not be rewritten')->assertNoRedirect();
        $panel->set('mountedActions.0.data.reason', '')->callMountedAction()->assertHasActionErrors(['reason' => 'required']);
        $this->assertSame($shipmentBefore, $fulfillment->fresh()->getAttributes());
        $this->assertSame($stockBefore, $f['inventory']->fresh()->getAttributes());
        $this->assertSame($itemsBefore, $order->items()->get()->toArray());
        $this->assertDatabaseCount('tax_invoices', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_native_return_handoff_retains_source_and_rejects_unfulfilled_sources(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $order = app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, today()->toDateString(), $f['owner']->employee->id,
            'Synthetic return presentation', [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid(),
        ), $f['owner']);
        Livewire::test(SalesWorkspace::class)->call('openWorkspaceRecordDialog', 'customer-returns', 'create', null, false, $order->id)->assertForbidden();
        // UI-only fixture: no fulfillment operation or inventory write is performed.
        $order->forceFill(['status' => OrderStatus::Fulfilled, 'web_sales_channel' => 'whatsapp'])->save();
        Livewire::test(EmbeddedViewWebSalesOrder::class, ['record' => $order->id])->callAction('createReturn')->assertNoRedirect()
            ->assertDispatched('workspace-record-page-open', module: 'customer-returns', operation: 'create', sourceOrderId: $order->id);
        Livewire::test(EmbeddedCreateCustomerReturn::class, ['sourceOrderId' => $order->id])
            ->assertOk()->assertSet('data.order_id', $order->id)->assertSee('Save Pending')->assertNoRedirect();
        $this->assertDatabaseCount('customer_returns', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
