<?php

namespace App\Services\InventoryAnalytics;

use App\Enums\InventoryPermission;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Dashboard\InventoryHistoryService;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Immutable observations only: never interpolate a missing balance or backfill from live costs. */
final class InventorySnapshotHistory
{
    public function forUser(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $auth = app(InventoryAuthorization::class);
        if (! $auth->allows($user, InventoryPermission::View) || ! config('inventory_analytics.read_enabled') || ! Schema::hasTable('inventory_analytics_captures')) {
            return [];
        }
        $start = $start->utc();
        $end = $end->utc()->min(CarbonImmutable::now('UTC'));
        if ($end->lessThan($start)) {
            return [];
        }
        $headers = DB::table('inventory_analytics_captures')->whereNotNull('published_at')
            ->where('schema_version', 1)->where('calculation_version', 1)->where('basis', 'observed')->where('environment_tag', app()->environment())
            ->whereBetween('observed_at', [$start->subMinutes(90)->format('Y-m-d H:i:s.u'), $end->format('Y-m-d H:i:s.u')])->orderBy('observed_at')->orderBy('id')
            ->get(['id', 'observed_at', 'low_stock_threshold']);
        if ($headers->isEmpty()) {
            return [];
        }
        $opening = $headers->filter(fn ($h) => CarbonImmutable::parse($h->observed_at, 'UTC')->lessThanOrEqualTo($start))->last();
        $within = $headers->filter(fn ($h) => CarbonImmutable::parse($h->observed_at, 'UTC')->greaterThan($start))->values();
        if ($within->isEmpty()) {
            return [];
        }
        $comparison = $opening !== null && CarbonImmutable::parse($within->last()->observed_at, 'UTC')->diffInMinutes($end) <= config('inventory_analytics.max_gap_minutes', 90);
        $previous = $opening;
        foreach ($within as $header) {
            if ($previous !== null && CarbonImmutable::parse($previous->observed_at, 'UTC')->diffInMinutes(CarbonImmutable::parse($header->observed_at, 'UTC')) > config('inventory_analytics.max_gap_minutes', 90)) {
                $comparison = false;
            }
            $previous = $header;
        }
        // At most twelve real observation points plus an optional opening. No repeated
        // artificial points, interpolation or per-card/per-point database requests.
        $points = collect();
        for ($i = 0, $count = min(12, $within->count()); $i < $count; $i++) {
            $points->push($within[(int) round($i * ($within->count() - 1) / max(1, $count - 1))]);
        }
        $selected = $opening ? collect([$opening])->merge($points) : $points;
        $ids = $selected->pluck('id')->all();
        $employee = app(EmployeeOwnedInventoryReadService::class)->isEmployeeView($user);
        $financial = ! $employee && $auth->allows($user, InventoryPermission::ViewFinancials);
        $watermarks = DB::table('inventory_analytics_source_watermarks')->whereIn('capture_id', $ids)->get(['capture_id', 'source_code', 'validation_code'])->groupBy('capture_id');
        $base = $this->positions($user, $ids, $employee, $financial);
        $company = DB::query()->fromSub($this->perProduct(clone $base, $employee, $financial), 'product_totals')
            ->select('capture_id')->selectRaw('SUM(units) AS units, SUM(sellable) AS sellable, SUM(damaged) AS damaged, SUM(qc) AS qc, SUM(CASE WHEN sellable>0 AND sellable<=threshold THEN 1 ELSE 0 END) AS low_stock, SUM(CASE WHEN sellable<=0 THEN 1 ELSE 0 END) AS out_of_stock, MAX(units_bad) AS units_bad, MAX(sellable_bad) AS sellable_bad, MAX(damaged_bad) AS damaged_bad, MAX(qc_bad) AS qc_bad, MAX(facts_bad) AS facts_bad')
            ->when($financial, fn ($q) => $q->selectRaw('SUM(value_amount) AS value_amount, MAX(value_bad) AS value_bad'))
            ->groupBy('capture_id')->get()->keyBy('capture_id');
        $warehouse = $this->perLocation(clone $base, $employee)->get()->groupBy('capture_id');
        $transit = $employee ? collect() : $this->transit($user, $ids, $financial)->get()->keyBy('capture_id');
        $result = ['reason' => 'No complete observed dataset for this metric in the selected scope.'];
        $series = [];
        foreach ($selected as $header) {
            $id = $header->id;
            $sources = $watermarks->get($id, collect())->keyBy('source_code');
            $complete = fn (array $names): bool => collect($names)->every(fn ($name) => (int) ($sources->get($name)?->validation_code ?? 0) > 0);
            $physical = $complete(['products', 'warehouses', 'product_inventories']);
            $reserved = $physical && $complete(['inventory_reservations']);
            $allocated = $reserved && $complete(['inventory_allocation_accounts', 'inventory_allocation_balances']);
            $row = $company->get($id);
            // An empty authorized domain is a known zero only when all required domains
            // were collected. A missing value/coverage inside a domain is never zero.
            $bad = fn (string $field): bool => (int) ($row?->{$field} ?? 0) > 0;
            $transitRow = $transit->get($id);
            $transitComplete = $complete(['stock_transfer_items', 'marketplace_return_removal_items']) && (int) ($transitRow?->quantity_bad ?? 0) === 0;
            $unitsKnown = ($employee ? $allocated : $physical && $transitComplete) && ! $bad('units_bad');
            $series['inventory_units'][] = $unitsKnown ? (int) ($row?->units ?? 0) + (int) ($transitRow?->units ?? 0) : null;
            $sellableKnown = ($employee ? $allocated : $reserved) && ! $bad('sellable_bad');
            $series['sellable_inventory'][] = $sellableKnown ? (int) ($row?->sellable ?? 0) : null;
            $series['low_stock'][] = $sellableKnown && ! $bad('facts_bad') ? (int) ($row?->low_stock ?? 0) : null;
            $series['out_of_stock'][] = $sellableKnown && ! $bad('facts_bad') ? (int) ($row?->out_of_stock ?? 0) : null;
            $series['damaged'][] = ! $employee && $physical && ! $bad('damaged_bad') ? (int) ($row?->damaged ?? 0) : null;
            $series['qc_pending'][] = ! $employee && $physical && ! $bad('qc_bad') ? (int) ($row?->qc ?? 0) : null;
            if ($financial) {
                $series['inventory_value'][] = $unitsKnown && ! $bad('value_bad') && (int) ($transitRow?->value_bad ?? 0) === 0
                    ? bcadd((string) ($row?->value_amount ?? '0'), (string) ($transitRow?->value_amount ?? '0'), 4) : null;
            }
            foreach ($warehouse->get($id, collect()) as $location) {
                $series['warehouse:'.$location->code][$id] = ($employee ? $allocated : $physical) && (int) $location->units_bad === 0 ? (int) $location->units : null;
            }
        }
        foreach ($series as $metric => $values) {
            if (str_starts_with($metric, 'warehouse:')) {
                $values = array_map(fn ($id) => $values[$id] ?? null, $ids);
            }
            if (in_array(null, $values, true)) {
                $result['unavailable'][$metric] = 'Required observed '.$metric.' facts are incomplete in this scope; partial sums are not shown.';

                continue;
            }
            $actualValues = $opening ? array_slice($values, 1) : $values;
            $history = app(InventoryHistoryService::class)->series($actualValues, $opening ? $values[0] : $actualValues[0], in_array($metric, ['low_stock', 'out_of_stock', 'damaged', 'qc_pending'], true), $start, $end);
            $history['basis'] = 'observed';
            $history['timestamps'] = $points->pluck('observed_at')->all();
            $history['label'] = 'Observed snapshots (not ledger reconstruction); actual UTC observations: '.implode(', ', $history['timestamps']);
            $history['summaryLabel'] = $employee ? 'Observed allocated balance' : 'Observed balance';
            $history['comparisonValid'] = $comparison;
            if (! $comparison) {
                $history['trend'] = ['direction' => 'flat', 'tone' => 'neutral', 'label' => 'No comparison'];
                $history['label'] .= '; incomplete interval/opening coverage; no period comparison';
            }
            $result[$metric] = $history;
        }

        return $result;
    }

    private function positions(User $user, array $ids, bool $employee, bool $financial): Builder
    {
        $query = DB::table('inventory_analytics_positions as p')->join('inventory_analytics_captures as c', 'c.id', '=', 'p.capture_id')
            ->join('inventory_analytics_products as d', fn ($join) => $join->on('d.capture_id', '=', 'p.capture_id')->on('d.product_id', '=', 'p.product_id'))
            ->join('inventory_analytics_warehouses as w', fn ($join) => $join->on('w.capture_id', '=', 'p.capture_id')->on('w.warehouse_id', '=', 'p.warehouse_id'))
            ->whereIn('p.capture_id', $ids);
        if (app(ResponsibilityProductScopeService::class)->requiresScope($user)) {
            $query->whereIn('p.inventory_id', app(ResponsibilityProductScopeService::class)->inventoryIds($user))
                ->whereExists(fn ($current) => $current->selectRaw('1')->from('product_inventories as current_position')
                    ->whereColumn('current_position.id', 'p.inventory_id')->whereColumn('current_position.product_id', 'p.product_id')->whereColumn('current_position.warehouse_id', 'p.warehouse_id'));
        }
        if ($employee) {
            $query->join('inventory_analytics_allocations as a', fn ($join) => $join->on('a.capture_id', '=', 'p.capture_id')->on('a.inventory_id', '=', 'p.inventory_id'))
                ->join('inventory_analytics_accounts as ac', fn ($join) => $join->on('ac.capture_id', '=', 'a.capture_id')->on('ac.account_id', '=', 'a.account_id'))
                ->where('ac.employee_id', $user->employee->id)->where('ac.account_type', 'employee')->where('ac.is_system', false)->where('ac.is_active', true)
                ->whereIn('ac.account_id', DB::table('inventory_allocation_accounts')->where('employee_id', $user->employee->id)->where('type', 'employee')->where('is_system', false)->where('status', true)->select('id'));
        }
        if ($financial) {
            $query->leftJoin('inventory_analytics_position_values as v', fn ($join) => $join->on('v.capture_id', '=', 'p.capture_id')->on('v.inventory_id', '=', 'p.inventory_id'));
        }

        return $query;
    }

    private function expressions(bool $employee): array
    {
        if ($employee) {
            return ['a.allocated_qty', 'a.allocated_qty-a.reserved_qty', '0', '0', '(a.allocated_coverage=0 OR a.physical_reconciliation_code=0)', '(a.allocated_coverage=0 OR a.reserved_coverage=0 OR a.physical_reconciliation_code=0)', '1', '1'];
        }

        return ['p.available_qty+p.damaged_qty+p.qc_qty+p.non_sellable_qty', 'p.available_qty-p.reserved_qty', 'p.damaged_qty', 'p.qc_qty', '(p.available_coverage=0 OR p.damaged_coverage=0 OR p.qc_coverage=0 OR p.non_sellable_coverage=0)', '(p.available_coverage=0 OR p.reserved_coverage=0)', 'p.damaged_coverage=0', 'p.qc_coverage=0'];
    }

    private function perProduct(Builder $query, bool $employee, bool $financial): Builder
    {
        [$units, $sellable, $damaged, $qc, $unitsBad, $sellableBad, $damagedBad, $qcBad] = $this->expressions($employee);
        $query->select(['p.capture_id', 'p.product_id', 'c.low_stock_threshold as threshold'])
            ->selectRaw("SUM($units) AS units, SUM($sellable) AS sellable, SUM($damaged) AS damaged, SUM($qc) AS qc, MAX(CASE WHEN $unitsBad THEN 1 ELSE 0 END) AS units_bad, MAX(CASE WHEN $sellableBad THEN 1 ELSE 0 END) AS sellable_bad, MAX(CASE WHEN $damagedBad THEN 1 ELSE 0 END) AS damaged_bad, MAX(CASE WHEN $qcBad THEN 1 ELSE 0 END) AS qc_bad, MAX(CASE WHEN d.facts_coverage=0 OR w.facts_coverage=0 THEN 1 ELSE 0 END) AS facts_bad")
            ->groupBy('p.capture_id', 'p.product_id', 'c.low_stock_threshold');
        if ($financial) {
            $query->selectRaw('SUM((p.available_qty+p.damaged_qty)*COALESCE(v.average_cost,0)+v.qc_value+v.non_sellable_value) AS value_amount, MAX(CASE WHEN v.inventory_id IS NULL OR ((p.available_qty+p.damaged_qty)>0 AND v.cost_coverage=0) OR v.qc_value_coverage=0 OR v.non_sellable_value_coverage=0 THEN 1 ELSE 0 END) AS value_bad');
        }

        return $query;
    }

    private function perLocation(Builder $query, bool $employee): Builder
    {
        [$units, , , , $unitsBad] = $this->expressions($employee);

        // Financial joins never contribute to quantity coverage.
        return $query->select('p.capture_id', 'w.code')->selectRaw("SUM($units) AS units, MAX(CASE WHEN $unitsBad OR w.facts_coverage=0 THEN 1 ELSE 0 END) AS units_bad")->groupBy('p.capture_id', 'w.code');
    }

    private function transit(User $user, array $ids, bool $financial): Builder
    {
        $query = DB::table('inventory_analytics_transit_positions as t')->leftJoin('inventory_analytics_positions as p', fn ($j) => $j->on('p.capture_id', '=', 't.capture_id')->on('p.inventory_id', '=', 't.source_inventory_id'))
            ->whereIn('t.capture_id', $ids);
        // Unknown lineage prevents a certified scoped total; it never reveals the unresolved amount.
        $query->when(app(ResponsibilityProductScopeService::class)->requiresScope($user), fn ($query) => $query->where(function ($scope) use ($user): void {
            $scope->whereNull('t.source_inventory_id')->orWhere(fn ($known) => $known
                ->whereIn('p.inventory_id', app(ResponsibilityProductScopeService::class)->inventoryIds($user))
                ->whereExists(fn ($current) => $current->selectRaw('1')->from('product_inventories as current_position')
                    ->whereColumn('current_position.id', 'p.inventory_id')->whereColumn('current_position.product_id', 'p.product_id')->whereColumn('current_position.warehouse_id', 'p.warehouse_id')));
        }));
        $query->select('t.capture_id')->selectRaw('SUM(t.outstanding_qty) AS units, MAX(CASE WHEN t.quantity_coverage=0 OR t.lineage_coverage=0 THEN 1 ELSE 0 END) AS quantity_bad')->groupBy('t.capture_id');
        if ($financial) {
            $query->leftJoin('inventory_analytics_transit_values as tv', fn ($j) => $j->on('tv.capture_id', '=', 't.capture_id')->on('tv.source_kind', '=', 't.source_kind')->on('tv.source_item_id', '=', 't.source_item_id'))
                ->selectRaw('SUM(t.outstanding_qty*tv.dispatch_unit_cost) AS value_amount, MAX(CASE WHEN tv.source_item_id IS NULL OR tv.cost_coverage=0 THEN 1 ELSE 0 END) AS value_bad');
        }

        return $query;
    }
}
