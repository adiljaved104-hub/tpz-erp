<?php

namespace Tests\Feature\Dashboard;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeePermissionEffect;
use App\Enums\OrderPermission;
use App\Enums\WebSalesPermission;
use App\Filament\Widgets\ErpDashboardOverview;
use App\Models\EmployeePermissionOverride;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Services\Dashboard\DashboardSalesOverview;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class ResponsiveDashboardTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    private function fixture(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $this->responsibilityFoundation(50);
    }

    private function order(array $f, int $units, string $status = 'draft', bool $web = false, string $date = '2026-12-15'): Order
    {
        $order = Order::query()->create([
            'reference' => 'UI-'.Str::uuid(), 'source' => 'manual', 'status' => $status,
            'warehouse_id' => $f['inventory']->warehouse_id, 'marketplace_platform_id' => $f['platform']->id,
            'web_sales_channel' => $web ? 'website' : null, 'order_date' => $date,
            'subtotal' => $units * 100, 'discount_total' => 0, 'vat_total' => 0,
            'grand_total' => $units * 100, 'idempotency_key' => (string) Str::uuid(), 'created_by_user_id' => $f['owner']->id,
        ]);
        $order->items()->create(['product_id' => $f['product']->id, 'product_name' => $f['product']->name,
            'sku' => $f['product']->sku, 'ordered_quantity' => $units, 'selling_price' => 100, 'line_total' => $units * 100]);

        return $order;
    }

    public function test_dashboard_read_query_profile_and_existing_actions(): void
    {
        $f = $this->fixture();
        $this->order($f, 3, 'fulfilled');
        $this->order($f, 5, 'fulfilled', true);
        Livewire::actingAs($f['owner'])->test(ErpDashboardOverview::class);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $widget = Livewire::test(ErpDashboardOverview::class)->assertSee('Quick Actions')->assertSee('Recent Activity');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame(3, collect($widget->viewData('reference_kpis'))->firstWhere('label', 'Sales Orders')['units']);
        $this->assertSame(5, collect($widget->viewData('reference_kpis'))->firstWhere('label', 'Web Sales')['units']);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->exportPreview('owner');
        if ($path = getenv('TPZ_DASHBOARD_PROFILE_PATH')) {
            file_put_contents($path, json_encode(['queries' => count($queries), 'query_ms' => array_sum(array_column($queries, 'time')),
                'order_reads' => count(array_filter($queries, fn (array $query): bool => str_contains($query['query'], '`orders`')))], JSON_PRETTY_PRINT));
        }
    }

    public function test_executive_cards_and_both_chart_measures_share_distinct_scoped_order_quantities(): void
    {
        $f = $this->fixture();
        $fulfilled = $this->order($f, 2, 'fulfilled');
        $fulfilled->items()->create(['product_id' => $f['product']->id, 'product_name' => $f['product']->name,
            'sku' => $f['product']->sku, 'ordered_quantity' => 1, 'selling_price' => 100, 'line_total' => 100]);
        $fulfilled->update(['subtotal' => 300, 'grand_total' => 300]);
        $this->order($f, 2, 'reserved');
        $this->order($f, 4, 'cancelled');
        $this->order($f, 5, 'fulfilled', true);
        $this->order($f, 2, 'fulfilled', date: '2026-12-14');
        $start = CarbonImmutable::parse('2026-12-15', 'UTC');
        $data = app(DashboardSalesOverview::class)->forUser($f['owner'], $start, $start->addDay());
        $this->assertSame(['orders' => 4, 'units' => 14, 'fulfilled' => 2, 'cancelled' => 1, 'sales' => '800.00'], $data['totals']['current']);
        $this->assertSame(3, $data['sources']['orders']['value']);
        $this->assertSame(9, $data['sources']['orders']['units']);
        $this->assertSame(5, $data['sources']['webSales']['units']);
        $this->assertSame(66.7, collect($data['executive'])->firstWhere('label', 'Fulfillment Rate')['value']);
        $this->assertSame(4, array_sum(array_column($data['chart']['points'], 'orders')));
        $this->assertSame(14, array_sum(array_column($data['chart']['points'], 'units')));
        $this->assertSame('800.00', $data['chart']['channels']['sales']['total']);
        $this->assertSame('14.00', $data['chart']['channels']['units']['total']);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_employee_counts_remain_available_without_financial_queries_or_other_responsibilities(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $this->grantInventoryResponsibility($staff->employee, $f['inventory'], $f['owner']);
        foreach ([OrderPermission::View, WebSalesPermission::View, OrderPermission::ViewSellingPrice, WebSalesPermission::ViewRevenue] as $permission) {
            EmployeePermissionOverride::query()->create(['employee_id' => $staff->employee->id, 'permission_key' => $permission->value,
                'effect' => in_array($permission, [OrderPermission::View, WebSalesPermission::View], true) ? EmployeePermissionEffect::Allow : EmployeePermissionEffect::Deny,
                'granted_by_user_id' => $f['owner']->id]);
        }
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($staff->employee->id);
        $this->order($f, 3, 'fulfilled');
        $other = Product::factory()->create();
        $otherInventory = ProductInventory::factory()->create(['product_id' => $other->id]);
        $this->order(array_replace($f, ['product' => $other, 'inventory' => $otherInventory]), 99, 'fulfilled');
        $start = CarbonImmutable::parse('2026-12-15', 'UTC');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $data = app(DashboardSalesOverview::class)->forUser($staff, $start, $start->addDay());
        $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertSame(1, $data['totals']['current']['orders']);
        $this->assertSame(3, $data['totals']['current']['units']);
        $this->assertNull($data['totals']['current']['sales']);
        $this->assertFalse($data['chart']['showRevenue']);
        $this->assertStringNotContainsString('grand_total', $sql);
        Livewire::actingAs($staff)->test(ErpDashboardOverview::class)->assertSee('Total Units')->assertSee('Units')
            ->assertDontSee('Total Sales (AED)')->assertDontSee('Sales (AED)')->assertDontSee('Inventory Value');
        $this->exportPreview('employee');
    }

    public function test_no_eligible_orders_has_no_fabricated_fulfillment_rate_and_no_permission_bypass(): void
    {
        $f = $this->fixture();
        $this->order($f, 4, 'cancelled');
        $start = CarbonImmutable::parse('2026-12-15', 'UTC');
        $service = app(DashboardSalesOverview::class);
        $data = $service->forUser($f['owner'], $start, $start->addDay());
        $this->assertNull(collect($data['executive'])->firstWhere('label', 'Fulfillment Rate')['value']);
        $staff = $f['employee']->user;
        foreach ([OrderPermission::View, WebSalesPermission::View] as $permission) {
            EmployeePermissionOverride::query()->create(['employee_id' => $staff->employee->id, 'permission_key' => $permission->value,
                'effect' => EmployeePermissionEffect::Deny, 'granted_by_user_id' => $f['owner']->id]);
        }
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($staff->employee->id);
        $denied = $service->forUser($staff, $start, $start->addDay());
        $this->assertFalse($denied['enabled']);
        $this->assertSame([], $denied['executive']);
        $this->assertNull($denied['chart']);
    }

    private function exportPreview(string $role): void
    {
        if (! ($directory = getenv('TPZ_DASHBOARD_PREVIEW_DIR'))) {
            return;
        }
        // Optional local-only browser fixture, rendered from real authorized
        // HTTP responses. All records are synthetic and rolled back by the test.
        $this->withoutVite();
        $html = $this->get($role === 'employee' ? '/employee' : '/management')->assertOk()->getContent();
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
        $css = '/build/'.$manifest['resources/css/filament/admin/theme.css']['file'];
        $html = str_replace('</head>', '<link rel="stylesheet" href="'.$css.'"></head>', $html);
        $html = preg_replace('~https?://localhost(?=[/:])~', 'http://127.0.0.1:8097', $html);
        file_put_contents($directory.'/'.$role.'.html', $html);
    }

    public function test_long_custom_chart_bins_keep_their_actual_date_boundaries(): void
    {
        $f = $this->fixture();
        $this->order($f, 3, date: '2026-12-02');
        $start = CarbonImmutable::parse('2026-12-01', 'UTC');
        $data = app(DashboardSalesOverview::class)->forUser($f['owner'], $start, $start->addDays(60));
        $this->assertCount(31, $data['chart']['points']);
        $this->assertSame('2026-12-02', $data['chart']['points'][1]['date']);
        $this->assertSame(0, $data['chart']['points'][0]['orders']);
        $this->assertSame(1, $data['chart']['points'][1]['orders']);
        $this->assertSame(3, $data['chart']['points'][1]['units']);
    }
}
