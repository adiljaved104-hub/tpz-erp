<?php

namespace App\Services\InventoryAnalytics;

use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Mobile\StockStatus;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Source SELECTs and analytics INSERTs only. Never invokes operational mutation services. */
final class InventorySnapshotCapture
{
    public function capture(User $actor, ?CarbonImmutable $scheduledFor = null): int
    {
        $auth = app(InventoryAuthorization::class);
        if ($actor->employee?->role !== EmployeeRole::Owner || ! $auth->allows($actor, InventoryPermission::View) || ! $auth->allows($actor, InventoryPermission::ViewFinancials)) {
            throw new AuthorizationException('Only an existing authorized Owner may capture inventory observations.');
        }

        return $this->observe($scheduledFor);
    }

    public function scheduled(): int
    {
        if (! config('inventory_analytics.scheduled_enabled')) {
            throw new RuntimeException('Scheduled inventory captures are disabled.');
        }

        return $this->observe(null);
    }

    private function observe(?CarbonImmutable $scheduledFor): int
    {
        app(CaptureGuard::class)->assertAllowed();
        $now = CarbonImmutable::now('UTC');
        $slot = ($scheduledFor ?? $now)->utc()->startOfHour();
        if ($slot->greaterThan($now)) {
            throw new RuntimeException('A future capture slot is invalid.');
        }
        $schema = (int) config('inventory_analytics.schema_version', 1);
        $calculation = (int) config('inventory_analytics.calculation_version', 1);
        $key = app()->environment().':'.$slot->format('YmdH').':'.$schema.':'.$calculation.':observed';
        if (DB::getDriverName() === 'mysql' && DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        try {
            return DB::transaction(function () use ($slot, $key, $schema, $calculation): int {
                $started = CarbonImmutable::now('UTC');
                $existing = DB::table('inventory_analytics_captures')->where('capture_key', $key)->first();
                if ($existing) {
                    if ($existing->published_at === null) {
                        throw new RuntimeException('An unpublished capture key exists; investigate without overwriting it.');
                    }

                    return (int) $existing->id;
                }
                // The first consistent read above pins the MySQL source view. A late capture
                // retains the actual observation time, never the requested earlier slot.
                $observed = CarbonImmutable::now('UTC');
                $id = DB::table('inventory_analytics_captures')->insertGetId([
                    'capture_key' => $key, 'scheduled_for' => $this->time($slot), 'observed_at' => $this->time($observed),
                    'read_started_at' => $this->time($started), 'read_completed_at' => $this->time($observed), 'published_at' => null,
                    'schema_version' => $schema, 'calculation_version' => $calculation, 'basis' => 'observed',
                    'environment_tag' => app()->environment(), 'low_stock_threshold' => app(StockStatus::class)->low(), 'valuation_currency' => 'AED',
                ]);
                $this->dimensions($id);
                $this->positions($id);
                $this->transit($id);
                $this->allocations($id);
                $this->watermarks($id);
                foreach (['products' => 'products', 'warehouses' => 'warehouses', 'product_inventories' => 'positions', 'inventory_allocation_accounts' => 'accounts', 'inventory_allocation_balances' => 'allocations'] as $source => $target) {
                    $expected = DB::table('inventory_analytics_source_watermarks')->where('capture_id', $id)->where('source_code', $source)->value('source_row_count');
                    if ((int) $expected !== DB::table('inventory_analytics_'.$target)->where('capture_id', $id)->count()) {
                        throw new RuntimeException('Incomplete captured source domain: '.$source);
                    }
                }
                $completed = $this->time(CarbonImmutable::now('UTC'));
                if (DB::table('inventory_analytics_captures')->where('id', $id)->whereNull('published_at')->update(['read_completed_at' => $completed, 'published_at' => $completed]) !== 1) {
                    throw new RuntimeException('Atomic capture publication failed.');
                }

                return $id;
            });
        } catch (QueryException $exception) {
            // A concurrent winner may have published the same unique hourly key.
            // Only a duplicate-key error may return it; genuine source/insert failures propagate.
            if (in_array((string) ($exception->errorInfo[1] ?? ''), ['1062', '19'], true)) {
                $winner = DB::table('inventory_analytics_captures')->where('capture_key', $key)->whereNotNull('published_at')->value('id');
                if ($winner !== null) {
                    return (int) $winner;
                }
            }
            throw $exception;
        }
    }

    private function dimensions(int $capture): void
    {
        $this->copy('products', DB::table('products')->select(['id', 'status', 'inventory_item_type', 'created_at']), fn ($r) => [
            'product_id' => $r->id, 'status_code' => $r->status, 'inventory_item_type' => $r->inventory_item_type,
            'source_created_at' => $r->created_at, 'facts_coverage' => 1,
        ], $capture);
        $this->copy('warehouses', DB::table('warehouses')->select(['id', 'code', 'location_type', 'marketplace_platform_id', 'status']), fn ($r) => [
            'warehouse_id' => $r->id, 'code' => $r->code, 'location_type' => $r->location_type, 'marketplace_platform_id' => $r->marketplace_platform_id,
            'is_active' => $r->status, 'facts_coverage' => 1,
        ], $capture);
        $this->copy('accounts', DB::table('inventory_allocation_accounts')->select(['id', 'type', 'employee_id', 'team_id', 'is_system', 'status']), fn ($r) => [
            'account_id' => $r->id, 'account_type' => $r->type, 'employee_id' => $r->employee_id, 'team_id' => $r->team_id,
            'is_system' => $r->is_system, 'is_active' => $r->status, 'facts_coverage' => 1,
        ], $capture);
    }

    private function positions(int $capture): void
    {
        $reservations = DB::table('inventory_reservations')->where('status', 'active')->select('product_inventory_id')->selectRaw('SUM(quantity) AS active_reserved')->groupBy('product_inventory_id');
        DB::table('product_inventories as pi')->leftJoinSub($reservations, 'r', 'r.product_inventory_id', '=', 'pi.id')
            ->select('pi.*')->selectRaw('COALESCE(r.active_reserved,0) AS active_reserved')->orderBy('pi.id')
            ->chunkById(500, function ($rows) use ($capture): void {
                $positions = [];
                $values = [];
                foreach ($rows as $row) {
                    $position = ['capture_id' => $capture, 'inventory_id' => $row->id, 'product_id' => $row->product_id, 'warehouse_id' => $row->warehouse_id];
                    foreach (['available' => 'available', 'reserved' => 'reserved', 'damaged' => 'damaged', 'qc' => 'qc_pending', 'non_sellable' => 'marketplace_non_sellable'] as $to => $from) {
                        $number = $row->{$from.'_quantity'};
                        $known = $number !== null && $number >= 0;
                        if ($to === 'reserved') {
                            $known = $known && $number <= $row->available_quantity && (int) $number === (int) $row->active_reserved;
                        }
                        $position[$to.'_qty'] = $known ? $number : null;
                        $position[$to.'_coverage'] = $known ? 1 : 0;
                    }
                    $positions[] = $position;
                    $value = ['capture_id' => $capture, 'inventory_id' => $row->id];
                    foreach (['average_cost' => ['average_cost', 'cost_coverage'], 'qc_value' => ['qc_pending_value', 'qc_value_coverage'], 'non_sellable_value' => ['marketplace_non_sellable_value', 'non_sellable_value_coverage']] as $to => [$from, $coverage]) {
                        $number = $row->{$from};
                        $known = $number !== null && bccomp((string) $number, '0', 4) >= 0;
                        $value[$to] = $known ? $number : null;
                        $value[$coverage] = $known ? 1 : 0;
                    }
                    $values[] = $value;
                }
                $this->insert('positions', $positions);
                $this->insert('position_values', $values);
            }, 'pi.id', 'id');
    }

    private function transit(int $capture): void
    {
        foreach (['transfer', 'removal'] as $kind) {
            $transfer = $kind === 'transfer';
            $items = $transfer ? 'stock_transfer_items' : 'marketplace_return_removal_items';
            $parents = $transfer ? 'stock_transfers' : 'marketplace_return_removals';
            $parentId = $transfer ? 'stock_transfer_id' : 'marketplace_return_removal_id';
            $outstanding = 'i.dispatched_quantity-i.received_quantity'.($transfer ? '-i.returned_quantity-i.lost_quantity' : '');
            $query = DB::table($items.' as i')->join($parents.' as parent', 'parent.id', '=', 'i.'.$parentId)
                ->leftJoin('product_inventories as source', 'source.id', '=', 'i.source_product_inventory_id')
                ->select(['i.id', 'i.source_product_inventory_id', 'i.product_id', 'source.product_id as source_product', 'source.warehouse_id as source_warehouse', 'parent.source_warehouse_id', 'parent.destination_warehouse_id'])
                ->selectRaw($outstanding.' AS outstanding')->selectRaw('i.'.($transfer ? 'dispatch_unit_cost' : 'unit_cost').' AS recorded_cost')
                ->whereRaw($outstanding.' <> 0');
            if ($transfer) {
                $query->where('parent.status', 'dispatched');
            }
            $query->orderBy('i.id')->chunkById(500, function ($rows) use ($capture, $kind): void {
                $positions = [];
                $values = [];
                foreach ($rows as $row) {
                    $lineage = $row->source_product !== null && (int) $row->source_product === (int) $row->product_id && (int) $row->source_warehouse === (int) $row->source_warehouse_id;
                    $positions[] = ['capture_id' => $capture, 'source_kind' => $kind, 'source_item_id' => $row->id,
                        'source_inventory_id' => $lineage ? $row->source_product_inventory_id : null, 'destination_warehouse_id' => $row->destination_warehouse_id,
                        'outstanding_qty' => $row->outstanding >= 0 ? $row->outstanding : null, 'quantity_coverage' => $row->outstanding >= 0 ? 1 : 0, 'lineage_coverage' => $lineage ? 1 : 0];
                    $known = $row->recorded_cost !== null && bccomp((string) $row->recorded_cost, '0', 4) >= 0;
                    $values[] = ['capture_id' => $capture, 'source_kind' => $kind, 'source_item_id' => $row->id, 'dispatch_unit_cost' => $known ? $row->recorded_cost : null, 'cost_coverage' => $known ? 1 : 0];
                }
                $this->insert('transit_positions', $positions);
                $this->insert('transit_values', $values);
            }, 'i.id', 'id');
        }
    }

    private function allocations(int $capture): void
    {
        $totals = DB::table('inventory_allocation_balances')->select('product_inventory_id')->selectRaw('SUM(allocated_quantity) AS allocated, SUM(reserved_quantity) AS reserved')->groupBy('product_inventory_id');
        $this->copy('allocations', DB::table('inventory_allocation_balances as b')->join('product_inventories as pi', 'pi.id', '=', 'b.product_inventory_id')
            ->joinSub($totals, 'totals', 'totals.product_inventory_id', '=', 'b.product_inventory_id')
            ->select(['b.*', 'pi.available_quantity as physical', 'pi.reserved_quantity as physical_reserved', 'totals.allocated', 'totals.reserved']), function ($r): array {
                $allocated = $r->allocated_quantity >= 0 ? $r->allocated_quantity : null;
                $reserved = $allocated !== null && $r->reserved_quantity >= 0 && $r->reserved_quantity <= $allocated ? $r->reserved_quantity : null;

                return ['inventory_id' => $r->product_inventory_id, 'account_id' => $r->account_id,
                    'allocated_qty' => $allocated, 'allocated_coverage' => $allocated !== null ? 1 : 0,
                    'reserved_qty' => $reserved, 'reserved_coverage' => $reserved !== null ? 1 : 0,
                    'physical_reconciliation_code' => (int) $r->allocated === (int) $r->physical && (int) $r->reserved === (int) $r->physical_reserved ? 1 : 0];
            }, $capture, 'b.id');
    }

    private function watermarks(int $capture): void
    {
        foreach (['products' => 'created_at', 'warehouses' => 'created_at', 'product_inventories' => 'updated_at', 'stock_movements' => 'occurred_at',
            'stock_movement_bucket_changes' => null, 'inventory_reservations' => 'reserved_at', 'stock_transfer_items' => 'updated_at',
            'marketplace_return_removal_items' => 'updated_at', 'inventory_allocation_accounts' => 'updated_at',
            'inventory_allocation_balances' => 'updated_at', 'inventory_allocation_events' => 'created_at', 'responsibility_assignments' => 'effective_at'] as $table => $effective) {
            $recorded = in_array($table, ['stock_movements', 'stock_movement_bucket_changes', 'inventory_allocation_events'], true) ? 'created_at' : 'updated_at';
            $stats = DB::table($table)->selectRaw('COUNT(*) AS rows_count, MAX(id) AS max_id, MAX('.$recorded.') AS recorded'.($effective ? ', MAX('.$effective.') AS effective' : ''))->first();
            DB::table('inventory_analytics_source_watermarks')->insert(['capture_id' => $capture, 'source_code' => $table,
                'source_row_count' => $stats->rows_count, 'max_id' => $stats->max_id, 'max_effective_at' => $effective ? $stats->effective : null,
                'max_recorded_at' => $stats->recorded, 'validation_code' => 1, 'reason_code' => 'complete_observed_domain']);
        }
    }

    private function copy(string $target, $query, callable $map, int $capture, string $id = 'id'): void
    {
        $query->orderBy($id)->chunkById(500, function ($rows) use ($target, $map, $capture): void {
            $this->insert($target, $rows->map(fn ($row) => ['capture_id' => $capture] + $map($row))->all());
        }, $id, 'id');
    }

    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 40) as $chunk) {
            DB::table('inventory_analytics_'.$table)->insert($chunk);
        }
    }

    private function time(CarbonImmutable $time): string
    {
        return $time->format('Y-m-d H:i:s.u');
    }
}
