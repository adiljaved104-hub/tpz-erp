<?php

namespace App\Services\Dashboard;

use App\Enums\InventoryPermission;
use App\Models\ProductInventory;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use App\Services\InventoryAnalytics\InventorySnapshotHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only, fail-closed reconstruction. Never changes the operational projections. */
final class InventoryHistoryService
{
    public const MAX_ROWS = 10000;

    public function forUser(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if (! app(InventoryAuthorization::class)->allows($user, InventoryPermission::View)) {
            return [];
        }
        $observed = app(InventorySnapshotHistory::class)->forUser($user, $start, $end);
        $ledger = $this->ledgerForUser($user, $start, $end);
        // Prefer complete reconciled ledger history independently per metric. Observations
        // fill only absent metrics; never concatenate differently based series.
        foreach ($observed as $metric => $history) {
            if (is_array($history) && isset($history['values']) && ! isset($ledger[$metric])) {
                $ledger[$metric] = $history;
                unset($ledger['unavailable'][$metric]);
            }
        }

        return $ledger;
    }

    private function ledgerForUser(User $user, CarbonImmutable $start, CarbonImmutable $end): array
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
        $result = $this->evaluate($inventories->all(), $movements->all(), $buckets->flatten(1)->all(), $locations->all(), $points, $financial, $start, $end);
        // Transit remains a separate unverified component of company units/value.
        $inventoryIds = $inventories->pluck('id');
        $hasTransfers = DB::table('stock_transfer_items')->whereIn('source_product_inventory_id', $inventoryIds)->exists()
            || DB::table('marketplace_return_removal_items')->whereIn('source_product_inventory_id', $inventoryIds)->exists();
        if ($hasTransfers) {
            unset($result['inventory_units'], $result['inventory_value']);
            $result['unavailable']['inventory_units'] = 'Historical in-transit stock requires reconciled shipment history or snapshots.';
            $result['unavailable']['inventory_value'] = 'Historical transit valuation requires recorded shipment costs and coverage.';
        }

        return $result;
    }

    /** No database access: each metric requires every row in its own authorized dataset. */
    public function evaluate(array $inventories, array $movements, array $bucketRows, array $locations, array $points, bool $financial, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $groups = [];
        $buckets = [];
        $baselines = [];
        foreach ($movements as $movement) {
            $groups[$movement->product_inventory_id][] = $movement;
        }
        $times = [];
        foreach ($movements as $movement) {
            $times[$movement->id] = $movement->occurred_at;
        }
        foreach ($bucketRows as $bucket) {
            $buckets[$bucket->stock_movement_id][] = $bucket;
            $time = $times[$bucket->stock_movement_id];
            $baselines[$bucket->bucket] = isset($baselines[$bucket->bucket]) ? min($baselines[$bucket->bucket], $time) : $time;
        }
        $rows = [];
        foreach ($inventories as $inventory) {
            $rows[] = ['warehouse' => $locations[$inventory->warehouse_id], 'fields' => $this->fieldsAt($inventory, $groups[$inventory->id] ?? [], $buckets, $points, $financial, $baselines)];
        }
        $required = [
            'inventory_units' => ['available', 'damaged', 'qc_pending', 'marketplace_non_sellable'],
            'sellable_inventory' => ['available', 'reserved'],
            'damaged' => ['damaged'], 'qc_pending' => ['qc_pending'],
        ];
        if ($financial) {
            $required['inventory_value'] = $required['inventory_units'];
        }
        $result = ['reason' => 'Historical coverage is incomplete; product eligibility and stock thresholds require snapshots.'];
        foreach (array_unique(array_column($rows, 'warehouse')) as $code) {
            $required['warehouse:'.$code] = $required['inventory_units'];
        }
        foreach ($required as $metric => $fields) {
            $scope = str_starts_with($metric, 'warehouse:') ? array_values(array_filter($rows, fn ($row) => $row['warehouse'] === substr($metric, 10))) : $rows;
            $values = $this->aggregate($scope, $fields, $metric, count($points));
            if ($values === null) {
                $result['unavailable'][$metric] = 'Incomplete required ledger coverage or reconciliation for this metric and scope.';

                continue;
            }
            $result[$metric] = $this->series(array_slice($values, 1), $values[0], in_array($metric, ['damaged', 'qc_pending'], true), $start, $end);
        }

        return $result;
    }

    private function aggregate(array $rows, array $required, string $metric, int $count): ?array
    {
        if ($rows === []) {
            return null;
        }
        $values = array_fill(0, $count, $metric === 'inventory_value' ? '0.0000' : 0);
        foreach ($rows as $row) {
            $fields = $row['fields'];
            foreach ($required as $field) {
                if ($fields[$field] === null) {
                    return null;
                }
            }
            for ($i = 0; $i < $count; $i++) {
                if ($metric === 'inventory_value') {
                    $pooled = $fields['available'][$i] + $fields['damaged'][$i];
                    $cost = $fields['cost'][$i] ?? null;
                    $qc = $fields['qc_value'][$i] ?? null;
                    $nonSellable = $fields['non_sellable_value'][$i] ?? null;
                    if (($pooled !== 0 && $cost === null) || $qc === null || $nonSellable === null) {
                        return null;
                    }
                    $value = bcadd(bcmul((string) $pooled, $cost ?? '0', 4), bcadd($qc, $nonSellable, 4), 4);
                    $values[$i] = bcadd($values[$i], $value, 4);
                } else {
                    $values[$i] += match ($metric) {
                        'sellable_inventory' => $fields['available'][$i] - $fields['reserved'][$i],
                        'damaged' => $fields['damaged'][$i], 'qc_pending' => $fields['qc_pending'][$i],
                        default => $fields['available'][$i] + $fields['damaged'][$i] + $fields['qc_pending'][$i] + $fields['marketplace_non_sellable'][$i],
                    };
                }
            }
        }

        return $values;
    }

    /** Independent field histories; null means unavailable, never an omitted row. */
    public function fieldsAt(object $inventory, array $movements, array $buckets, array $points, bool $financial, array $baselines = []): array
    {
        $fields = [];
        $events = [];
        $first = $movements[0] ?? null;
        $birth = isset($inventory->created_at) ? CarbonImmutable::parse($inventory->created_at, 'UTC') : null;
        $newRow = $first !== null && $birth !== null && $birth->greaterThan($points[0]) && $birth->lessThanOrEqualTo(CarbonImmutable::parse($first->occurred_at, 'UTC'));
        foreach (['available', 'reserved', 'damaged'] as $field) {
            $events[$field] = array_map(fn ($move) => ['time' => $move->occurred_at, 'before' => (int) $move->{$field.'_before'}, 'after' => (int) $move->{$field.'_after'}, 'delta' => (int) $move->{$field.'_delta'}], $movements);
            $fields[$field] = $this->trace((int) $inventory->{$field.'_quantity'}, $events[$field], $points, false, $newRow);
        }
        if ($financial) {
            $costEvents = array_map(fn ($move) => ['time' => $move->occurred_at, 'before' => $move->average_cost_before, 'after' => $move->average_cost_after, 'delta' => null], $movements);
            $fields['cost'] = $this->trace($inventory->average_cost, $costEvents, $points, true, $newRow, null);
        }
        foreach (['qc_pending' => 'qc_value', 'marketplace_non_sellable' => 'non_sellable_value'] as $bucket => $value) {
            $quantityEvents = [];
            $valueEvents = [];
            foreach ($movements as $move) {
                foreach ($buckets[$move->id] ?? [] as $change) {
                    if ($change->bucket !== $bucket) {
                        continue;
                    }
                    $quantityEvents[] = ['time' => $move->occurred_at, 'before' => (int) $change->quantity_before, 'after' => (int) $change->quantity_after, 'delta' => (int) $change->quantity_delta];
                    if ($financial) {
                        $valueEvents[] = ['time' => $move->occurred_at, 'before' => $change->value_before, 'after' => $change->value_after, 'delta' => $change->value_delta];
                    }
                }
            }
            // Zero defaults may be replayed only inside the known bucket ledger
            // baseline (or this physical row's proven lifetime), never arbitrarily backwards.
            $baseline = $baselines[$bucket] ?? $first?->occurred_at;
            $zeroOrigin = $newRow || ($baseline !== null && CarbonImmutable::parse($baseline, 'UTC')->lessThanOrEqualTo($points[0]));
            $fields[$bucket] = $this->trace((int) $inventory->{$bucket.'_quantity'}, $quantityEvents, $points, false, $zeroOrigin);
            if ($financial) {
                $current = $bucket === 'qc_pending' ? $inventory->qc_pending_value : $inventory->marketplace_non_sellable_value;
                $fields[$value] = $this->trace($current, $valueEvents, $points, true, $zeroOrigin, '0.0000');
            }
        }

        return $fields;
    }

    /** Validate the complete tail from today's projection through a recorded opening.
     * Older breaks before that opening cannot contaminate this verified interval.
     */
    private function trace(int|string|null $current, array $events, array $points, bool $money, bool $allowOrigin = false, int|string|null $origin = 0): ?array
    {
        $state = $current;
        $values = [];
        $index = count($points) - 1;
        foreach (array_reverse($events) as $event) {
            $equal = $money ? $this->sameCost($state, $event['after']) : $state === $event['after'];
            $validDelta = $event['delta'] === null || ($money
                ? $this->sameCost(bcadd($event['before'], $event['delta'], 4), $event['after'])
                : $event['after'] === $event['before'] + $event['delta']);
            if (! $equal || ! $validDelta) {
                return null;
            }
            $time = CarbonImmutable::parse($event['time'], 'UTC');
            while ($index >= 0 && $points[$index]->greaterThanOrEqualTo($time)) {
                $values[$index--] = $state;
            }
            if ($index < 0) {
                ksort($values);

                return array_values($values);
            }
            $state = $event['before'];
        }
        if (! $allowOrigin || ! ($money ? $this->sameCost($state, $origin) : $state === $origin)) {
            return null;
        }
        while ($index >= 0) {
            $values[$index--] = $origin;
        }
        ksort($values);

        return array_values($values);
    }

    /** Compatibility contract for complete row consumers; Dashboard uses fields independently. */
    public function statesAt(object $inventory, array $movements, array $buckets, array $points, bool $financial): ?array
    {
        $fields = $this->fieldsAt($inventory, $movements, $buckets, $points, $financial);
        if (in_array(null, $fields, true)) {
            return null;
        }
        $states = [];
        foreach ($points as $index => $point) {
            $states[] = array_map(fn ($series) => $series[$index], $fields);
        }

        return $states;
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
            'basis' => 'verified_ledger', 'summaryLabel' => 'Ledger period-end balance', 'label' => 'Verified ledger period-end balance versus opening balance', 'trend' => ['direction' => $direction, 'tone' => $tone,
                'label' => (float) $previous === 0.0 ? ((float) $last === 0.0 ? '0%' : 'No comparison') : sprintf('%+.1f%%', $difference / abs((float) $previous) * 100)]];
    }
}
