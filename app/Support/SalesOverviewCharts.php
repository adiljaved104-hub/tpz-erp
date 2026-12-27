<?php

namespace App\Support;

use App\Enums\WebSalesChannel;
use App\Models\MarketplacePlatform;
use App\Services\Dashboard\OrderQuantityMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Presentation only. Callers supply the existing authorized, filtered queries. */
final class SalesOverviewCharts
{
    /** @param array<Builder|null> $queries */
    public function build(array $queries, string $from, string $to, bool $showRevenue): array
    {
        $queries = array_map(fn (Builder $query): Builder => clone $query, array_values(array_filter($queries)));
        foreach ($queries as $query) {
            // Overview tables may already have been paginated. Charts cover the
            // whole authorized filtered set, never just its current page.
            $query->getQuery()->limit = null;
            $query->getQuery()->offset = null;
        }
        $minimum = $maximum = null;
        foreach ($queries as $query) {
            $min = $from === '' ? (clone $query)->reorder()->min('orders.order_date') : null;
            $max = $to === '' ? (clone $query)->reorder()->max('orders.order_date') : null;
            $minimum = $min !== null && ($minimum === null || $min < $minimum) ? $min : $minimum;
            $maximum = $max !== null && ($maximum === null || $max > $maximum) ? $max : $maximum;
        }
        $start = CarbonImmutable::parse($from !== '' ? $from : ($minimum ?? ($to !== '' ? $to : today()->toDateString())))->startOfDay();
        $last = CarbonImmutable::parse($to !== '' ? $to : ($maximum ?? $start->toDateString()))->startOfDay();
        $last = $last->lessThan($start) ? $start : $last;
        $end = $last->addDay();
        $days = max(1, (int) $start->diffInDays($end));
        $bins = min(31, $days);
        $points = [];
        $expressions = $bindings = [];
        for ($i = 0; $i < $bins; $i++) {
            $lower = $start->addDays((int) floor($days * $i / $bins));
            $upper = $start->addDays((int) floor($days * ($i + 1) / $bins));
            $points[] = ['label' => $lower->format('d M'), 'date' => $lower->toDateString(), 'orders' => 0, 'units' => 0, 'sales' => $showRevenue ? '0.00' : null];
            $expressions[] = "COUNT(DISTINCT CASE WHEN orders.order_date >= ? AND orders.order_date < ? THEN orders.id END) AS count_{$i}";
            array_push($bindings, $lower->toDateString(), $upper->toDateString());
            $expressions[] = "COALESCE(SUM(CASE WHEN orders.order_date >= ? AND orders.order_date < ? THEN orders.ordered_units ELSE 0 END),0) AS units_{$i}";
            array_push($bindings, $lower->toDateString(), $upper->toDateString());
            if ($showRevenue) {
                $expressions[] = "COALESCE(SUM(CASE WHEN orders.order_date >= ? AND orders.order_date < ? AND orders.status = 'fulfilled' THEN orders.grand_total ELSE 0 END),0) AS sales_{$i}";
                array_push($bindings, $lower->toDateString(), $upper->toDateString());
            }
        }
        $groups = collect();
        foreach ($queries as $query) {
            $bounded = (clone $query)->whereDate('orders.order_date', '>=', $start->toDateString())->whereDate('orders.order_date', '<', $end->toDateString());
            $row = DB::query()->fromSub(app(OrderQuantityMetrics::class)->rows($bounded, includeAmount: $showRevenue), 'orders')
                ->selectRaw(implode(', ', $expressions), $bindings)->first();
            foreach ($points as $i => &$point) {
                $point['orders'] += (int) $row->{'count_'.$i};
                $point['units'] += (int) $row->{'units_'.$i};
                if ($showRevenue) {
                    $point['sales'] = bcadd($point['sales'], (string) $row->{'sales_'.$i}, 2);
                }
            }
            unset($point);
            $grouped = (clone $bounded)->reorder()->toBase()->select(['orders.marketplace_platform_id', 'orders.web_sales_channel'])
                ->selectRaw($showRevenue ? "COALESCE(SUM(CASE WHEN orders.status = 'fulfilled' THEN orders.grand_total ELSE 0 END),0) AS value" : 'COUNT(*) AS value')
                ->groupBy('orders.marketplace_platform_id', 'orders.web_sales_channel')->get();
            $groups = $groups->concat($grouped);
        }
        $platforms = MarketplacePlatform::query()->whereIn('id', $groups->pluck('marketplace_platform_id')->filter()->unique())->pluck('name', 'id');
        $channels = [];
        foreach ($groups as $group) {
            $label = $platforms->get($group->marketplace_platform_id)
                ?? WebSalesChannel::tryFrom($group->web_sales_channel ?? '')?->getLabel() ?? 'Manual / No Platform';
            $channels[$label] = bcadd($channels[$label] ?? '0.00', (string) $group->value, 2);
        }
        arsort($channels, SORT_NUMERIC);
        $total = array_reduce($channels, fn (string $sum, string $value): string => bcadd($sum, $value, 2), '0.00');
        if (count($channels) > 5) {
            $other = array_slice($channels, 4);
            $channels = array_slice($channels, 0, 4, true) + ['Other channels' => array_reduce($other, fn (string $sum, string $value): string => bcadd($sum, $value, 2), '0.00')];
        }
        $colors = ['#2463ff', '#a16aff', '#11c98b', '#ffbe23', '#a5b3ca'];
        $segments = [];
        foreach ($channels as $label => $value) {
            if ((float) $value <= 0) {
                continue;
            }
            $segments[] = ['label' => $label, 'value' => $value, 'percent' => (float) $total > 0 ? (float) $value / (float) $total * 100 : 0,
                'color' => $colors[count($segments) % count($colors)]];
        }

        return ['points' => $points, 'channels' => $segments, 'total' => $total, 'showRevenue' => $showRevenue,
            'from' => $start->format('d M Y'), 'to' => $last->format('d M Y'),
            'note' => $showRevenue ? 'Sales are fulfilled totals before refunds; Orders and Units follow recorded order date and status filters.' : 'Order counts and ordered units in your authorized scope. Sales amounts remain restricted.'];
    }
}
