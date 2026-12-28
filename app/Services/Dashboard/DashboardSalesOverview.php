<?php

namespace App\Services\Dashboard;

use App\Enums\OrderPermission;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesPermission;
use App\Models\MarketplacePlatform;
use App\Models\User;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\WebSalesAuthorization;
use App\Services\Orders\OrderReadService;
use App\Services\Orders\WebSalesReadService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** One bounded read supplies executive metrics, sales cards and chart measures. */
final class DashboardSalesOverview
{
    public function forUser(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $queries = [];
        $financial = [];
        if (app(OrderAuthorization::class)->allows($user, OrderPermission::View)) {
            $queries[] = app(OrderReadService::class)->standardOrders($user);
            $financial[] = app(OrderAuthorization::class)->allows($user, OrderPermission::ViewSellingPrice);
        }
        if (app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::View)) {
            $queries[] = app(WebSalesReadService::class)->scoped($user);
            $financial[] = app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::ViewRevenue);
        }
        if ($queries === []) {
            return ['enabled' => false, 'executive' => [], 'sources' => [], 'chart' => null];
        }
        // A combined financial total is shown only when every included source
        // permits its amounts. Operational counts never depend on that grant.
        $showRevenue = ! in_array(false, $financial, true);
        $days = max(1, (int) $start->startOfDay()->diffInDays($end->startOfDay()));
        $previous = $start->subDays($days);
        $union = null;
        foreach ($queries as $query) {
            $query->where('orders.order_date', '>=', $previous->toDateString())->where('orders.order_date', '<', $end->toDateString());
            $rows = app(OrderQuantityMetrics::class)->rows($query, includeAmount: $showRevenue);
            // UNION also protects against overlapping authorized read sources.
            $union = $union === null ? $rows : $union->union($rows);
        }
        $groups = DB::query()->fromSub($union, 'sales')
            ->select(['order_date', 'status', 'marketplace_platform_id', 'web_sales_channel'])
            ->selectRaw('COUNT(DISTINCT id) AS records, COALESCE(SUM(ordered_units), 0) AS units')
            ->when($showRevenue, fn ($query) => $query->selectRaw('COALESCE(SUM(grand_total), 0) AS amount'))
            ->groupBy('order_date', 'status', 'marketplace_platform_id', 'web_sales_channel')->get();
        $platforms = MarketplacePlatform::query()->whereIn('id', $groups->pluck('marketplace_platform_id')->filter()->unique())->pluck('name', 'id');
        $empty = ['orders' => 0, 'units' => 0, 'fulfilled' => 0, 'cancelled' => 0, 'sales' => $showRevenue ? '0.00' : null];
        $totals = ['current' => $empty, 'previous' => $empty];
        $sources = ['orders' => ['current' => $empty, 'previous' => $empty], 'webSales' => ['current' => $empty, 'previous' => $empty]];
        $points = [];
        $bins = min(31, $days);
        for ($i = 0; $i < $bins; $i++) {
            $date = $start->addDays((int) floor($days * $i / $bins));
            $points[] = ['label' => $date->format('d M'), 'date' => $date->toDateString(), 'orders' => 0, 'units' => 0,
                'sales' => $showRevenue ? '0.00' : null, 'standardOrders' => 0, 'webOrders' => 0];
        }
        $channels = ['sales' => [], 'orders' => [], 'units' => []];
        foreach ($groups as $group) {
            $period = $group->order_date >= $start->toDateString() ? 'current' : 'previous';
            $source = $group->web_sales_channel === null ? 'orders' : 'webSales';
            $this->add($totals[$period], $group, $showRevenue);
            $this->add($sources[$source][$period], $group, $showRevenue);
            if ($period !== 'current') {
                continue;
            }
            $offset = (int) $start->startOfDay()->diffInDays(CarbonImmutable::parse($group->order_date, $start->timezone));
            $index = min($bins - 1, (int) ceil(($offset + 1) * $bins / $days) - 1);
            $points[$index]['orders'] += (int) $group->records;
            $points[$index]['units'] += (int) $group->units;
            $points[$index][$source === 'orders' ? 'standardOrders' : 'webOrders'] += (int) $group->records;
            if ($showRevenue && $group->status === 'fulfilled') {
                $points[$index]['sales'] = bcadd($points[$index]['sales'], (string) $group->amount, 2);
            }
            $label = $platforms->get($group->marketplace_platform_id)
                ?? WebSalesChannel::tryFrom($group->web_sales_channel ?? '')?->getLabel() ?? 'Manual / No Platform';
            foreach (['orders' => (int) $group->records, 'units' => (int) $group->units] as $measure => $value) {
                $channels[$measure][$label] = ($channels[$measure][$label] ?? 0) + $value;
            }
            if ($showRevenue && $group->status === 'fulfilled') {
                $channels['sales'][$label] = bcadd($channels['sales'][$label] ?? '0.00', (string) $group->amount, 2);
            }
        }
        $sources = collect($sources)->map(function (array $source, string $key) use ($points): array {
            $values = array_column($points, $key === 'orders' ? 'standardOrders' : 'webOrders');

            return ['units' => $source['current']['units']]
                + app(DashboardTrendSeries::class)->presentCounts($source['current']['orders'], $source['previous']['orders'], $values, true);
        })->all();
        $executive = [];
        if ($showRevenue) {
            $executive[] = $this->metric('Total Sales (AED)', $totals, 'sales', 'money', 'blue', 'heroicon-o-chart-bar', 'Fulfilled order totals before refunds; recorded order-date cohort.');
        }
        $executive[] = $this->metric('Total Orders', $totals, 'orders', 'integer', 'green', 'heroicon-o-cube', 'Distinct authorized Sales Orders and Web Sales, including cancelled orders.');
        $executive[] = $this->metric('Total Units', $totals, 'units', 'integer', 'violet', 'heroicon-o-archive-box', 'Ordered line quantities in the same scope, including cancelled orders.');
        $currentRate = $this->rate($totals['current']);
        $previousRate = $this->rate($totals['previous']);
        $executive[] = ['label' => 'Fulfillment Rate', 'value' => $currentRate, 'format' => 'percent', 'tone' => 'green', 'icon' => 'heroicon-o-link',
            'description' => 'Fulfilled orders ÷ non-cancelled orders in the selected order-date cohort; current order statuses. No eligible orders displays —.',
            'trend' => ['label' => $currentRate === null ? '—' : ($previousRate === null ? 'New' : sprintf('%+.1f pp', $currentRate - $previousRate)),
                'direction' => $currentRate === null || $previousRate === null || $currentRate === $previousRate ? 'flat' : ($currentRate > $previousRate ? 'up' : 'down'),
                'title' => 'Compared with the previous equal order-date cohort, using current statuses.']];

        return ['enabled' => true, 'executive' => $executive, 'sources' => $sources, 'totals' => $totals,
            'chart' => ['points' => $points, 'channels' => collect($channels)->map(fn (array $values): array => $this->channels($values))->all(),
                'showRevenue' => $showRevenue, 'from' => $start->format('d M Y'), 'to' => $end->subDay()->format('d M Y'),
                'note' => 'Recorded order-date cohorts. Sales are fulfilled totals before refunds; Orders and Units retain the existing status scope.']];
    }

    private function add(array &$total, object $group, bool $financial): void
    {
        $total['orders'] += (int) $group->records;
        $total['units'] += (int) $group->units;
        $total['fulfilled'] += $group->status === 'fulfilled' ? (int) $group->records : 0;
        $total['cancelled'] += $group->status === 'cancelled' ? (int) $group->records : 0;
        if ($financial && $group->status === 'fulfilled') {
            $total['sales'] = bcadd($total['sales'], (string) $group->amount, 2);
        }
    }

    private function rate(array $totals): ?float
    {
        $eligible = $totals['orders'] - $totals['cancelled'];

        return $eligible === 0 ? null : round(100 * $totals['fulfilled'] / $eligible, 1);
    }

    private function metric(string $label, array $totals, string $key, string $format, string $tone, string $icon, string $description): array
    {
        $current = $totals['current'][$key];
        $previous = $totals['previous'][$key];

        return compact('label', 'format', 'tone', 'icon', 'description') + ['value' => $current,
            'trend' => ['label' => (float) $previous === 0.0 ? ((float) $current === 0.0 ? '0%' : 'New') : sprintf('%+.1f%%', ((float) $current - (float) $previous) / (float) $previous * 100),
                'direction' => (float) $current > (float) $previous ? 'up' : ((float) $current < (float) $previous ? 'down' : 'flat'),
                'title' => 'Compared with the previous equal order-date cohort, using current statuses.']];
    }

    private function channels(array $values): array
    {
        arsort($values, SORT_NUMERIC);
        $total = array_reduce($values, fn (string $sum, $value): string => bcadd($sum, (string) $value, 2), '0.00');
        if (count($values) > 5) {
            $other = array_slice($values, 4);
            $values = array_slice($values, 0, 4, true) + ['Other platforms' => array_reduce($other, fn (string $sum, $value): string => bcadd($sum, (string) $value, 2), '0.00')];
        }
        $colors = ['#2463ff', '#a16aff', '#11b985', '#f5ad18', '#94a3b8'];
        $segments = [];
        foreach ($values as $label => $value) {
            if ((float) $value <= 0) {
                continue;
            }
            $segments[] = ['label' => $label, 'value' => $value, 'percent' => (float) $total > 0 ? (float) $value / (float) $total * 100 : 0,
                'color' => $colors[count($segments) % count($colors)]];
        }

        return ['segments' => $segments, 'total' => $total];
    }
}
