<?php

namespace Tests\Feature\Dashboard;

use App\Enums\EmployeeRole;
use App\Filament\Pages\FinanceWorkspace;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Filament\Widgets\ErpDashboardOverview;
use App\Livewire\Workspaces\Records\EmbeddedCreateOrder;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\TaxInvoice;
use App\Models\Warehouse;
use App\Services\CompanyProfileService;
use App\Services\Dashboard\DashboardTrendSeries;
use App\Services\Navigation\WorkspaceDestination;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class DashboardB77Test extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    public function test_dashboard_success_waits_for_confirmation_and_failed_submission_never_redirects(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $product = Product::factory()->create(['condition' => 'new', 'selling_price' => '300.00']);
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 5, 'reserved_quantity' => 0, 'average_cost' => '100.0000']);
        $form = Livewire::actingAs($owner)->test(EmbeddedCreateOrder::class, ['dashboardAfterSave' => true])
            ->fillForm(['warehouse_id' => $warehouse->id, 'order_date' => now()->toDateString(), 'handled_by_employee_id' => $owner->employee->id,
                'confirm_physical_shipment' => true, 'items' => [['product_id' => $product->id, 'quantity' => 1, 'selling_price' => '300.00']]])
            ->mountAction(TestAction::make('saveAsShipped')->schemaComponent('form-actions', 'content'))->assertActionMounted(TestAction::make('saveAsShipped')->schemaComponent('form-actions', 'content'))->assertNoRedirect();
        $this->assertDatabaseCount('orders', 0);
        $form->call('unmountAction')->assertNoRedirect();
        $this->assertDatabaseCount('orders', 0);
        $form->mountAction(TestAction::make('saveAsShipped')->schemaComponent('form-actions', 'content'))->callMountedAction()->assertHasNoFormErrors()
            ->assertRedirect(SalesWorkspace::getUrl(['tab' => 'orders', 'created' => DB::table('orders')->value('id')]))
            ->assertSet('workspaceFinished', true);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(4, $inventory->fresh()->available_quantity);
        $form->call('create')->assertForbidden();
        $this->assertDatabaseCount('orders', 1);

        Livewire::actingAs($owner)->test(EmbeddedCreateOrder::class, ['dashboardAfterSave' => true])
            ->call('create')->assertHasFormErrors()->assertNoRedirect();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_dashboard_invoice_save_redirects_but_download_and_new_stays_and_replays_do_not_duplicate(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->actingAs($owner);
        app(CompanyProfileService::class)->save([
            'company_name_en' => 'B77 Demo Company', 'address_en' => 'Demo office',
            'trn' => '100000000000001', 'phone' => '+9714000000', 'email' => 'demo@example.test',
        ], $owner);
        $data = [
            'customer_name' => 'Synthetic B77 customer', 'customer_address' => 'Demo address',
            'order_reference' => 'B77-DEMO', 'invoice_date' => '2026-12-07',
            'idempotency_key' => (string) Str::uuid(),
            'title_mode' => 'auto', 'terms_profile' => 'auto', 'include_stamp' => '0', 'payment_status' => 'unpaid',
            'items' => [['description' => 'Demo item', 'quantity' => 1, 'unit_price_including_vat' => '105.00']],
        ];
        $widget = Livewire::test(ErpDashboardOverview::class)->mountAction('createWorkspaceTaxInvoice')
            ->set('mountedActions.0.data', $data)->callMountedAction(arguments: ['downloadAndNew' => false])
            ->assertHasNoActionErrors();
        $invoice = TaxInvoice::query()->sole();
        $widget->assertRedirect(app(WorkspaceDestination::class)->forUrl(TaxInvoiceResource::getUrl(), $invoice->id));
        Livewire::test(ErpDashboardOverview::class)->mountAction('createWorkspaceTaxInvoice')
            ->set('mountedActions.0.data', $data)->callMountedAction(arguments: ['downloadAndNew' => false])->assertHasNoActionErrors();
        $this->assertDatabaseCount('tax_invoices', 1);
        $data['idempotency_key'] = (string) Str::uuid();
        Livewire::test(ErpDashboardOverview::class)->mountAction('createWorkspaceTaxInvoice')
            ->set('mountedActions.0.data', $data)->callMountedAction(arguments: ['downloadAndNew' => true])
            ->assertHasNoActionErrors()->assertNoRedirect()->assertDispatched('tpz-tax-invoice-reopen')->assertFileDownloaded();
        $this->assertDatabaseCount('tax_invoices', 2);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_scoped_sparkline_counts_boundaries_previous_period_and_zero_in_one_query(): void
    {
        $start = CarbonImmutable::parse('2026-12-07 00:00:00', 'Asia/Karachi');
        $end = $start->addDay();
        foreach ([$start->utc()->subSecond(), $start->utc(), $end->utc()->subSecond(), $end->utc()] as $i => $time) {
            Product::factory()->create(['sku' => 'B77-TREND-'.$i, 'created_at' => $time]);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $series = app(DashboardTrendSeries::class)->summarize(Product::query()->select(['id', 'sku'])->where('sku', 'like', 'B77-TREND-%'), 'created_at', $start, $end);
        $this->assertCount(1, DB::getQueryLog());
        $this->assertDoesNotMatchRegularExpression('/^select\\s+(?:"id"|`id`)/i', DB::getQueryLog()[0]['query']);
        DB::disableQueryLog();
        $this->assertSame(2, $series['value']);
        $this->assertSame(2, array_sum($series['series']));
        $this->assertSame('+100%', $series['trend']['label']);
        $zero = app(DashboardTrendSeries::class)->summarize(Product::query()->whereRaw('1=0'), 'created_at', $start, $end);
        $this->assertSame(array_fill(0, 12, 0), $zero['series']);
        $this->assertSame('0%', $zero['trend']['label']);
    }

    public function test_workspace_deep_links_retain_filters_and_open_authorized_tabs(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->actingAs($owner);
        $url = app(WorkspaceDestination::class)->forUrl(OrderResource::getUrl('index', ['status' => 'fulfilled', 'from' => '2026-12-01', 'to' => '2026-12-07']), 123);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('orders', $query['tab']);
        $this->assertSame('fulfilled', $query['status']);
        $this->assertSame('2026-12-01', $query['from']);
        Livewire::withQueryParams($query)->test(SalesWorkspace::class)->assertSet('activeTab', 'orders')->assertSet('createdRecordId', 123)->assertSet('status', 'fulfilled');
        $invoiceUrl = app(WorkspaceDestination::class)->forUrl(TaxInvoiceResource::getUrl(), 321);
        parse_str(parse_url($invoiceUrl, PHP_URL_QUERY), $invoiceQuery);
        Livewire::withQueryParams($invoiceQuery)->test(SalesWorkspace::class)->assertSet('activeTab', 'extra')->assertSee('Tax Invoices');
    }

    public function test_returns_and_finance_native_tabs_preserve_scoped_pages_without_writes(): void
    {
        $this->actingAs($this->responsibilityUser(EmployeeRole::Owner));
        $finance = Livewire::test(FinanceWorkspace::class)->assertSee('Pakistan Office Finance')->assertSee('Data Import')->assertSee('Unavailable');
        $tabs = $finance->viewData('moduleTabs');
        foreach ($tabs as $index => $tab) {
            $finance->call('selectModule', (string) $index)->assertSet('activeModule', (string) $index)->assertSee($tab['label']);
        }
        $returns = Livewire::test(ReturnsQcWorkspace::class)->assertSee('QC Inspection Records')->assertSee('datasets can differ');
        foreach ($returns->viewData('moduleTabs') as $index => $tab) {
            $returns->call('selectModule', (string) $index)->assertSet('activeModule', (string) $index)->assertSee($tab['label']);
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('accounting_journals', 0);
    }

    public function test_dashboard_sparkline_periods_are_real_and_finance_tabs_reject_unknown_modules(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $widget = Livewire::actingAs($owner)->test(ErpDashboardOverview::class);
        foreach (['today', 'week', 'month'] as $period) {
            $widget->set('period', $period)->assertViewHas('reference_kpis', fn ($cards): bool => collect($cards)->every(fn ($card): bool => array_sum($card['series']) === $card['value']));
        }
        Livewire::withQueryParams(['module' => 'not-authorized'])->test(FinanceWorkspace::class)->assertForbidden();
    }
}
