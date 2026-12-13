<?php

namespace Tests\Feature\Navigation;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Filament\Pages\SalesWorkspace;
use App\Models\Order;
use App\Services\Orders\OrderService;
use App\Support\SalesOverviewCharts;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class SalesOverviewReferenceTest extends TestCase
{
    use RefreshDatabase, ResponsibilityTestFoundation;

    public function test_charts_cover_the_whole_filtered_set_and_never_change_records(): void
    {
        $f = $this->responsibilityFoundation();
        $this->actingAs($f['owner']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $create = fn (string $date) => app(OrderService::class)->saveDraft(new SaveAndReserveOrderData(
            $f['inventory']->warehouse_id, null, null, $date, $f['owner']->employee->id, 'Synthetic chart fixture',
            [new OrderItemData($f['product']->id, 1, '150.00')], (string) Str::uuid(),
        ), $f['owner']);
        $first = $create('2026-12-01');
        $draft = $create('2026-12-02');
        $web = $create('2026-12-03');
        $excluded = $create('2026-12-03');
        // Persisted-state fixtures only, inside this disposable transaction.
        // This tests a read projection, never a shipping operation.
        DB::table('orders')->whereIn('id', [$first->id, $web->id, $excluded->id])->update(['status' => 'fulfilled']);
        DB::table('orders')->where('id', $web->id)->update(['web_sales_channel' => 'whatsapp']);
        $before = DB::table('orders')->orderBy('id')->get()->toArray();
        $inventoryBefore = $f['inventory']->fresh()->getAttributes();
        $standard = Order::query()->whereIn('id', [$first->id, $draft->id])->limit(1)->offset(1);
        $webQuery = Order::query()->whereKey($web->id);
        $chart = app(SalesOverviewCharts::class)->build([$standard, $webQuery], '2026-12-01', '2026-12-04', true);
        $this->assertSame([1, 1, 1, 0], array_column($chart['points'], 'orders'));
        $expected = bcadd($first->grand_total, $web->grand_total, 2);
        $this->assertSame($expected, $chart['total']);
        $this->assertSame('0.00', $chart['points'][1]['sales']);
        $this->assertCount(2, $chart['channels']);
        $this->assertEqualsWithDelta(100, array_sum(array_column($chart['channels'], 'percent')), .0001);
        $this->assertSame(1, $standard->getQuery()->limit);
        $this->assertSame(1, $standard->getQuery()->offset);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $restricted = app(SalesOverviewCharts::class)->build([$standard, $webQuery], '2026-12-01', '2026-12-04', false);
        $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('grand_total', $sql);
        $this->assertSame([null, null, null, null], array_column($restricted['points'], 'sales'));
        $this->assertSame('3.00', $restricted['total']);

        Livewire::test(SalesWorkspace::class)->set('from', '2026-12-01')->set('to', '2026-12-04')
            ->assertOk()->assertSee('Sales Overview')->assertSee('Sales Trend')->assertSee('Sales by Channel')
            ->assertSee('Operational queues')->assertDontSee('Conversion Rate')->assertNoRedirect();
        $this->assertEquals($before, DB::table('orders')->orderBy('id')->get()->toArray());
        $this->assertSame($inventoryBefore, $f['inventory']->fresh()->getAttributes());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_empty_or_long_ranges_remain_truthful_and_bounded(): void
    {
        $chart = app(SalesOverviewCharts::class)->build([], '2025-01-01', '2026-12-10', false);
        $this->assertCount(31, $chart['points']);
        $this->assertSame(0, array_sum(array_column($chart['points'], 'orders')));
        $this->assertSame([], $chart['channels']);
        $this->assertSame('0.00', $chart['total']);
        $single = app(SalesOverviewCharts::class)->build([], '', '2026-12-01', false);
        $this->assertCount(1, $single['points']);
        $this->assertSame('2026-12-01', $single['points'][0]['date']);
    }
}
