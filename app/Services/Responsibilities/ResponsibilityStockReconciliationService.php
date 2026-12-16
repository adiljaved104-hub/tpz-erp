<?php

namespace App\Services\Responsibilities;

use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\ResponsibilityPermission;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationTransitionLine;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActivityLogger;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\ResponsibilityAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Owner-reviewed custody correction; never revives or replaces responsibility history. */
class ResponsibilityStockReconciliationService
{
    public function allows(User $actor): bool
    {
        return $actor->employee?->status === true && $actor->employee?->role === EmployeeRole::Owner
            && app(ResponsibilityAuthorization::class)->allows($actor, ResponsibilityPermission::Reassign)
            && app(InventoryAuthorization::class)->allows($actor, InventoryPermission::ManageAllocations);
    }

    public function authorize(User $actor): void
    {
        abort_unless($this->allows($actor), 403);
    }

    /** Read only. No account creation, allocation repair, or default-holder inference. */
    public function preview(int $employeeId, User $actor, bool $locked = false, ?array $balanceIds = null): array
    {
        $this->authorize($actor);
        if ($locked && DB::transactionLevel() === 0) {
            throw new \LogicException('A current locking preview requires an active transaction.');
        }
        $sourceEmployee = Employee::query()->when($locked, fn ($q) => $q->lockForUpdate())->findOrFail($employeeId);
        $rows = InventoryAllocationBalance::query()
            ->when($balanceIds !== null, fn ($q) => $q->whereKey($balanceIds))
            ->whereHas('account', fn ($q) => $q->where('employee_id', $employeeId)->where('type', 'employee'))
            ->where(fn ($q) => $q->where('allocated_quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))->when($locked, fn ($q) => $q->lockForUpdate())
            ->with($locked ? [] : ['account', 'inventory.product', 'inventory.warehouse'])
            ->orderBy('product_inventory_id')->orderBy('account_id')->get();
        if ($rows->count() > 250) {
            throw ValidationException::withMessages(['employee_id' => 'This holder has more than 250 stock rows. Use a separately reviewed bounded reconciliation plan.']);
        }
        if ($locked) {
            // Eager-load SELECTs would reuse MySQL's earlier repeatable-read snapshot.
            // Every final stock/catalog identity must instead be a current locking read.
            $inventories = ProductInventory::query()->whereKey($rows->pluck('product_inventory_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $products = Product::query()->whereKey($inventories->pluck('product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $warehouses = Warehouse::query()->whereKey($inventories->pluck('warehouse_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $sources = InventoryAllocationAccount::query()->whereKey($rows->pluck('account_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($rows as $row) {
                $inventory = $inventories->get($row->product_inventory_id);
                $inventory->setRelation('product', $products->get($inventory->product_id));
                $inventory->setRelation('warehouse', $warehouses->get($inventory->warehouse_id));
                $row->setRelation('inventory', $inventory)->setRelation('account', $sources->get($row->account_id));
            }
        }
        $accounts = InventoryAllocationAccount::query()->where('type', 'employee')->where('status', true)
            ->where('employee_id', '!=', $employeeId)
            ->whereHas('employee', fn ($q) => $q->where('status', true)->whereHas('user', fn ($q) => $q->whereHas('employee', fn ($q) => $q->where('status', true))))
            ->with($locked ? [] : ['employee'])->orderBy('employee_id')->when($locked, fn ($q) => $q->lockForUpdate())->get();
        if ($locked) {
            $employees = Employee::query()->whereKey($accounts->pluck('employee_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($accounts as $account) {
                $account->setRelation('employee', $employees->get($account->employee_id));
            }
        }
        $eligible = [];
        foreach ($accounts as $account) {
            $query = DB::table('product_inventories as reconcile_pi')->whereIn('reconcile_pi.id', $rows->pluck('product_inventory_id'));
            $eligible[$account->id] = app(ResponsibilityProductScopeService::class)
                ->applyInventoriesForEmployees($query, 'reconcile_pi', [$account->employee_id])
                ->when($locked, fn ($q) => $q->lockForUpdate())->pluck('reconcile_pi.id')->all();
        }
        $allBalances = InventoryAllocationBalance::query()->whereIn('product_inventory_id', $rows->pluck('product_inventory_id'))->orderBy('account_id')->when($locked, fn ($q) => $q->lockForUpdate())->get()->groupBy('product_inventory_id');
        $held = InventoryAllocationTransitionLine::query()->where('remaining_quantity', '>', 0)
            ->whereIn('source_product_inventory_id', $rows->pluck('product_inventory_id'))->when($locked, fn ($q) => $q->lockForUpdate())->pluck('source_product_inventory_id')->all();
        $requests = DB::table('stock_request_source_lines as sl')->join('stock_request_items as si', 'si.id', '=', 'sl.stock_request_item_id')
            ->join('stock_requests as sr', 'sr.id', '=', 'sl.stock_request_id')
            ->whereIn('sl.inventory_allocation_account_id', $rows->pluck('account_id')->unique())
            ->whereIn('sr.status', ['pending', 'partially_approved', 'approved'])->where('sl.status', '!=', 'rejected')
            ->whereColumn('sl.proposed_quantity', '>', 'sl.transferred_quantity')->orderBy('sr.id')->when($locked, fn ($q) => $q->lockForUpdate())
            ->get(['sr.reference', 'si.product_inventory_id', 'sl.inventory_allocation_account_id']);
        $orders = DB::table('order_items as oi')->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->whereIn('oi.product_id', $rows->pluck('inventory.product_id')->unique())
            ->whereNotIn('o.status', ['fulfilled', 'cancelled'])->whereNotNull('oi.stock_source_snapshot')->orderBy('o.id')->when($locked, fn ($q) => $q->lockForUpdate())
            ->get(['o.reference', 'o.warehouse_id', 'oi.product_id', 'oi.stock_source_snapshot']);

        return $rows->map(function (InventoryAllocationBalance $row) use ($accounts, $eligible, $allBalances, $held, $requests, $orders, $sourceEmployee): array {
            $inventory = $row->inventory;
            $balances = $allBalances->get($inventory->id);
            $blocked = [];
            if (! $row->account->status) {
                $blocked[] = 'Inactive source account';
            }
            if ($inventory->warehouse->location_type->value !== 'company_warehouse') {
                $blocked[] = 'Marketplace or external custody: use its existing controlled workflow';
            }
            if (! $inventory->warehouse->status || $inventory->product->status->value !== 'active') {
                $blocked[] = 'Inactive warehouse or product';
            }
            if ($row->reserved_quantity > 0 || $inventory->reserved_quantity > 0) {
                $blocked[] = 'Reserved inventory';
            }
            if ($inventory->damaged_quantity > 0 || $inventory->qc_pending_quantity > 0 || $inventory->marketplace_non_sellable_quantity > 0 || in_array($inventory->id, $held, true)) {
                $blocked[] = 'Damaged, QC, non-sellable or transfer-held inventory';
            }
            if ((int) $balances->sum('allocated_quantity') !== $inventory->available_quantity || (int) $balances->sum('reserved_quantity') !== $inventory->reserved_quantity) {
                $blocked[] = 'Allocation ledger does not match physical inventory';
            }
            foreach ($requests as $request) {
                if ((int) $request->product_inventory_id === $inventory->id && (int) $request->inventory_allocation_account_id === $row->account_id) {
                    $blocked[] = 'Outstanding Stock Request '.$request->reference;
                }
            }
            foreach ($orders as $order) {
                $sources = json_decode($order->stock_source_snapshot, true)['accounts'] ?? [];
                if ((int) $order->product_id === $inventory->product_id && (int) $order->warehouse_id === $inventory->warehouse_id && (int) ($sources[$row->account_id] ?? 0) > 0) {
                    $blocked[] = 'Pending recorded Order source '.$order->reference;
                }
            }
            $destinations = $accounts->filter(fn ($a) => in_array($inventory->id, $eligible[$a->id], true))
                ->map(fn ($a) => ['employee_id' => $a->employee_id, 'account_id' => $a->id, 'name' => $a->employee->name,
                    'allocated_before' => (int) ($balances->firstWhere('account_id', $a->id)?->allocated_quantity ?? 0),
                    'reserved_before' => (int) ($balances->firstWhere('account_id', $a->id)?->reserved_quantity ?? 0)])->values()->all();
            if ($destinations === []) {
                $blocked[] = 'No active account with current operational responsibility';
            }

            return ['balance_id' => $row->id, 'inventory_id' => $inventory->id, 'source_account_id' => $row->account_id,
                'sku' => $inventory->product->sku, 'warehouse' => $inventory->warehouse->name,
                'source_employee_active' => $sourceEmployee->status, 'source_account_active' => $row->account->status,
                'quantity' => $row->allocated_quantity, 'reserved' => $row->reserved_quantity,
                'physical_available' => $inventory->available_quantity, 'physical_reserved' => $inventory->reserved_quantity,
                'destinations' => $destinations, 'blocked' => $blocked];
        })->all();
    }

    /** @param array<int, int> $targets balance ID => explicitly selected employee ID */
    public function reconcile(int $employeeId, array $targets, array $expectedPlan, string $reason, string $operationKey, User $actor): ActivityLog
    {
        $this->authorize($actor);
        Validator::make(compact('targets', 'reason', 'operationKey'), [
            'targets' => ['required', 'array', 'min:1', 'max:250'], 'targets.*' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000', 'regex:/\S/u'], 'operationKey' => ['required', 'uuid'],
        ])->validate();
        $targets = array_map('intval', $targets);
        ksort($targets);
        $signature = hash('sha256', json_encode([$employeeId, $targets, $expectedPlan, trim($reason)], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($employeeId, $targets, $expectedPlan, $reason, $operationKey, $actor, $signature): ActivityLog {
            // Same serialization point as scope/default changes. No new schema or parallel lock protocol.
            DB::table('reference_sequences')->where('key', 'responsibility_assignment')->lockForUpdate()->firstOrFail();
            $actor->setRelation('employee', Employee::query()->where('user_id', $actor->id)->lockForUpdate()->first());
            $this->authorize($actor);
            $existing = ActivityLog::query()->where('event', 'responsibility.stock_reconciled')->where('properties->operation_key', $operationKey)->lockForUpdate()->first();
            if ($existing) {
                abort_unless($existing->actor_user_id === $actor->id && ($existing->properties['plan_signature'] ?? null) === $signature, 403);

                return $existing;
            }
            $employee = Employee::query()->findOrFail($employeeId);
            Employee::query()->whereKey(array_unique([$employeeId, $actor->employee->id, ...array_values($targets)]))->orderBy('id')->lockForUpdate()->get();
            $reviewed = collect($expectedPlan)->keyBy('balance_id');
            if (array_diff(array_keys($targets), $reviewed->keys()->all()) !== []) {
                throw ValidationException::withMessages(['reconciliation' => 'A selected stock row was not in the reviewed plan.']);
            }
            $inventoryIds = $reviewed->only(array_keys($targets))->pluck('inventory_id')->unique()->sort()->values();
            ProductInventory::query()->whereKey($inventoryIds)->orderBy('id')->lockForUpdate()->get();
            InventoryAllocationAccount::query()->whereIn('employee_id', [$employeeId, ...array_values($targets)])->orderBy('id')->lockForUpdate()->get();
            InventoryAllocationBalance::query()->whereIn('product_inventory_id', $inventoryIds)->orderBy('product_inventory_id')->orderBy('account_id')->lockForUpdate()->get();
            $current = collect($this->preview($employeeId, $actor, locked: true, balanceIds: array_keys($targets)))->keyBy('balance_id');
            $prepared = [];
            foreach ($targets as $balanceId => $targetEmployeeId) {
                $row = $current->get($balanceId);
                $destination = collect($row['destinations'] ?? [])->firstWhere('employee_id', $targetEmployeeId);
                if ($row === null || $row !== $reviewed->get($balanceId) || $row['blocked'] !== [] || $destination === null) {
                    throw ValidationException::withMessages(['reconciliation' => 'Stock or successor authority changed, or a selected row is restricted. Nothing was transferred. Review a fresh plan.']);
                }
                $prepared[] = [$row, $destination];
            }
            $auditRows = [];
            foreach ($prepared as [$row, $destination]) {
                $event = app(InventoryAllocationService::class)->transferExact(
                    ProductInventory::findOrFail($row['inventory_id']), InventoryAllocationAccount::findOrFail($row['source_account_id']),
                    InventoryAllocationAccount::findOrFail($destination['account_id']), $row['quantity'], $actor, $employee,
                    'responsibility_stock_reconciliation', trim($reason),
                );
                $auditRows[] = ['inventory_id' => $row['inventory_id'], 'source_account_id' => $row['source_account_id'],
                    'destination_account_id' => $destination['account_id'], 'quantity' => $row['quantity'],
                    'source_before' => $row['quantity'], 'source_after' => 0,
                    'destination_before' => $destination['allocated_before'], 'destination_after' => $destination['allocated_before'] + $row['quantity'],
                    'physical_available' => $row['physical_available'], 'physical_reserved' => $row['physical_reserved'], 'ledger_event_id' => $event->id];
            }

            return app(ActivityLogger::class)->log('responsibility.stock_reconciled', $actor, $employee, [
                'operation_key' => $operationKey, 'plan_signature' => $signature, 'reason' => trim($reason), 'rows' => $auditRows,
            ]);
        }, 5);
    }
}
