<?php

namespace App\Services\Inventory;

use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Models\InventoryAdjustment;
use App\Models\InventoryAllocationAccount;
use App\Models\ProductInventory;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Responsibilities\WarehouseStockActionScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Adjustment-specific custody boundary; projections must never be used for stock posting. */
class InventoryAdjustmentScopeService
{
    public function history(User $actor): Builder
    {
        $query = InventoryAdjustment::query();
        if (in_array($actor->employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin], true)) {
            return $query;
        }

        return $query->where(function (Builder $visible) use ($actor): void {
            $visible->whereIn('product_inventory_id', app(InventoryReadService::class)->inventories($actor)->select('product_inventories.id'))
                ->orWhereIn('product_inventory_id', app(WarehouseStockActionScopeService::class)->adjustmentInventoryIds($actor));
        })->where(function (Builder $scope) use ($actor): void {
            $scope->where('allocation_account_id', $this->ownAccountId($actor) ?? 0)
                ->orWhereHas('inventory', function (Builder $inventory) use ($actor): void {
                    if (! app(InventoryAuthorization::class)->allows($actor, InventoryPermission::AdjustStock)) {
                        $inventory->whereRaw('1 = 0');

                        return;
                    }
                    $inventory->whereIn('product_inventories.id', app(WarehouseStockActionScopeService::class)->adjustmentInventoryIds($actor))
                        ->whereExists(function ($grant) use ($actor): void {
                            $grant->selectRaw('1')->from('warehouse_stock_visibility_grants as history_grant')
                                ->join('products as history_product', 'history_product.id', '=', 'product_inventories.product_id')
                                ->where('history_grant.employee_id', $actor->employee?->id ?? 0)
                                ->whereColumn('history_grant.warehouse_id', 'product_inventories.warehouse_id')
                                ->whereColumn('history_grant.product_condition', 'history_product.condition')
                                ->where('history_grant.status', 'active')->whereNull('history_grant.ended_at')
                                ->where('history_grant.effective_at', '<=', now())
                                ->where('history_grant.view_stock', true)->where('history_grant.view_employee_stock_holders', true)
                                ->where('history_grant.adjust_warehouse_stock', true);
                        });
                });
        });
    }

    public function restricted(User $actor, ProductInventory $inventory): bool
    {
        if (in_array($actor->employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin], true)) {
            return false;
        }
        $scope = app(WarehouseStockActionScopeService::class);

        return ! (app(InventoryAuthorization::class)->allows($actor, InventoryPermission::AdjustStock)
            && $scope->allows($actor, $inventory, WarehouseStockActionScopeService::ADJUST_STOCK)
            && $scope->allowsHolderSelection($actor, $inventory));
    }

    public function ownAccountId(User $actor): ?int
    {
        return InventoryAllocationAccount::query()->where('employee_id', $actor->employee?->id ?? 0)
            ->where('type', 'employee')->where('is_system', false)->where('status', true)->value('id');
    }

    public function project(User $actor, Builder $query): Builder
    {
        if (in_array($actor->employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin], true)) {
            return $query->select('product_inventories.*')->selectRaw('0 AS adjustment_scope_restricted');
        }
        $employeeId = (int) ($actor->employee?->id ?? 0);
        $broad = "EXISTS (SELECT 1 FROM warehouse_stock_visibility_grants ag JOIN products ap ON ap.id = product_inventories.product_id WHERE ag.employee_id = {$employeeId} AND ag.warehouse_id = product_inventories.warehouse_id AND ag.product_condition = ap.condition AND ag.status = 'active' AND ag.ended_at IS NULL AND ag.effective_at <= CURRENT_TIMESTAMP AND ag.view_stock = 1 AND ag.view_employee_stock_holders = 1 AND ag.adjust_warehouse_stock = 1)";
        if ($actor->employee?->status !== true || $actor->employee->user_id !== $actor->id
            || ! app(InventoryAuthorization::class)->allows($actor, InventoryPermission::AdjustStock)) {
            $broad = '1 = 0';
        }
        $balances = DB::table('inventory_allocation_balances as ab')->join('inventory_allocation_accounts as aa', 'aa.id', '=', 'ab.account_id')
            ->where('aa.employee_id', $employeeId)->where('aa.type', 'employee')->where('aa.status', true)->where('aa.is_system', false)
            ->select('ab.product_inventory_id')->selectRaw('SUM(ab.allocated_quantity) allocated, SUM(ab.reserved_quantity) reserved')->groupBy('ab.product_inventory_id');
        $damaged = DB::table('inventory_allocation_transition_lines as at')->join('inventory_allocation_accounts as aa', 'aa.id', '=', 'at.account_id')
            ->where('aa.employee_id', $employeeId)->where('aa.type', 'employee')->where('aa.status', true)->where('aa.is_system', false)
            ->where('at.context_type', 'damaged')->where('at.remaining_quantity', '>', 0)
            ->select('at.source_product_inventory_id')->selectRaw('SUM(at.remaining_quantity) damaged')->groupBy('at.source_product_inventory_id');
        $projection = $query->leftJoinSub($balances, 'adjustment_own', 'adjustment_own.product_inventory_id', '=', 'product_inventories.id')
            ->leftJoinSub($damaged, 'adjustment_damage', 'adjustment_damage.source_product_inventory_id', '=', 'product_inventories.id')
            ->select(['product_inventories.id', 'product_inventories.product_id', 'product_inventories.warehouse_id', 'product_inventories.created_at', 'product_inventories.updated_at'])
            ->selectRaw("CASE WHEN {$broad} THEN 0 ELSE 1 END AS adjustment_scope_restricted")
            ->selectRaw("CASE WHEN {$broad} THEN product_inventories.available_quantity ELSE COALESCE(adjustment_own.allocated, 0) END AS available_quantity")
            ->selectRaw("CASE WHEN {$broad} THEN product_inventories.reserved_quantity ELSE COALESCE(adjustment_own.reserved, 0) END AS reserved_quantity")
            ->selectRaw("CASE WHEN {$broad} THEN product_inventories.damaged_quantity ELSE COALESCE(adjustment_damage.damaged, 0) END AS damaged_quantity")
            ->whereRaw("({$broad} OR COALESCE(adjustment_own.allocated, 0) > 0 OR COALESCE(adjustment_damage.damaged, 0) > 0)");

        return ProductInventory::query()->fromSub($projection->toBase(), 'product_inventories')->select('product_inventories.*')
            ->with(['product:id,sku,name,status', 'warehouse:id,name,code,status']);
    }
}
