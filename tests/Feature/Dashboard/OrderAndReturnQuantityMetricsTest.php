<?php

namespace Tests\Feature\Dashboard;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\CustomerReturnPermission;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\OrderPermission;
use App\Enums\WebSalesPermission;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Pages\SalesWorkspace;
use App\Filament\Widgets\ErpDashboardOverview;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnInspection;
use App\Models\CustomerReturnItem;
use App\Models\CustomerReturnMarketplaceDisposition;
use App\Models\CustomerReturnQuarantine;
use App\Models\DamagedStockEvent;
use App\Models\EmployeePermissionOverride;
use App\Models\MarketplaceReturnRemoval;
use App\Models\MarketplaceReturnRemovalItem;
use App\Models\Order;
use App\Models\OrderFulfillment;
use App\Models\OrderFulfillmentItem;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Dashboard\OrderQuantityMetrics;
use App\Services\Dashboard\ReturnQuantityMetrics;
use App\Services\Orders\OrderReadService;
use App\Services\Returns\CustomerReturnReadService;
use App\Support\SalesOverviewCharts;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class OrderAndReturnQuantityMetricsTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    private function fixture(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC'));
        $f = $this->responsibilityFoundation(50);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $f;
    }

    /** Persisted read fixtures, not a shipment, return or accounting operation. */
    private function order(array $f, array $quantities, string $status = 'draft', bool $web = false, array $attributes = []): Order
    {
        $order = Order::query()->create($attributes + [
            'reference' => 'KPI-'.Str::uuid(), 'source' => 'manual', 'status' => $status,
            'warehouse_id' => $f['inventory']->warehouse_id, 'marketplace_platform_id' => $f['platform']->id,
            'web_sales_channel' => $web ? 'website' : null, 'order_date' => '2026-12-15',
            'subtotal' => array_sum($quantities) * 100, 'discount_total' => 0, 'vat_total' => 0,
            'grand_total' => array_sum($quantities) * 100, 'idempotency_key' => (string) Str::uuid(),
            'created_by_user_id' => $f['owner']->id,
        ]);
        foreach ($quantities as $productId => $quantity) {
            $product = Product::findOrFail($productId);
            $order->items()->create(['product_id' => $productId, 'product_name' => $product->name, 'sku' => $product->sku,
                'ordered_quantity' => $quantity, 'selling_price' => 100, 'line_total' => $quantity * 100]);
        }

        return $order->load('items');
    }

    private function fulfill(array $f, Order $order, ?array $quantities = null): void
    {
        $fulfillment = OrderFulfillment::query()->create(['reference' => 'KPI-F-'.Str::uuid(), 'order_id' => $order->id,
            'movement_group' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
            'fulfilled_by_user_id' => $f['owner']->id, 'fulfilled_at' => now()]);
        foreach ($order->items as $item) {
            $quantity = $quantities[$item->product_id] ?? $item->ordered_quantity;
            $inventory = ProductInventory::query()->where('product_id', $item->product_id)->where('warehouse_id', $order->warehouse_id)->firstOrFail();
            $fulfillment->items()->create(['order_item_id' => $item->id, 'product_inventory_id' => $inventory->id,
                'product_id' => $item->product_id, 'warehouse_id' => $order->warehouse_id, 'quantity' => $quantity,
                'inventory_unit_cost' => 10, 'cogs_total' => $quantity * 10, 'posting_key' => (string) Str::uuid()]);
        }
    }

    private function returned(array $f, Order $order, array $quantities, string $status = 'draft', array $attributes = []): CustomerReturn
    {
        $return = CustomerReturn::query()->create($attributes + [
            'reference' => 'KPI-R-'.Str::uuid(), 'order_id' => $order->id, 'marketplace_platform_id' => $order->marketplace_platform_id,
            'fulfillment_warehouse_id' => $order->warehouse_id, 'receiving_warehouse_id' => $f['inventory']->warehouse_id,
            'return_source' => 'manual', 'status' => $status, 'reported_at' => now(),
            'received_at' => in_array($status, ['qc_pending', 'completed']) ? now() : null,
            'idempotency_key' => (string) Str::uuid(), 'created_by_user_id' => $f['owner']->id,
        ]);
        foreach ($quantities as $productId => $quantity) {
            $line = $order->items->firstWhere('product_id', $productId);
            $fulfilled = OrderFulfillmentItem::query()->where('order_item_id', $line->id)->firstOrFail();
            $return->items()->create(['order_item_id' => $line->id, 'order_fulfillment_item_id' => $fulfilled->id,
                'product_id' => $productId, 'sku_snapshot' => $line->sku, 'product_name_snapshot' => $line->product_name,
                'fulfilled_quantity_snapshot' => $fulfilled->quantity, 'return_quantity' => $quantity, 'inventory_unit_cost' => 10,
                'return_reason' => 'other']);
        }

        return $return->load('items');
    }

    private function inspect(array $f, ?CustomerReturnItem $item, int $quantity, string $result, ?int $removalItem = null): CustomerReturnInspection
    {
        return CustomerReturnInspection::query()->create(['customer_return_item_id' => $item?->id,
            'marketplace_return_removal_item_id' => $removalItem, 'quantity' => $quantity, 'result' => $result,
            'inspected_by_user_id' => $f['owner']->id, 'inspected_at' => now(), 'posting_key' => (string) Str::uuid()]);
    }

    private function permit(User $user, User $owner): void
    {
        foreach ([OrderPermission::View, WebSalesPermission::View, CustomerReturnPermission::View] as $permission) {
            EmployeePermissionOverride::query()->create(['employee_id' => $user->employee->id, 'permission_key' => $permission->value,
                'effect' => EmployeePermissionEffect::Allow, 'granted_by_user_id' => $owner->id]);
        }
        foreach ([OrderPermission::ViewSellingPrice, WebSalesPermission::ViewRevenue] as $permission) {
            EmployeePermissionOverride::query()->create(['employee_id' => $user->employee->id, 'permission_key' => $permission->value,
                'effect' => EmployeePermissionEffect::Deny, 'granted_by_user_id' => $owner->id]);
        }
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($user->employee->id);
    }

    public function test_sales_units_are_line_quantities_and_actual_fulfillment_without_join_or_return_multiplication(): void
    {
        $f = $this->fixture();
        $other = Product::factory()->create();
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $f['inventory']->warehouse_id]);
        $fulfilled = $this->order($f, [$f['product']->id => 3, $other->id => 5], 'fulfilled');
        // Legacy read state: fulfilled evidence is authoritative, never inferred from ordered units.
        $this->fulfill($f, $fulfilled, [$f['product']->id => 3, $other->id => 3]);
        DB::table('order_line_fulfillments')->insert([
            'order_id' => $fulfilled->id, 'order_item_id' => $fulfilled->items->first()->id,
            'source_type' => 'supplier_direct', 'requested_quantity' => 3, 'fulfilled_quantity' => 3,
            'status' => 'fulfilled', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $pending = $this->order($f, [$f['product']->id => 4], 'reserved');
        $cancelled = $this->order($f, [$f['product']->id => 9], 'cancelled');
        $this->returned($f, $fulfilled, [$f['product']->id => 2], 'qc_pending');
        $this->returned($f, $fulfilled, [$f['product']->id => 1]);
        $this->returned($f, $fulfilled, [$f['product']->id => 2], 'cancelled');
        $query = Order::query()->whereIn('orders.id', [$fulfilled->id, $pending->id, $cancelled->id])
            ->join('order_items as joined_lines', 'joined_lines.order_id', '=', 'orders.id')->limit(1)->offset(1);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $summary = app(OrderQuantityMetrics::class)->summary($query);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $this->assertSame(['records' => 3, 'units' => 21], $summary['total']);
        $this->assertSame(['records' => 1, 'units' => 6], $summary['fulfilled']);
        $this->assertSame(['records' => 1, 'units' => 4], $summary['pending']);
        $this->assertSame(['records' => 1, 'units' => 9], $summary['cancelled']);
        $this->assertSame(['records' => 1, 'units' => 3], $summary['returns']);
        $this->assertSame($summary['total'], app(OrderQuantityMetrics::class)->totals($query));
    }

    public function test_employee_and_management_metrics_keep_product_warehouse_platform_and_date_scope(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $manager = $this->responsibilityUser(EmployeeRole::Manager);
        $other = Product::factory()->create();
        $otherInventory = ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $f['inventory']->warehouse_id]);
        foreach ([$staff, $manager] as $user) {
            $this->permit($user, $f['owner']);
        }
        $this->grantInventoryResponsibility($staff->employee, $f['inventory'], $f['owner']);
        $this->grantInventoryResponsibility($manager->employee, $otherInventory, $f['owner']);
        $this->order($f, [$f['product']->id => 6]);
        $this->order($f, [$other->id => 9]);
        $this->order($f, [$f['product']->id => 4], attributes: ['order_date' => '2026-12-14']);
        $this->order($f, [$f['product']->id => 5], attributes: ['warehouse_id' => Warehouse::factory()->create()->id]);
        $metrics = app(OrderQuantityMetrics::class);
        foreach ([[$staff, 6], [$manager, 9]] as [$user, $units]) {
            $query = app(OrderReadService::class)->standardOrders($user)->where('orders.warehouse_id', $f['inventory']->warehouse_id)
                ->where('orders.marketplace_platform_id', $f['platform']->id)->whereDate('orders.order_date', '2026-12-15');
            $this->assertSame(['records' => 1, 'units' => $units], $metrics->totals($query));
        }
        $empty = app(OrderReadService::class)->standardOrders($staff)->where('orders.warehouse_id', -1);
        $this->assertSame(['records' => 0, 'units' => 0], $metrics->totals($empty));
    }

    public function test_trend_units_are_available_without_revenue_and_existing_fulfilled_sales_amounts_are_preserved(): void
    {
        $f = $this->fixture();
        $this->order($f, [$f['product']->id => 8], 'fulfilled');
        $this->order($f, [$f['product']->id => 4]);
        $this->order($f, [$f['product']->id => 5], 'fulfilled', true);
        $queries = [Order::query()->standardSales(), Order::query()->webSales()];
        $chart = app(SalesOverviewCharts::class)->build($queries, '2026-12-15', '2026-12-15', false);
        $this->assertSame(3, $chart['points'][0]['orders']);
        $this->assertSame(17, $chart['points'][0]['units']);
        $this->assertNull($chart['points'][0]['sales']);
        $this->assertFalse($chart['showRevenue']);
        $owner = app(SalesOverviewCharts::class)->build($queries, '2026-12-15', '2026-12-15', true);
        $this->assertSame('1300.00', $owner['points'][0]['sales']);
        $this->assertSame(17, $owner['points'][0]['units']);
    }

    public function test_partial_mixed_qc_uses_actual_inspection_quantities_once_and_does_not_write_business_records(): void
    {
        $f = $this->fixture();
        $other = Product::factory()->create();
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $f['inventory']->warehouse_id]);
        $order = $this->order($f, [$f['product']->id => 10, $other->id => 4], 'fulfilled');
        $this->fulfill($f, $order);
        $return = $this->returned($f, $order, [$f['product']->id => 5, $other->id => 3], 'qc_pending');
        $this->inspect($f, $return->items[0], 3, 'sellable');
        foreach ($return->items as $item) {
            $qc = $this->inspect($f, $item, 1, 'damaged');
            DamagedStockEvent::query()->create(['reference' => 'KPI-D-'.Str::uuid(), 'product_inventory_id' => ProductInventory::query()->where('product_id', $item->product_id)->where('warehouse_id', $order->warehouse_id)->value('id'),
                'product_id' => $item->product_id, 'warehouse_id' => $order->warehouse_id, 'quantity' => 1, 'source' => 'customer_return',
                'customer_return_inspection_id' => $qc->id, 'reason' => 'Fixture QC damage', 'occurred_at' => now(),
                'reported_by_user_id' => $f['owner']->id, 'status' => 'damaged', 'idempotency_key' => (string) Str::uuid()]);
        }
        $before = DB::table('orders')->get()->map(fn ($row) => (array) $row)->all();
        $stock = DB::table('product_inventories')->get()->map(fn ($row) => (array) $row)->all();
        $query = CustomerReturn::query()->join('customer_return_items as joined_items', 'joined_items.customer_return_id', '=', 'customer_returns.id');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $summary = app(ReturnQuantityMetrics::class)->summary($query);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        foreach (['total' => 8, 'received' => 8, 'qc_pending' => 3, 'qc_completed' => 5, 'sellable' => 3, 'damaged' => 2] as $key => $units) {
            $this->assertSame(['records' => 1, 'units' => $units], $summary[$key]);
        }
        $this->assertSame(['records' => 0, 'units' => 0], $summary['completed']);
        $this->assertSame($before, DB::table('orders')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame($stock, DB::table('product_inventories')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('accounting_journals', 0);
        $this->assertDatabaseCount('customer_return_refunds', 0);

        // Finish the remaining three units: completed is the existing parent
        // status, while quantities still come from the actual return and QC.
        $this->inspect($f, $return->items[0], 1, 'sellable');
        $this->inspect($f, $return->items[1], 2, 'sellable');
        $return->forceFill(['status' => 'completed'])->save();
        $completed = app(ReturnQuantityMetrics::class)->summary(CustomerReturn::query()->whereKey($return->id));
        $this->assertSame(['records' => 1, 'units' => 8], $completed['completed']);
        $this->assertSame(['records' => 1, 'units' => 8], $completed['qc_completed']);
        $this->assertSame(['records' => 0, 'units' => 0], $completed['qc_pending']);
    }

    public function test_partial_marketplace_receipts_and_removal_qc_are_not_double_counted(): void
    {
        $f = $this->fixture();
        $other = Product::factory()->create();
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $f['inventory']->warehouse_id]);
        $order = $this->order($f, [$f['product']->id => 10, $other->id => 4], 'fulfilled');
        $this->fulfill($f, $order);
        $return = $this->returned($f, $order, [$f['product']->id => 10, $other->id => 4], 'qc_pending');
        // This sibling has no disposition or removal yet. The parent's first
        // receipt timestamp must not turn its four unreceived units into QC.
        $item = $return->items->firstWhere('product_id', $f['product']->id);
        foreach (['sellable' => 2, 'non_sellable' => 8] as $result => $quantity) {
            CustomerReturnMarketplaceDisposition::query()->create(['customer_return_item_id' => $item->id,
                'quantity' => $quantity, 'result' => $result, 'recorded_by_user_id' => $f['owner']->id,
                'disposed_at' => now(), 'posting_key' => (string) Str::uuid()]);
        }
        $removal = MarketplaceReturnRemoval::query()->create(['reference' => 'KPI-M-'.Str::uuid(), 'marketplace_platform_id' => $f['platform']->id,
            'source_warehouse_id' => Warehouse::factory()->create()->id, 'destination_warehouse_id' => $f['inventory']->warehouse_id,
            'status' => 'dispatched', 'requested_by_user_id' => $f['owner']->id, 'idempotency_key' => (string) Str::uuid()]);
        $removalItem = MarketplaceReturnRemovalItem::query()->create(['marketplace_return_removal_id' => $removal->id,
            'customer_return_item_id' => $item->id, 'product_id' => $item->product_id, 'source_stock_type' => 'marketplace_non_sellable',
            'quantity' => 8, 'dispatched_quantity' => 3, 'received_quantity' => 3, 'unit_cost' => 10,
            'source_product_inventory_id' => $f['inventory']->id, 'posting_key' => (string) Str::uuid()]);
        $this->inspect($f, null, 1, 'sellable', $removalItem->id);
        $this->inspect($f, null, 1, 'damaged', $removalItem->id);
        $summary = app(ReturnQuantityMetrics::class)->summary(CustomerReturn::query());
        foreach (['total' => 14, 'pending' => 9, 'received' => 3, 'qc_pending' => 1, 'qc_completed' => 2, 'sellable' => 3, 'damaged' => 1] as $key => $units) {
            $this->assertSame(['records' => 1, 'units' => $units], $summary[$key]);
        }
    }

    public function test_identity_exceptions_use_actual_custody_and_do_not_invent_received_sku_or_qc_units(): void
    {
        $f = $this->fixture();
        $order = $this->order($f, [$f['product']->id => 6], 'fulfilled');
        $this->fulfill($f, $order);
        $return = $this->returned($f, $order, [$f['product']->id => 4], 'qc_pending');
        $quarantine = CustomerReturnQuarantine::query()->create([
            'customer_return_item_id' => $return->items->sole()->id,
            'custody_warehouse_id' => $order->warehouse_id, 'expected_quantity' => 4,
            'actual_custody_quantity' => 1, 'problem_type' => 'wrong_item', 'recorded_by_user_id' => $f['owner']->id,
        ]);
        $metrics = app(ReturnQuantityMetrics::class);
        $summary = $metrics->summary(CustomerReturn::query());
        $this->assertSame(['records' => 1, 'units' => 1], $summary['received']);
        $this->assertSame(['records' => 0, 'units' => 0], $summary['qc_pending']);
        $this->assertSame(['records' => 0, 'units' => 0], $summary['pending']);
        $quarantine->forceFill(['actual_custody_quantity' => 0, 'problem_type' => 'empty_package'])->save();
        $this->assertSame(['records' => 0, 'units' => 0], $metrics->summary(CustomerReturn::query())['received']);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_return_cohort_dates_cancelled_records_and_employee_scope_match_count_trends(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $this->permit($staff, $f['owner']);
        $this->grantInventoryResponsibility($staff->employee, $f['inventory'], $f['owner']);
        $order = $this->order($f, [$f['product']->id => 10], 'fulfilled');
        $this->fulfill($f, $order);
        $this->returned($f, $order, [$f['product']->id => 2]);
        $this->returned($f, $order, [$f['product']->id => 4], 'cancelled');
        $this->returned($f, $order, [$f['product']->id => 3], attributes: ['created_at' => '2026-12-14 12:00:00']);
        $other = Product::factory()->create();
        ProductInventory::factory()->create(['product_id' => $other->id, 'warehouse_id' => $f['inventory']->warehouse_id]);
        $hidden = $this->order($f, [$other->id => 9], 'fulfilled');
        $this->fulfill($f, $hidden);
        $this->returned($f, $hidden, [$other->id => 8]);
        $query = app(CustomerReturnReadService::class)->query($staff)
            ->where('customer_returns.receiving_warehouse_id', $f['inventory']->warehouse_id)
            ->where('customer_returns.marketplace_platform_id', $f['platform']->id);
        $summary = app(ReturnQuantityMetrics::class)->summary($query,
            CarbonImmutable::parse('2026-12-15', 'UTC'), CarbonImmutable::parse('2026-12-16', 'UTC'));
        $this->assertSame(2, $summary['total']['records']);
        $this->assertSame(2, $summary['total']['units']);
        $this->assertSame(1, $summary['pending']['records']);
        $this->assertSame(2, $summary['pending']['units']);
        foreach ($summary as $metric) {
            $this->assertSame($metric['records'], array_sum($metric['series']));
        }
        $this->assertSame('up', $summary['total']['trend']['direction']);
    }

    public function test_dashboard_quantity_cards_follow_today_week_month_and_applied_custom_dates(): void
    {
        $f = $this->fixture();
        foreach (['2026-12-15' => 2, '2026-12-14' => 3, '2026-12-01' => 5, '2026-11-30' => 7] as $date => $units) {
            $this->order($f, [$f['product']->id => $units], attributes: ['order_date' => $date]);
        }
        $widget = Livewire::actingAs($f['owner'])->test(ErpDashboardOverview::class);
        foreach (['today' => [1, 2], 'week' => [2, 5], 'month' => [3, 10]] as $period => [$records, $units]) {
            $widget->set('period', $period);
            $card = collect($widget->viewData('reference_kpis'))->firstWhere('label', 'Sales Orders');
            $this->assertSame($records, $card['value']);
            $this->assertSame($units, $card['units']);
        }
        $widget->set('period', 'custom')->set('customFrom', '2026-12-01')->set('customTo', '2026-12-14')->call('applyCustomRange');
        $card = collect($widget->viewData('reference_kpis'))->firstWhere('label', 'Sales Orders');
        $this->assertSame(2, $card['value']);
        $this->assertSame(8, $card['units']);
    }

    public function test_dashboard_and_workspace_counts_and_units_match_without_exposing_restricted_sales_values(): void
    {
        $f = $this->fixture();
        $staff = $f['employee']->user;
        $this->permit($staff, $f['owner']);
        $this->grantInventoryResponsibility($staff->employee, $f['inventory'], $f['owner']);
        $fulfilled = $this->order($f, [$f['product']->id => 3], 'fulfilled');
        $this->fulfill($f, $fulfilled);
        $this->order($f, [$f['product']->id => 5]);
        $web = $this->order($f, [$f['product']->id => 7], 'fulfilled', true);
        $this->fulfill($f, $web);
        $this->returned($f, $fulfilled, [$f['product']->id => 2]);
        $dashboard = Livewire::actingAs($staff)->test(ErpDashboardOverview::class);
        $cards = collect($dashboard->viewData('reference_kpis'))->keyBy('label');
        $this->assertSame(2, $cards['Sales Orders']['value']);
        $this->assertSame(8, $cards['Sales Orders']['units']);
        $this->assertSame(7, $cards['Web Sales']['units']);
        $this->assertSame(2, $cards['Total Returns']['units']);
        $sales = Livewire::test(SalesWorkspace::class);
        $this->assertSame(['orders' => 8, 'webSales' => 7], $sales->viewData('salesUnits'));
        $this->assertFalse($sales->viewData('overviewCharts')['showRevenue']);
        $this->assertNull($sales->viewData('overviewSalesValue'));
        $sales->assertSee('Units')->assertDontSee('Sales (AED)');
        $sales->set('activeTab', 'orders');
        $metrics = collect($sales->viewData('salesModuleMetrics'))->keyBy('label');
        $this->assertSame(8, $metrics['Total Orders']['units']);
        $this->assertSame(3, $metrics['Fulfilled']['units']);
        $this->assertSame(5, $metrics['Pending / Reserved']['units']);
        $this->assertSame(2, $metrics['Orders with Returns']['units']);
        $returns = Livewire::test(ReturnsQcWorkspace::class)->assertSee('Total Returns')->assertSee('QC Completed');
        $metrics = $returns->viewData('metrics');
        $this->assertSame(2, $metrics->firstWhere('displayLabel', 'Total Returns')['units']);
        $this->assertSame(2, $metrics->firstWhere('label', 'Pending Returns')['units']);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
