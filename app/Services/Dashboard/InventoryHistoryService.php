<?php

namespace App\Services\Dashboard;

use App\Enums\InventoryPermission;
use App\Models\ProductInventory;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only, fail-closed reconstruction. Never changes the operational projections. */
final class InventoryHistoryService
{
    public const MAX_ROWS = 10000;

    public function forUser(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $authorization = app(InventoryAuthorization::class);
        if (! $authorization->allows($user, InventoryPermission::View)) {
            return [];
        }
        $ownership = app(EmployeeOwnedInventoryReadService::class);
        if ($ownership->isEmployeeView($user)) {
            return ['reason' => 'Historical allocation and reservation ownership requires scoped snapshots.'];
        }
        $financial = $authorization->allows($user, InventoryPermission::ViewFinancials);
        $columns = ['id', 'product_id', 'warehouse_id', 'created_at', 'available_quantity', 'reserved_quantity', 'damaged_quantity', 'qc_pending_quantity', 'marketplace_non_sellable_quantity'];
        if ($financial) {
            array_push($columns, 'average_cost', 'qc_pending_value', 'marketplace_non_sellable_value');
        }
        $query = ProductInventory::query()->select($columns);
        $ownership->apply($query->getQuery(), 'product_inventories.id', $user);
        $inventories = $query->limit(self::MAX_ROWS + 1)->get();
        if ($inventories->isEmpty()) {
            return ['reason' => 'No ledger-covered inventory exists in the authorized scope.'];
        }
        if ($inventories->count() > self::MAX_ROWS) {
            return ['reason' => 'History exceeds the bounded Dashboard reconstruction limit.'];
        }
        $movementColumns = ['id', 'product_inventory_id', 'occurred_at', 'available_before', 'available_after', 'available_delta', 'reserved_before', 'reserved_after', 'reserved_delta', 'damaged_before', 'damaged_after', 'damaged_delta'];
        if ($financial) {
            array_push($movementColumns, 'average_cost_before', 'average_cost_after');
        }
        $movements = DB::table('stock_movements')->whereIn('product_inventory_id', $inventories->pluck('id'))
            ->orderBy('product_inventory_id')->orderBy('occurred_at')->orderBy('id')->limit(self::MAX_ROWS + 1)->get($movementColumns);
        if ($movements->count() > self::MAX_ROWS) {
            return ['reason' => 'History exceeds the bounded Dashboard reconstruction limit.'];
        }
        $bucketColumns = ['stock_movement_id', 'bucket', 'quantity_before', 'quantity_after', 'quantity_delta'];
        if ($financial) {
            array_push($bucketColumns, 'value_before', 'value_after', 'value_delta');
        }
        $buckets = DB::table('stock_movement_bucket_changes')->whereIn('stock_movement_id', $movements->pluck('id'))->get($bucketColumns)->groupBy('stock_movement_id');
        $groups = $movements->groupBy('product_inventory_id');
        $locations = DB::table('warehouses')->whereIn('id', $inventories->pluck('warehouse_id'))->pluck('code', 'id');
        $now = CarbonImmutable::now();
        $end = $end->min($now);
        if ($end->lessThanOrEqualTo($start)) {
            return ['reason' => 'No observed inventory history in the selected range.'];
        }
        $seconds = $end->getTimestamp() - $start->getTimestamp();
        $points = [$start->subSecond()];
        for ($i = 1; $i <= 12; $i++) {
            $points[] = $start->addSeconds((int) floor($seconds * $i / 12))->subSecond();
        }
        $states = [];
        foreach ($inventories as $inventory) {
            $states[$inventory->id] = $this->statesAt($inventory, $groups->get($inventory->id, collect())->all(), $buckets->all(), $points, $financial);
            if ($states[$inventory->id] === null) {
                return ['reason' => 'Ledger coverage or reconciliation is incomplete for the selected range.'];
            }
        }
        $samples = [];
        foreach ($points as $index => $point) {
            $totals = ['inventory_units' => 0, 'sellable_inventory' => 0, 'damaged' => 0, 'qc_pending' => 0];
            if ($financial) {
                $totals['inventory_value'] = '0.0000';
            }
            foreach ($inventories as $inventory) {
                $state = $states[$inventory->id][$index];
                if ($state === null) {
                    return ['reason' => 'Ledger coverage or reconciliation is incomplete for the selected range.'];
                }
                $owned = $state['available'] + $state['damaged'] + $state['qc_pending'] + $state['marketplace_non_sellable'];
                $totals['inventory_units'] += $owned;
                $totals['sellable_inventory'] += $state['available'] - $state['reserved'];
                $totals['damaged'] += $state['damaged'];
                $totals['qc_pending'] += $state['qc_pending'];
                $location = 'warehouse:'.$locations->get($inventory->warehouse_id);
                $totals[$location] = ($totals[$location] ?? 0) + $owned;
                if ($financial) {
                    if ($state['cost'] === null || $state['qc_value'] === null || $state['non_sellable_value'] === null) {
                        $totals['inventory_value'] = null;
                    } elseif ($totals['inventory_value'] !== null) {
                        $totals['inventory_value'] = bcadd($totals['inventory_value'], bcadd(bcmul((string) ($state['available'] + $state['damaged']), $state['cost'], 4), bcadd($state['qc_value'], $state['non_sellable_value'], 4), 4), 4);
                    }
                }
            }
            $samples[] = $totals;
        }
        $result = ['reason' => 'Historical product eligibility and stock thresholds require snapshots.'];
        foreach (array_keys($samples[0]) as $metric) {
            $values = array_column($samples, $metric);
            if (in_array(null, $values, true)) {
                $result['unavailable'][$metric] = 'Historical valuation is incomplete; current costs are never backdated.';

                continue;
            }
            $result[$metric] = $this->series(array_slice($values, 1), $values[0], in_array($metric, ['damaged', 'qc_pending'], true), $start, $end);
        }
        // Company-owned KPIs include in-transit units/value. Physical movement
        // balances alone cannot prove historical outstanding shipments/losses.
        $productIds = $inventories->pluck('product_id');
        $hasTransfers = DB::table('stock_transfer_items')->whereIn('product_id', $productIds)->exists()
            || DB::table('marketplace_return_removal_items')->whereIn('product_id', $productIds)->exists();
        if ($hasTransfers) {
            unset($result['inventory_units'], $result['inventory_value']);
            $result['unavailable']['inventory_units'] = 'Historical in-transit stock requires reconciled shipment history or snapshots.';
            $result['unavailable']['inventory_value'] = 'Historical transit valuation requires recorded shipment costs and coverage.';
        }

        return $result;
    }

    /** All before/after links must reconcile to the current projection. */
    public function statesAt(object $inventory, array $movements, array $buckets, array $points, bool $financial): ?array
    {
        if ($movements === []) {
            return null;
        }
        $first = $movements[0];
        if ($points[0]->lessThan(CarbonImmutable::parse($first->occurred_at, 'UTC'))) {
            return null;
        }
        $state = ['available' => (int) $first->available_before, 'reserved' => (int) $first->reserved_before, 'damaged' => (int) $first->damaged_before, 'cost' => $financial ? $first->average_cost_before : null];
        foreach (['qc_pending' => 'qc_value', 'marketplace_non_sellable' => 'non_sellable_value'] as $bucket => $value) {
            $changes = [];
            foreach ($movements as $movement) {
                foreach ($buckets[$movement->id] ?? [] as $change) {
                    if ($change->bucket === $bucket) {
                        $changes[] = $change;
                        if ((int) $change->quantity_before !== 0 && $points[0]->lessThan(CarbonImmutable::parse($movement->occurred_at, 'UTC')) && count($changes) === 1) {
                            return null;
                        }
                    }
                }
            }
            // With no bucket events, nonzero current stock has no proven origin.
            $state[$bucket] = $changes === [] ? 0 : (int) $changes[0]->quantity_before;
            $state[$value] = $financial ? ($changes === [] ? '0.0000' : $changes[0]->value_before) : null;
        }
        $atPoints = [];
        $pointIndex = 0;
        foreach ($movements as $movement) {
            while (isset($points[$pointIndex]) && CarbonImmutable::parse($movement->occurred_at, 'UTC')->greaterThan($points[$pointIndex])) {
                $atPoints[$pointIndex++] = $state;
            }
            foreach (['available', 'reserved', 'damaged'] as $field) {
                if ($state[$field] !== (int) $movement->{$field.'_before'} || (int) $movement->{$field.'_after'} !== (int) $movement->{$field.'_before'} + (int) $movement->{$field.'_delta'}) {
                    return null;
                }
                $state[$field] = (int) $movement->{$field.'_after'};
            }
            if ($financial) {
                if (! $this->sameCost($state['cost'], $movement->average_cost_before)) {
                    return null;
                }
                $state['cost'] = $movement->average_cost_after;
            }
            foreach ($buckets[$movement->id] ?? [] as $change) {
                $field = $change->bucket;
                if (! in_array($field, ['qc_pending', 'marketplace_non_sellable'], true)
                    || $state[$field] !== (int) $change->quantity_before
                    || (int) $change->quantity_after !== (int) $change->quantity_before + (int) $change->quantity_delta) {
                    return null;
                }
                $state[$field] = (int) $change->quantity_after;
                if ($financial) {
                    $value = $field === 'qc_pending' ? 'qc_value' : 'non_sellable_value';
                    if (! $this->sameCost($state[$value], $change->value_before) || ! $this->sameCost(bcadd($change->value_before, $change->value_delta, 4), $change->value_after)) {
                        return null;
                    }
                    $state[$value] = $change->value_after;
                }
            }
        }
        foreach (['available', 'reserved', 'damaged', 'qc_pending', 'marketplace_non_sellable'] as $field) {
            if ($state[$field] !== (int) $inventory->{$field.'_quantity'}) {
                return null;
            }
        }
        if ($financial && (! $this->sameCost($state['cost'], $inventory->average_cost)
            || ! $this->sameCost($state['qc_value'], $inventory->qc_pending_value)
            || ! $this->sameCost($state['non_sellable_value'], $inventory->marketplace_non_sellable_value))) {
            return null;
        }
        while (isset($points[$pointIndex])) {
            $atPoints[$pointIndex++] = $state;
        }

        return $atPoints;
    }

    private function sameCost(?string $left, ?string $right): bool
    {
        return $left === null || $right === null ? $left === $right : bccomp($left, $right, 4) === 0;
    }

    public function series(array $values, int|string $previous, bool $lowerIsBetter, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $last = $values[array_key_last($values)];
        $difference = (float) $last - (float) $previous;
        $direction = $difference > 0 ? 'up' : ($difference < 0 ? 'down' : 'flat');
        $tone = $difference === 0.0 ? 'neutral' : ($lowerIsBetter ? ($difference < 0 ? 'good' : 'bad') : 'neutral');

        return ['values' => $values, 'value' => $last, 'from' => $start->toIso8601String(), 'to' => $end->toIso8601String(),
            'label' => 'Period-end balance versus opening balance', 'trend' => ['direction' => $direction, 'tone' => $tone,
                'label' => (float) $previous === 0.0 ? ((float) $last === 0.0 ? '0%' : 'No comparison') : sprintf('%+.1f%%', $difference / abs((float) $previous) * 100)]];
    }
}
