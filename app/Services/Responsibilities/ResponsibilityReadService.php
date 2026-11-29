<?php

namespace App\Services\Responsibilities;

use App\Enums\ProductCondition;
use App\Enums\PurchasePermission;
use App\Enums\ResponsibilityAssignmentMode;
use App\Enums\ResponsibilityAssignmentStatus;
use App\Enums\ResponsibilityPermission;
use App\Models\Product;
use App\Models\ResponsibilityAssignment;
use App\Models\User;
use App\Services\Authorization\PurchaseAuthorization;
use App\Services\Authorization\ResponsibilityAuthorization;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use App\Services\Inventory\InventoryAllocationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ResponsibilityReadService
{
    public function __construct(
        private readonly ResponsibilityAuthorization $authorization,
        private readonly PurchaseAuthorization $purchaseAuthorization,
        private readonly ResponsibilityAllocationService $allocations,
        private readonly ResponsibilityCapacityService $capacity,
        private readonly InventoryAllocationService $inventoryAllocations,
        private readonly EmployeeOwnedInventoryReadService $ownership,
    ) {}

    public function assignmentsFor(User $user): Builder
    {
        $query = ResponsibilityAssignment::query()->with([
            'employee.team', 'assignedBy', 'endedBy', 'brandScope.brand', 'platformScope.platform',
            'categoryScope.category', 'productScope.product.brandRelation', 'quantityScope.inventory.product.brandRelation', 'quantityScope.inventory.warehouse',
            'warehouseScope.warehouse',
            'conditionScope',
        ]);

        $query->addSelect([
            'physical_sellable' => DB::table('product_inventories as pi')
                ->join('inventory_responsibility_quantities as current_irq', 'current_irq.product_inventory_id', '=', 'pi.id')
                ->whereColumn('current_irq.assignment_id', 'responsibility_assignments.id')
                ->selectRaw('(pi.available_quantity - pi.reserved_quantity)')
                ->limit(1),
            'aggregate_assigned' => DB::table('inventory_responsibility_quantities as irq')
                ->join('inventory_responsibility_quantities as current_irq', 'current_irq.product_inventory_id', '=', 'irq.product_inventory_id')
                ->join('responsibility_assignments as active_ra', 'active_ra.id', '=', 'irq.assignment_id')
                ->whereColumn('current_irq.assignment_id', 'responsibility_assignments.id')
                ->where('active_ra.status', ResponsibilityAssignmentStatus::Active->value)
                ->selectRaw('COALESCE(SUM(irq.assigned_quantity), 0)'),
        ]);

        if ($this->authorization->allows($user, ResponsibilityPermission::ViewAll)) {
            return $query;
        }

        $employee = $user->employee;

        return $query->where(function (Builder $scope) use ($employee, $user): void {
            if ($this->authorization->allows($user, ResponsibilityPermission::ViewOwn)) {
                $scope->orWhere('employee_id', $employee->id);
            }

            if ($employee->team_id !== null && $this->authorization->allows($user, ResponsibilityPermission::ViewTeam)) {
                $scope->orWhereHas('employee', fn (Builder $employees) => $employees->where('team_id', $employee->team_id));
            }
        });
    }

    /**
     * Product accountability for display only, not stock ownership or authorization.
     * All populated product dimensions are conjunctive. Marketplace restrictions
     * remain explicit context, not an inferred company-wide assignment.
     *
     * @param  array<int, int>  $warehouseIds
     * @return Collection<int, ResponsibilityAssignment>
     */
    public function currentProductAssignments(User $user, Product $product, array $warehouseIds): Collection
    {
        if (! $this->authorization->allows($user, ResponsibilityPermission::ViewAll)) {
            return collect();
        }

        return $this->assignmentsFor($user)->active()
            ->where('assignment_mode', ResponsibilityAssignmentMode::Scope->value)
            ->where('effective_at', '<=', now())
            ->whereHas('employee', fn (Builder $q) => $q->where('status', true))
            ->whereDoesntHave('quantityScope')
            ->where(fn (Builder $q) => $q->whereHas('productScope')
                ->orWhereHas('brandScope')->orWhereHas('categoryScope')->orWhereHas('conditionScope'))
            ->where(fn (Builder $q) => $q->whereDoesntHave('productScope')
                ->orWhereHas('productScope', fn (Builder $scope) => $scope->where('product_id', $product->id)))
            ->where(fn (Builder $q) => $q->whereDoesntHave('brandScope')
                ->orWhereHas('brandScope', fn (Builder $scope) => $scope->where('product_brand_id', $product->brand_id)))
            ->where(fn (Builder $q) => $q->whereDoesntHave('categoryScope')
                ->orWhereHas('categoryScope', fn (Builder $scope) => $scope->where('product_category_id', $product->category_id)))
            ->where(fn (Builder $q) => $q->whereDoesntHave('conditionScope')
                ->orWhereHas('conditionScope', fn (Builder $scope) => $scope->where('product_condition', $product->condition?->value)))
            ->where(fn (Builder $q) => $q->whereDoesntHave('warehouseScope')
                ->orWhereHas('warehouseScope', fn (Builder $scope) => $scope->whereIn('warehouse_id', $warehouseIds)))
            ->orderBy('employee_id')->orderBy('id')->get();
    }

    /** @return Collection<int, object> */
    public function myInventory(User $user, ?array $productIdsFilter = null, bool $ownedOnly = true): Collection
    {
        $employeeId = $user->employee?->id;

        if ($employeeId === null || ! $this->authorization->allows($user, ResponsibilityPermission::ViewOwn)) {
            return collect();
        }

        $active = $this->assignmentsFor($user)->where('employee_id', $employeeId)
            ->where('status', ResponsibilityAssignmentStatus::Active->value)->get();
        $productReasons = [];
        $platforms = [];
        $ownQuantities = [];
        $ownRemaining = [];
        $inventoryReasons = [];
        $inventoryPlatforms = [];

        foreach ($active as $assignment) {
            $platform = $assignment->platformScope?->platform?->name;
            $productIds = collect();
            $reason = null;

            if ($assignment->warehouseScope === null && ($assignment->brandScope !== null || $assignment->categoryScope !== null || $assignment->conditionScope !== null)) {
                $products = DB::table('products');
                if ($assignment->productScope !== null) {
                    $products->where('id', $assignment->productScope->product_id);
                }
                if ($assignment->brandScope !== null) {
                    $products->where('brand_id', $assignment->brandScope->product_brand_id);
                }
                if ($assignment->categoryScope !== null) {
                    $products->where('category_id', $assignment->categoryScope->product_category_id);
                }
                if ($assignment->conditionScope !== null) {
                    $products->where('condition', $assignment->conditionScope->product_condition->value);
                }

                $productIds = $products->pluck('id');
                $reason = collect([
                    $assignment->conditionScope?->product_condition?->label(),
                    $assignment->categoryScope?->category?->name ? 'Category: '.$assignment->categoryScope->category->name : null,
                    $assignment->brandScope?->brand?->name ? 'Brand: '.$assignment->brandScope->brand->name : null,
                    $platform ? 'Platform: '.$platform : null,
                ])->filter()->implode(' · ');
            }

            if ($assignment->productScope !== null && $assignment->warehouseScope === null) {
                $productId = $assignment->productScope->product_id;
                $productIds = DB::table('products')->where('id', $productId)
                    ->when($assignment->brandScope !== null, fn ($query) => $query->where('brand_id', $assignment->brandScope->product_brand_id))
                    ->when($assignment->categoryScope !== null, fn ($query) => $query->where('category_id', $assignment->categoryScope->product_category_id))
                    ->when($assignment->conditionScope !== null, fn ($query) => $query->where('condition', $assignment->conditionScope->product_condition->value))
                    ->pluck('id');
                $reason = 'Product Assignment'.($platform ? ' + Platform: '.$platform : '');
            }

            if ($assignment->quantityScope !== null) {
                $productId = $assignment->quantityScope->inventory->product_id;
                $productIds = collect([$productId]);
                $reason = 'Quantity Allocation'.($platform ? ' + Platform: '.$platform : '');
                $ownQuantities[$assignment->quantityScope->product_inventory_id] = ($ownQuantities[$assignment->quantityScope->product_inventory_id] ?? 0) + $assignment->quantityScope->assigned_quantity;
                $ownRemaining[$assignment->quantityScope->product_inventory_id] = ($ownRemaining[$assignment->quantityScope->product_inventory_id] ?? 0) + $this->allocations->usage($assignment)['remaining'];
            }

            if ($assignment->warehouseScope !== null) {
                $warehouse = $assignment->warehouseScope->warehouse;
                $inventoryIds = DB::table('product_inventories as scoped_inventory')
                    ->join('products as scoped_product', 'scoped_product.id', '=', 'scoped_inventory.product_id')
                    ->where('scoped_inventory.warehouse_id', $warehouse->id)
                    ->when($assignment->productScope !== null, fn ($query) => $query->where('scoped_product.id', $assignment->productScope->product_id))
                    ->when($assignment->brandScope !== null, fn ($query) => $query->where('scoped_product.brand_id', $assignment->brandScope->product_brand_id))
                    ->when($assignment->categoryScope !== null, fn ($query) => $query->where('scoped_product.category_id', $assignment->categoryScope->product_category_id))
                    ->when($assignment->conditionScope !== null, fn ($query) => $query->where('scoped_product.condition', $assignment->conditionScope->product_condition->value))
                    ->pluck('scoped_inventory.id');
                $warehouseReason = collect([
                    $assignment->conditionScope?->product_condition?->label(),
                    $assignment->productScope?->product?->sku,
                    $assignment->brandScope?->brand?->name ? 'Brand: '.$assignment->brandScope->brand->name : null,
                    $assignment->categoryScope?->category?->name ? 'Category: '.$assignment->categoryScope->category->name : null,
                    'Warehouse: '.$warehouse->name,
                    $platform ? 'Platform: '.$platform : null,
                ])->filter()->implode(' · ');

                foreach ($inventoryIds as $inventoryId) {
                    $inventoryReasons[$inventoryId][] = $warehouseReason;
                    if ($platform !== null) {
                        $inventoryPlatforms[$inventoryId][] = $platform;
                    }
                }
            }

            if ($assignment->platformScope !== null && $assignment->brandScope === null && $assignment->categoryScope === null && $assignment->conditionScope === null && $assignment->productScope === null && $assignment->quantityScope === null && $assignment->warehouseScope === null) {
                $productIds = DB::table('products')->pluck('id');
                $reason = 'Platform: '.$platform;
            }

            foreach ($productIds as $productId) {
                $productReasons[$productId][] = $reason;
                if ($platform !== null) {
                    $platforms[$productId][] = $platform;
                }
            }
        }

        if (! $ownedOnly && $productReasons === [] && $inventoryReasons === []) {
            return collect();
        }

        $rowsQuery = DB::table('products as p')
            ->leftJoin('product_brands as b', 'b.id', '=', 'p.brand_id')
            ->leftJoin('product_categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('product_inventories as pi', 'pi.product_id', '=', 'p.id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'pi.warehouse_id')
            ->select(['p.id as product_id', 'p.name', 'p.sku', 'p.model', 'p.condition', 'b.name as brand', 'c.name as category', 'pi.id as inventory_id', 'w.id as warehouse_id', 'w.name as warehouse', 'pi.available_quantity', 'pi.reserved_quantity', 'pi.damaged_quantity']);

        $employeeView = $ownedOnly && $this->ownership->isEmployeeView($user);
        if ($ownedOnly) {
            $this->ownership->apply($rowsQuery, 'pi.id', $user, 'p.id');
        } else {
            // Operational mobile lookups retain Responsibility eligibility, including zero-owned stock.
            $rowsQuery->where(function ($visible) use ($productReasons, $inventoryReasons): void {
                if ($productReasons !== []) {
                    $visible->whereIn('p.id', array_keys($productReasons));
                }
                if ($inventoryReasons !== []) {
                    $method = $productReasons === [] ? 'whereIn' : 'orWhereIn';
                    $visible->{$method}('pi.id', array_keys($inventoryReasons));
                }
            });
        }

        if ($this->purchaseAuthorization->allows($user, PurchasePermission::ViewCostHistory)) {
            $latestCost = DB::table('purchase_receipt_items as latest_pri')
                ->join('purchase_receipts as latest_pr', 'latest_pr.id', '=', 'latest_pri.purchase_receipt_id')
                ->join('purchases as latest_p', 'latest_p.id', '=', 'latest_pr.purchase_id')
                ->select('latest_pri.inventory_unit_cost')
                ->whereColumn('latest_pri.product_id', 'p.id')
                ->whereRaw('(latest_pri.accepted_quantity + latest_pri.damaged_quantity) > 0')
                ->whereNotIn('latest_p.status', ['draft', 'cancelled'])
                ->orderByDesc('latest_pr.received_at')->orderByDesc('latest_pr.id')->orderByDesc('latest_pri.id')->limit(1);
            $rowsQuery->addSelect(['latest_purchase_cost' => $latestCost]);
        }

        if ($productIdsFilter !== null) {
            $rowsQuery->whereIn('p.id', $productIdsFilter);
        }
        $rows = $rowsQuery->get();
        $allocationMetrics = $this->inventoryAllocations->employeeMetrics($employeeId, $rows->pluck('inventory_id'));
        $ownedBalances = $employeeView ? $this->ownership->metrics($user, $rows->pluck('inventory_id')) : collect();
        $capacity = collect(array_keys($ownQuantities))
            ->mapWithKeys(fn (int $inventoryId): array => [$inventoryId => $this->capacity->summary($inventoryId)]);

        return $rows->map(function (object $row) use ($ownedOnly, $employeeView, $ownedBalances, $productReasons, $platforms, $inventoryReasons, $inventoryPlatforms, $ownQuantities, $ownRemaining, $capacity, $allocationMetrics): object {
            $ownedBalance = $ownedBalances->get($row->inventory_id);
            $row->responsibility_zero_stock = $employeeView && (int) ($ownedBalance?->allocated_quantity ?? 0) === 0;
            if ($employeeView) {
                $row->available_quantity = $ownedBalance?->allocated_quantity ?? 0;
                $row->reserved_quantity = $ownedBalance?->reserved_quantity ?? 0;
                $row->damaged_quantity = null; // Physical damaged stock has no employee balance attribution.
            }
            $row->employee_owned_view = $employeeView;
            $row->available = (int) ($row->available_quantity ?? 0);
            $row->condition_label = ProductCondition::tryFrom((string) $row->condition)?->label() ?? '—';
            $row->reserved = (int) ($row->reserved_quantity ?? 0);
            $row->sellable = $row->available - $row->reserved;
            $row->physical_sellable = $row->sellable;
            $row->damaged = (int) ($row->damaged_quantity ?? 0);
            $row->assigned_quantity = (int) ($ownQuantities[$row->inventory_id] ?? 0);
            $row->remaining_allocation = (int) ($ownRemaining[$row->inventory_id] ?? 0);
            $row->is_quantity_limited = $row->assigned_quantity > 0;
            $allocation = $allocationMetrics->get($row->inventory_id);
            $row->my_reserved = (int) ($employeeView ? $ownedBalance?->reserved_quantity : $allocation?->reserved);
            $row->my_allocated = (int) ($employeeView ? $ownedBalance?->allocated_quantity : $allocation?->allocated);
            $row->my_available = max(0, $row->my_allocated - $row->my_reserved);
            $row->other_allocated = $employeeView ? null : (int) ($allocation?->other_allocated ?? 0);
            $row->system_unallocated = $employeeView ? null : (int) ($allocation?->system_unallocated ?? 0);
            $row->allocation_reconciliation_gap = $employeeView ? null : $row->available - (int) ($allocation?->ledger_allocated ?? 0);
            $row->employee_usable = max(0, $row->is_quantity_limited
                ? min($row->my_available, $row->remaining_allocation)
                : ($ownedOnly && ! $employeeView ? $row->sellable : $row->my_available));
            $row->stock_status = match (true) {
                $row->employee_usable === 0 => 'out_of_stock',
                $row->employee_usable < 2 => 'low_stock',
                default => 'in_stock',
            };
            $summary = $capacity->get($row->inventory_id);
            $row->aggregate_assigned = (int) ($summary['assigned'] ?? 0);
            $row->aggregate_outstanding = (int) ($summary['outstanding'] ?? 0);
            $row->remaining_assignable = (int) ($summary['remaining'] ?? $row->sellable);
            $row->capacity_status = $summary === null ? 'OK' : $summary['status']->getLabel();
            $row->visibility_reasons = array_values(array_unique([
                ...($productReasons[$row->product_id] ?? []),
                ...($inventoryReasons[$row->inventory_id] ?? []),
            ]));
            if ($row->visibility_reasons === []) {
                $row->visibility_reasons = [$employeeView ? 'Employee allocation ownership' : 'Company inventory'];
            }
            if ($row->responsibility_zero_stock) {
                array_unshift($row->visibility_reasons, 'Responsibility scope · Out of Stock');
                $row->aggregate_assigned = $row->aggregate_outstanding = $row->remaining_assignable = 0;
                $row->capacity_status = 'Not applicable';
            }
            $row->platforms = array_values(array_unique([
                ...($platforms[$row->product_id] ?? []),
                ...($inventoryPlatforms[$row->inventory_id] ?? []),
            ]));

            return $row;
        });
    }

    public function myResponsibilities(User $user): Collection
    {
        if ($user->employee === null || ! $this->authorization->allows($user, ResponsibilityPermission::ViewOwn)) {
            return collect();
        }

        return $this->assignmentsFor($user)
            ->where('employee_id', $user->employee->id)
            ->where('status', ResponsibilityAssignmentStatus::Active->value)
            ->get()
            ->map(function (ResponsibilityAssignment $assignment): array {
                $product = $assignment->productScope?->product?->name ?? $assignment->quantityScope?->inventory?->product?->name;
                $parts = collect([
                    $assignment->warehouseScope?->warehouse?->name,
                    $assignment->conditionScope?->product_condition?->label(),
                    $assignment->categoryScope?->category?->name,
                    $assignment->brandScope?->brand?->name,
                    $product,
                ])->filter()->values();
                $isQuantity = $assignment->quantityScope !== null;

                return [
                    'reference' => $assignment->reference,
                    'type' => $isQuantity ? 'Quantity Responsibility' : $this->scopeType($assignment),
                    'scope' => $parts->isEmpty() ? 'All Products' : $parts->implode(' · '),
                    'platform' => $assignment->platformScope?->platform?->name,
                    'quantity' => $isQuantity ? (int) $assignment->quantityScope->assigned_quantity : null,
                    'remaining' => $isQuantity ? $this->allocations->usage($assignment)['remaining'] : null,
                ];
            });
    }

    public function myPlatformResponsibilities(User $user): Collection
    {
        if ($user->employee === null || ! $this->authorization->allows($user, ResponsibilityPermission::ViewOwn)) {
            return collect();
        }

        return $this->assignmentsFor($user)
            ->where('employee_id', $user->employee->id)
            ->where('status', ResponsibilityAssignmentStatus::Active->value)
            ->whereHas('platformScope')
            ->get()
            ->map(fn (ResponsibilityAssignment $assignment): array => [
                'reference' => $assignment->reference,
                'platform' => $assignment->platformScope->platform->name,
                'brand' => $assignment->brandScope?->brand?->name,
                'category' => $assignment->categoryScope?->category?->name,
                'product' => $assignment->productScope?->product?->name ?? $assignment->quantityScope?->inventory?->product?->name,
                'warehouse' => $assignment->warehouseScope?->warehouse?->name,
                'condition' => $assignment->conditionScope?->product_condition?->label(),
            ]);
    }

    private function scopeType(ResponsibilityAssignment $assignment): string
    {
        return collect([
            $assignment->categoryScope !== null ? 'Category' : null,
            $assignment->brandScope !== null ? 'Brand' : null,
            $assignment->productScope !== null ? 'Product' : null,
            $assignment->warehouseScope !== null ? 'Warehouse' : null,
            $assignment->conditionScope !== null ? 'Condition' : null,
            $assignment->platformScope !== null ? 'Platform' : null,
        ])->filter()->implode(' + ');
    }
}
