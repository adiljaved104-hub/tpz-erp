<?php

namespace App\Services\Inventory;

use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\ProductStatus;
use App\Enums\PurchasePermission;
use App\Models\InventoryAllocationBalance;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\PurchaseAuthorization;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only ownership projections. Never use these projected models to persist physical stock. */
class EmployeeOwnedInventoryReadService
{
    public function __construct(
        private readonly ResponsibilityProductScopeService $responsibilities,
        private readonly InventoryAuthorization $authorization,
    ) {}

    public function isEmployeeView(User $user): bool
    {
        return in_array($user->employee?->role, [EmployeeRole::Staff, EmployeeRole::Manager], true);
    }

    public function hasActiveWarehouseAssignment(User $user): bool
    {
        return $this->responsibilities->hasActiveWarehouseAssignment($user);
    }

    public function balances(User $user): Builder
    {
        return InventoryAllocationBalance::query()->whereHas('account', fn (Builder $account) => $account
            ->where('type', 'employee')->where('is_system', false)->where('employee_id', $user->employee?->id ?? 0));
    }

    public function inventoryIds(User $user): Builder
    {
        // A ledger balance proves custody, never current operational authority.
        return $this->balances($user)->where('allocated_quantity', '>', 0)
            ->whereIn('product_inventory_id', $this->responsibilities->inventoryIds($user))
            ->select('product_inventory_id');
    }

    public function zeroStockProducts(): Builder
    {
        return Product::query()->products()->where('status', ProductStatus::Active)
            ->whereNotExists(fn (QueryBuilder $stock) => $stock->selectRaw('1')->from('product_inventories as company_stock')
                ->whereColumn('company_stock.product_id', 'products.id')
                ->whereColumn('company_stock.available_quantity', '>', 'company_stock.reserved_quantity'));
    }

    public function zeroStockInventoryIds(User $user): Builder
    {
        $query = ProductInventory::query()->select('product_inventories.id')
            ->whereIn('product_inventories.product_id', $this->zeroStockProducts()->select('products.id'));
        $this->responsibilities->applyInventories($query->getQuery(), 'product_inventories', $user);

        return $query;
    }

    public function noLocationProducts(User $user): Builder
    {
        $query = $this->zeroStockProducts()->whereDoesntHave('inventories');
        $this->responsibilities->applyNoLocationProducts($query->getQuery(), 'products.id', $user);

        return $query;
    }

    public function visibleInventoryIds(User $user): Builder
    {
        return ProductInventory::query()->select('product_inventories.id')->where(fn (Builder $query) => $query
            ->whereIn('product_inventories.id', $this->inventoryIds($user))
            ->orWhereIn('product_inventories.id', $this->zeroStockInventoryIds($user)));
    }

    /** Active, warehouse-specific employee visibility; used only by Stock by Location read paths. */
    public function warehouseAssignedInventoryIds(User $user): Builder
    {
        $query = ProductInventory::query()->select('product_inventories.id');

        if (! $this->isEmployeeView($user)
            || ! $this->authorization->allows($user, InventoryPermission::View)
            || ! $this->authorization->allows($user, InventoryPermission::ViewLocationBalances)) {
            return $query->whereRaw('1 = 0');
        }

        $this->responsibilities->applyWarehouseAssignedInventories($query->getQuery(), 'product_inventories', $user);

        return $query;
    }

    /** Own allocations plus active operational and warehouse-scoped rows for My Inventory. */
    public function locationVisibleInventoryIds(User $user): Builder
    {
        $query = ProductInventory::query()->select('product_inventories.id');
        if ($this->isEmployeeView($user)
            && (! $this->authorization->allows($user, InventoryPermission::View)
                || ! $this->authorization->allows($user, InventoryPermission::ViewLocationBalances))) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $visible) use ($user): void {
            $visible->whereIn('product_inventories.id', $this->visibleInventoryIds($user))
                ->orWhereIn('product_inventories.id', $this->warehouseAssignedInventoryIds($user))
                ->orWhereIn('product_inventories.id', $this->responsibilities->inventoryIds($user));
        });
    }

    public function canViewWarehouseAssignedInventory(User $user, int $inventoryId): bool
    {
        return $this->warehouseAssignedInventoryIds($user)
            ->where('product_inventories.id', $inventoryId)
            ->exists();
    }

    /** Active operational or explicitly granted holder-detail scope for a physical row. */
    public function warehouseHolderVisibleInventoryIds(User $user): Builder
    {
        $query = ProductInventory::query()->select('product_inventories.id');
        if (! $this->isEmployeeView($user)
            || ! $this->authorization->allows($user, InventoryPermission::View)
            || ! $this->authorization->allows($user, InventoryPermission::ViewLocationBalances)) {
            return $query->whereRaw('1 = 0');
        }

        $this->responsibilities->applyWarehouseAssignedInventoriesWithHolderVisibility($query->getQuery(), 'product_inventories', $user);

        return $query;
    }

    public function canViewWarehouseStockHolders(User $user, int $inventoryId): bool
    {
        return ! $this->isEmployeeView($user)
            || $this->warehouseHolderVisibleInventoryIds($user)->where('product_inventories.id', $inventoryId)->exists();
    }

    public function apply(QueryBuilder $query, string $inventoryColumn, User $user, ?string $productColumn = null): void
    {
        if ($this->isEmployeeView($user)) {
            $query->where(function (QueryBuilder $visible) use ($inventoryColumn, $productColumn, $user): void {
                $visible->whereIn($inventoryColumn, $this->visibleInventoryIds($user));
                if ($productColumn !== null) {
                    $visible->orWhere(fn (QueryBuilder $missing) => $missing->whereNull($inventoryColumn)
                        ->whereIn($productColumn, $this->noLocationProducts($user)->select('products.id')));
                }
            });
        }
    }

    public function metrics(User $user, Collection $inventoryIds): Collection
    {
        return $this->balances($user)->whereIn('product_inventory_id', $inventoryIds)
            ->whereIn('product_inventory_id', $this->responsibilities->inventoryIds($user))
            ->get()->keyBy('product_inventory_id');
    }

    public function inventories(User $user): Builder
    {
        if (! $this->isEmployeeView($user)) {
            return app(InventoryReadService::class)->inventories($user);
        }

        return $this->projectOwnBalances($user, $this->visibleInventoryIds($user));
    }

    /** Physical procurement preview only: current receiving scope AND own balances. */
    public function receivingInventories(User $user, int $warehouseId): Builder
    {
        $purchases = app(PurchaseAuthorization::class);
        if (! app(OrderResponsibilityScopeService::class)->requiresOperationalScope($user)
            || (! $purchases->allows($user, PurchasePermission::Receive)
                && ! $purchases->allows($user, PurchasePermission::QuickReceive))) {
            throw new AuthorizationException;
        }
        $products = app(OrderResponsibilityScopeService::class)
            ->applyReceivingProducts(Product::query()->select('products.id'), $user, $warehouseId);
        $visible = ProductInventory::query()->select('product_inventories.id')
            ->where('warehouse_id', $warehouseId)->whereIn('product_id', $products);

        return $this->projectOwnBalances($user, $visible);
    }

    private function projectOwnBalances(User $user, Builder $visibleInventoryIds): Builder
    {
        return ProductInventory::query()
            ->leftJoinSub($this->balances($user)->select(['product_inventory_id', 'allocated_quantity', 'reserved_quantity'])
                ->where('allocated_quantity', '>', 0), 'owned_balance', 'owned_balance.product_inventory_id', '=', 'product_inventories.id')
            ->select(['product_inventories.id', 'product_id', 'warehouse_id', 'product_inventories.created_at', 'product_inventories.updated_at'])
            ->whereIn('product_inventories.id', $visibleInventoryIds)
            ->selectRaw('COALESCE(owned_balance.allocated_quantity, 0) AS available_quantity, COALESCE(owned_balance.reserved_quantity, 0) AS reserved_quantity')
            ->selectRaw('CASE WHEN owned_balance.product_inventory_id IS NULL THEN 1 ELSE 0 END AS responsibility_zero_stock')
            ->with(['product:id,sku,name,status', 'warehouse:id,name,code,status']);
    }

    /**
     * My Inventory query. Employees see physical totals for authorized operational or
     * warehouse rows; ended out-of-scope custody is shown only in the Owner mismatch report.
     */
    public function locationInventories(User $user): Builder
    {
        if (! $this->isEmployeeView($user)) {
            return app(InventoryReadService::class)->inventories($user)
                ->withSum('allocationBalances as allocated_quantity', 'allocated_quantity')
                ->withSum('allocationBalances as allocation_reserved_quantity', 'reserved_quantity');
        }

        if (! $this->authorization->allows($user, InventoryPermission::View)
            || ! $this->authorization->allows($user, InventoryPermission::ViewLocationBalances)) {
            return ProductInventory::query()->whereRaw('1 = 0');
        }

        $visibleInventoryIds = $this->locationVisibleInventoryIds($user);

        $ownedBalances = $this->balances($user)
            ->select(['product_inventory_id', 'allocated_quantity', 'reserved_quantity'])
            ->where('allocated_quantity', '>', 0);
        $warehouseIds = $this->warehouseAssignedInventoryIds($user)
            ->reorder()
            ->selectRaw('product_inventories.id as inventory_id')
            ->getQuery();
        $physicalIds = ProductInventory::query()->select('product_inventories.id as inventory_id')
            ->where(fn (Builder $physical) => $physical
                ->whereIn('product_inventories.id', $this->warehouseAssignedInventoryIds($user))
                ->orWhereIn('product_inventories.id', $this->responsibilities->inventoryIds($user)))
            ->getQuery();
        $allocationTotals = DB::table('inventory_allocation_balances')
            ->select('product_inventory_id')
            ->selectRaw('SUM(allocated_quantity) as allocated_quantity')
            ->selectRaw('SUM(reserved_quantity) as reserved_quantity')
            ->groupBy('product_inventory_id');

        $projection = DB::table('product_inventories')
            ->leftJoinSub($ownedBalances, 'owned_balance', 'owned_balance.product_inventory_id', '=', 'product_inventories.id')
            ->leftJoinSub($warehouseIds, 'warehouse_scope_inventory', 'warehouse_scope_inventory.inventory_id', '=', 'product_inventories.id')
            ->leftJoinSub($physicalIds, 'physical_scope_inventory', 'physical_scope_inventory.inventory_id', '=', 'product_inventories.id')
            ->leftJoinSub($allocationTotals, 'allocation_totals', 'allocation_totals.product_inventory_id', '=', 'product_inventories.id')
            ->select([
                'product_inventories.id', 'product_inventories.product_id', 'product_inventories.warehouse_id',
                'product_inventories.created_at', 'product_inventories.updated_at',
            ])
            ->selectRaw('CASE WHEN physical_scope_inventory.inventory_id IS NOT NULL THEN product_inventories.available_quantity ELSE COALESCE(owned_balance.allocated_quantity, 0) END AS available_quantity')
            ->selectRaw('CASE WHEN physical_scope_inventory.inventory_id IS NOT NULL THEN product_inventories.reserved_quantity ELSE COALESCE(owned_balance.reserved_quantity, 0) END AS reserved_quantity')
            ->selectRaw('CASE WHEN physical_scope_inventory.inventory_id IS NOT NULL THEN COALESCE(allocation_totals.allocated_quantity, 0) ELSE COALESCE(owned_balance.allocated_quantity, 0) END AS allocated_quantity')
            ->selectRaw('CASE WHEN physical_scope_inventory.inventory_id IS NOT NULL THEN COALESCE(allocation_totals.reserved_quantity, 0) ELSE COALESCE(owned_balance.reserved_quantity, 0) END AS allocation_reserved_quantity')
            ->selectRaw('COALESCE(owned_balance.allocated_quantity, 0) AS my_allocated_quantity')
            ->selectRaw('COALESCE(owned_balance.reserved_quantity, 0) AS my_reserved_quantity')
            ->selectRaw('CASE WHEN warehouse_scope_inventory.inventory_id IS NOT NULL THEN 1 ELSE 0 END AS warehouse_responsibility_visible')
            ->selectRaw('CASE WHEN physical_scope_inventory.inventory_id IS NOT NULL THEN 1 ELSE 0 END AS authorized_stock_visible')
            ->selectRaw('CASE WHEN physical_scope_inventory.inventory_id IS NULL AND owned_balance.product_inventory_id IS NULL THEN 1 ELSE 0 END AS responsibility_zero_stock');

        return ProductInventory::query()
            ->fromSub($projection, 'product_inventories')
            ->select('product_inventories.*')
            ->whereIn('product_inventories.id', $visibleInventoryIds)
            ->with(['product:id,sku,name,status', 'warehouse:id,name,code,status']);
    }

    public function quantityColumn(User $user, string $column, bool $locationView = false): string
    {
        if (! $this->isEmployeeView($user)) {
            return 'product_inventories.'.$column;
        }

        if ($locationView) {
            return 'product_inventories.'.$column;
        }

        return 'owned_balance.'.($column === 'available_quantity' ? 'allocated_quantity' : $column);
    }
}
