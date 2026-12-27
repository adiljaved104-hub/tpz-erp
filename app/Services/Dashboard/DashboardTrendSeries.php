<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** One bounded aggregate replaces the old three count queries per KPI. */
final class DashboardTrendSeries
{
    public function summarize(Builder $query, string $column, CarbonImmutable $start, CarbonImmutable $end, bool $dateOnly = false): array
    {
        $seconds = $end->getTimestamp() - $start->getTimestamp();
        $prior = $start->subSeconds($seconds);
        $format = fn (CarbonImmutable $date): string => $dateOnly ? $date->toDateString() : $date->utc()->toDateTimeString();
        // Calendar dates cannot honestly supply an hourly Today curve.
        $bins = $dateOnly ? max(1, min(12, (int) $start->diffInDays($end))) : 12;
        $grammar = $query->getQuery()->getGrammar();
        $field = $grammar->wrap($column);
        $sql = [];
        $bindings = [];
        foreach ([['previous', $prior, $start], ['current', $start, $end]] as [$name, $from, $to]) {
            $sql[] = "COALESCE(SUM(CASE WHEN {$field} >= ? AND {$field} < ? THEN 1 ELSE 0 END), 0) AS {$name}";
            array_push($bindings, $format($from), $format($to));
        }
        for ($i = 0; $i < $bins; $i++) {
            $from = $dateOnly ? $start->addDays((int) floor($start->diffInDays($end) * $i / $bins)) : $start->addSeconds((int) floor($seconds * $i / $bins));
            $to = $i === $bins - 1 ? $end : ($dateOnly ? $start->addDays((int) floor($start->diffInDays($end) * ($i + 1) / $bins)) : $start->addSeconds((int) floor($seconds * ($i + 1) / $bins)));
            $sql[] = "COALESCE(SUM(CASE WHEN {$field} >= ? AND {$field} < ? THEN 1 ELSE 0 END), 0) AS bucket_{$i}";
            array_push($bindings, $format($from), $format($to));
        }
        $row = (clone $query)->reorder()->where($column, '>=', $format($prior))->where($column, '<', $format($end))->select([])->selectRaw(implode(', ', $sql), $bindings)->toBase()->first();
        $current = (int) $row->current;
        $previous = (int) $row->previous;
        $values = [];
        for ($i = 0; $i < $bins; $i++) {
            $values[] = (int) $row->{'bucket_'.$i};
        }

        return $this->presentCounts($current, $previous, $values, $dateOnly);
    }

    public function presentCounts(int $current, int $previous, array $values, bool $dateOnly = false): array
    {
        return [
            'value' => $current,
            'series' => $values,
            'seriesLabel' => $dateOnly ? 'Records by order date; intraday history unavailable' : 'Records created in equal intervals of the selected period',
            'trend' => [
                'label' => $previous === 0 ? ($current === 0 ? '0%' : 'New') : sprintf('%+.0f%%', ($current - $previous) / $previous * 100),
                'direction' => $current > $previous ? 'up' : ($current < $previous ? 'down' : 'flat'),
                'title' => "Selected period: {$current}; previous equal period: {$previous}",
            ],
        ];
    }
}
