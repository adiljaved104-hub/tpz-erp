<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** Current quantities for an authorized return cohort; no stock or financial writes. */
final class ReturnQuantityMetrics
{
    public function rows(Builder $authorized): QueryBuilder
    {
        $scope = clone $authorized;
        $scope->getQuery()->limit = null;
        $scope->getQuery()->offset = null;
        $ids = $scope->reorder()->toBase()->select('customer_returns.id')->distinct();
        $itemIds = DB::table('customer_return_items')->whereIn('customer_return_id', clone $ids)->select('id');

        // An inspection may identify its return item directly or through a removal.
        // Resolve that identity once: never add both paths or join damage events.
        $identity = 'COALESCE(qc.customer_return_item_id, qc_removal.customer_return_item_id)';
        $inspections = DB::table('customer_return_inspections as qc')
            ->leftJoin('marketplace_return_removal_items as qc_removal', 'qc_removal.id', '=', 'qc.marketplace_return_removal_item_id')
            ->whereIn(DB::raw($identity), $itemIds)->selectRaw($identity.' AS return_item_id')
            ->selectRaw("SUM(qc.quantity) AS units, SUM(CASE WHEN qc.result = 'sellable' THEN qc.quantity ELSE 0 END) AS sellable, SUM(CASE WHEN qc.result = 'damaged' THEN qc.quantity ELSE 0 END) AS damaged")
            ->groupByRaw($identity);
        $receipts = DB::table('marketplace_return_removal_items')->whereIn('customer_return_item_id', clone $itemIds)
            ->select('customer_return_item_id')->selectRaw('SUM(received_quantity) AS units')->groupBy('customer_return_item_id');
        $dispositions = DB::table('customer_return_marketplace_dispositions')->whereIn('customer_return_item_id', clone $itemIds)
            ->select('customer_return_item_id')->selectRaw("SUM(quantity) AS units, SUM(CASE WHEN result = 'sellable' THEN quantity ELSE 0 END) AS sellable")->groupBy('customer_return_item_id');
        $marketplaceReturns = DB::table('customer_return_items as route_lines')->whereIn('route_lines.customer_return_id', clone $ids)
            ->where(function (QueryBuilder $query): void {
                $query->whereExists(fn (QueryBuilder $removals) => $removals->selectRaw('1')->from('marketplace_return_removal_items')
                    ->whereColumn('customer_return_item_id', 'route_lines.id'))
                    ->orWhereExists(fn (QueryBuilder $dispositions) => $dispositions->selectRaw('1')->from('customer_return_marketplace_dispositions')
                        ->whereColumn('customer_return_item_id', 'route_lines.id'));
            })->select('route_lines.customer_return_id')->distinct();

        // A removal receipt updates the parent timestamp after its first line.
        // For that route every item needs its own actual receipt, including
        // sibling lines with no disposition/removal yet. Only full direct
        // receipts can use the parent's all-lines receipt marker.
        $received = "CASE WHEN customer_returns.status = 'cancelled' THEN 0 WHEN metric_quarantine.id IS NOT NULL THEN COALESCE(metric_quarantine.actual_custody_quantity, 0) WHEN metric_marketplace_return.customer_return_id IS NOT NULL THEN COALESCE(metric_receipts.units, 0) WHEN customer_returns.received_at IS NOT NULL THEN return_lines.return_quantity ELSE 0 END";
        $nonCancelled = "customer_returns.status <> 'cancelled'";
        $pending = "CASE WHEN ({$received}) > COALESCE(metric_qc.units, 0) THEN ({$received}) - COALESCE(metric_qc.units, 0) ELSE 0 END";
        $pendingReceipt = "return_lines.return_quantity - ({$received}) - COALESCE(metric_dispositions.sellable, 0)";
        $items = DB::table('customer_return_items as return_lines')
            ->join('customer_returns', 'customer_returns.id', '=', 'return_lines.customer_return_id')
            ->whereIn('customer_returns.id', clone $ids)
            ->leftJoinSub($inspections, 'metric_qc', 'metric_qc.return_item_id', '=', 'return_lines.id')
            ->leftJoinSub($receipts, 'metric_receipts', 'metric_receipts.customer_return_item_id', '=', 'return_lines.id')
            ->leftJoinSub($dispositions, 'metric_dispositions', 'metric_dispositions.customer_return_item_id', '=', 'return_lines.id')
            ->leftJoinSub($marketplaceReturns, 'metric_marketplace_return', 'metric_marketplace_return.customer_return_id', '=', 'customer_returns.id')
            // Unique per return item; identity exceptions never enter normal QC.
            ->leftJoin('customer_return_quarantines as metric_quarantine', 'metric_quarantine.customer_return_item_id', '=', 'return_lines.id')
            ->select('return_lines.customer_return_id')
            ->selectRaw("SUM(CASE WHEN {$nonCancelled} THEN return_lines.return_quantity ELSE 0 END) AS units")
            ->selectRaw("SUM({$received}) AS received_units")
            ->selectRaw("SUM(CASE WHEN metric_quarantine.id IS NULL AND customer_returns.status IN ('draft', 'qc_pending') AND ({$pendingReceipt}) > 0 THEN {$pendingReceipt} ELSE 0 END) AS pending_units")
            ->selectRaw("SUM(CASE WHEN metric_quarantine.id IS NULL AND customer_returns.status = 'qc_pending' THEN {$pending} ELSE 0 END) AS pending_qc_units")
            ->selectRaw("SUM(CASE WHEN {$nonCancelled} THEN COALESCE(metric_qc.units, 0) ELSE 0 END) AS qc_units")
            ->selectRaw("SUM(CASE WHEN {$nonCancelled} THEN COALESCE(metric_qc.sellable, 0) + COALESCE(metric_dispositions.sellable, 0) ELSE 0 END) AS sellable_units")
            ->selectRaw("SUM(CASE WHEN {$nonCancelled} THEN COALESCE(metric_qc.damaged, 0) ELSE 0 END) AS damaged_units")
            ->groupBy('return_lines.customer_return_id');

        return DB::table('customer_returns')->whereIn('customer_returns.id', clone $ids)
            ->leftJoinSub($items, 'metric_return_items', 'metric_return_items.customer_return_id', '=', 'customer_returns.id')
            ->select(['customer_returns.id', 'customer_returns.status', 'customer_returns.created_at'])
            ->selectRaw('COALESCE(metric_return_items.units, 0) AS units, COALESCE(metric_return_items.received_units, 0) AS received_units, COALESCE(metric_return_items.pending_units, 0) AS pending_units, COALESCE(metric_return_items.pending_qc_units, 0) AS pending_qc_units, COALESCE(metric_return_items.qc_units, 0) AS qc_units, COALESCE(metric_return_items.sellable_units, 0) AS sellable_units, COALESCE(metric_return_items.damaged_units, 0) AS damaged_units');
    }

    public function summary(Builder $authorized, ?CarbonImmutable $start = null, ?CarbonImmutable $end = null): array
    {
        $scope = clone $authorized;
        $seconds = $start !== null && $end !== null ? $end->getTimestamp() - $start->getTimestamp() : null;
        $previous = $seconds !== null ? $start->subSeconds($seconds) : null;
        if ($previous !== null) {
            $scope->where('customer_returns.created_at', '>=', $previous->utc()->toDateTimeString())
                ->where('customer_returns.created_at', '<', $end->utc()->toDateTimeString());
        }
        $definitions = [
            'total' => ['1 = 1', 'units'],
            'pending' => ['pending_units > 0', 'pending_units'],
            'received' => ['received_units > 0', 'received_units'],
            'qc_pending' => ['pending_qc_units > 0', 'pending_qc_units'],
            'qc_completed' => ['qc_units > 0', 'qc_units'],
            'sellable' => ['sellable_units > 0', 'sellable_units'],
            'damaged' => ['damaged_units > 0', 'damaged_units'],
            'completed' => ["status = 'completed'", 'units'],
            'open' => ["status NOT IN ('completed', 'cancelled')", 'units'],
        ];
        $sql = $bindings = [];
        $date = fn (CarbonImmutable $value): string => $value->utc()->toDateTimeString();
        foreach ($definitions as $key => [$condition, $units]) {
            $current = $seconds !== null ? "({$condition}) AND created_at >= ? AND created_at < ?" : $condition;
            $sql[] = "COUNT(DISTINCT CASE WHEN {$current} THEN id END) AS {$key}_records";
            if ($seconds !== null) {
                array_push($bindings, $date($start), $date($end));
            }
            $sql[] = "COALESCE(SUM(CASE WHEN {$current} THEN {$units} ELSE 0 END), 0) AS {$key}_units";
            if ($seconds !== null) {
                array_push($bindings, $date($start), $date($end));
                $sql[] = "COUNT(DISTINCT CASE WHEN ({$condition}) AND created_at >= ? AND created_at < ? THEN id END) AS {$key}_previous";
                array_push($bindings, $date($previous), $date($start));
                for ($i = 0; $i < 12; $i++) {
                    $lower = $start->addSeconds((int) floor($seconds * $i / 12));
                    $upper = $i === 11 ? $end : $start->addSeconds((int) floor($seconds * ($i + 1) / 12));
                    $sql[] = "COUNT(DISTINCT CASE WHEN ({$condition}) AND created_at >= ? AND created_at < ? THEN id END) AS {$key}_bucket_{$i}";
                    array_push($bindings, $date($lower), $date($upper));
                }
            }
        }
        $row = DB::query()->fromSub($this->rows($scope), 'metric_returns')->selectRaw(implode(', ', $sql), $bindings)->first();
        $summary = [];
        foreach ($definitions as $key => $_) {
            $summary[$key] = ['records' => (int) $row->{$key.'_records'}, 'units' => (int) $row->{$key.'_units'}];
            if ($seconds !== null) {
                $values = [];
                for ($i = 0; $i < 12; $i++) {
                    $values[] = (int) $row->{$key.'_bucket_'.$i};
                }
                $summary[$key] += app(DashboardTrendSeries::class)->presentCounts(
                    $summary[$key]['records'], (int) $row->{$key.'_previous'}, $values,
                );
            }
        }

        return $summary;
    }
}
