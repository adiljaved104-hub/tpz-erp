<?php

namespace App\Services\Responsibilities;

use App\Enums\EmployeeRole;
use App\Enums\ResponsibilityAssignmentStatus;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ResponsibilityProductScopeService
{
    public function requiresScope(User $user): bool
    {
        return in_array($user->employee?->role, [EmployeeRole::Manager, EmployeeRole::Staff], true);
    }

    public function apply(Builder $query, string $qualifiedProductColumn, User $user, bool $forceResponsibility = false): Builder
    {
        if (! $forceResponsibility && ! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;

        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $scope) use ($employeeId, $qualifiedProductColumn): void {
            $scope->whereExists(function (Builder $direct) use ($employeeId, $qualifiedProductColumn): void {
                $direct->selectRaw('1')
                    ->from('responsibility_assignments as direct_ra')
                    ->join('responsibility_assignment_products as direct_rap', 'direct_rap.assignment_id', '=', 'direct_ra.id')
                    ->where('direct_ra.employee_id', $employeeId)
                    ->where('direct_ra.status', ResponsibilityAssignmentStatus::Active->value)
                    ->whereNull('direct_ra.ended_at')
                    ->where('direct_ra.effective_at', '<=', now())
                    ->whereColumn('direct_rap.product_id', $qualifiedProductColumn);
                $this->matchingRequiredProductScopes($direct, $qualifiedProductColumn, 'direct_ra');
                $this->matchingRequiredWarehouseScope($direct, $qualifiedProductColumn, 'direct_ra');
            })->orWhereExists(function (Builder $quantity) use ($employeeId, $qualifiedProductColumn): void {
                $quantity->selectRaw('1')
                    ->from('responsibility_assignments as quantity_ra')
                    ->join('inventory_responsibility_quantities as quantity_irq', 'quantity_irq.assignment_id', '=', 'quantity_ra.id')
                    ->join('product_inventories as quantity_pi', 'quantity_pi.id', '=', 'quantity_irq.product_inventory_id')
                    ->where('quantity_ra.employee_id', $employeeId)
                    ->where('quantity_ra.status', ResponsibilityAssignmentStatus::Active->value)
                    ->whereNull('quantity_ra.ended_at')
                    ->where('quantity_ra.effective_at', '<=', now())
                    ->whereColumn('quantity_pi.product_id', $qualifiedProductColumn);
                $this->matchingRequiredProductScopes($quantity, $qualifiedProductColumn, 'quantity_ra');
                $this->matchingRequiredWarehouseScope($quantity, $qualifiedProductColumn, 'quantity_ra', 'quantity_pi.warehouse_id');
            })->orWhereExists(function (Builder $warehouse) use ($employeeId, $qualifiedProductColumn): void {
                $warehouse->selectRaw('1')
                    ->from('responsibility_assignments as warehouse_ra')
                    ->join('responsibility_assignment_warehouses as warehouse_scope', 'warehouse_scope.assignment_id', '=', 'warehouse_ra.id')
                    ->join('product_inventories as warehouse_pi', 'warehouse_pi.warehouse_id', '=', 'warehouse_scope.warehouse_id')
                    ->where('warehouse_ra.employee_id', $employeeId)
                    ->where('warehouse_ra.status', ResponsibilityAssignmentStatus::Active->value)
                    ->whereNull('warehouse_ra.ended_at')
                    ->where('warehouse_ra.effective_at', '<=', now())
                    ->whereColumn('warehouse_pi.product_id', $qualifiedProductColumn)
                    ->where(function (Builder $condition) use ($qualifiedProductColumn): void {
                        $condition->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_conditions as warehouse_condition_none')->whereColumn('warehouse_condition_none.assignment_id', 'warehouse_ra.id'))
                            ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_conditions as warehouse_condition_match')->join('products as warehouse_condition_product', 'warehouse_condition_product.condition', '=', 'warehouse_condition_match.product_condition')->whereColumn('warehouse_condition_match.assignment_id', 'warehouse_ra.id')->whereColumn('warehouse_condition_product.id', $qualifiedProductColumn));
                    });
                $this->matchingRequiredProductScopes($warehouse, $qualifiedProductColumn, 'warehouse_ra');
            })->orWhereExists(function (Builder $dimensions) use ($employeeId, $qualifiedProductColumn): void {
                $dimensions->selectRaw('1')
                    ->from('responsibility_assignments as dimension_ra')
                    ->where('dimension_ra.employee_id', $employeeId)
                    ->where('dimension_ra.status', ResponsibilityAssignmentStatus::Active->value)
                    ->whereNull('dimension_ra.ended_at')
                    ->where('dimension_ra.effective_at', '<=', now());
                $this->matchingProductDimensions($dimensions, $qualifiedProductColumn, 'dimension_ra');
                $this->matchingRequiredProductScopes($dimensions, $qualifiedProductColumn, 'dimension_ra');
            });
        });
    }

    /** Read-only eligibility for products without any physical location; no warehouse/quantity scope can prove one. */
    public function applyNoLocationProducts(Builder $query, string $productColumn, User $user): Builder
    {
        return $query->whereExists(function (Builder $assignment) use ($productColumn, $user): void {
            $assignment->selectRaw('1')->from('responsibility_assignments as missing_ra')
                ->where('missing_ra.employee_id', $user->employee?->id ?? 0)
                ->where('missing_ra.status', ResponsibilityAssignmentStatus::Active->value)
                ->whereNull('missing_ra.ended_at')
                ->where('missing_ra.effective_at', '<=', now())
                ->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_warehouses as missing_warehouse')->whereColumn('missing_warehouse.assignment_id', 'missing_ra.id'))
                ->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('inventory_responsibility_quantities as missing_quantity')->whereColumn('missing_quantity.assignment_id', 'missing_ra.id'))
                ->where(function (Builder $kind) use ($productColumn): void {
                    $kind->whereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_products as missing_product')->whereColumn('missing_product.assignment_id', 'missing_ra.id'))
                        ->orWhere(fn (Builder $dimensions) => $this->matchingProductDimensions($dimensions, $productColumn, 'missing_ra'))
                        ->orWhereExists(fn (Builder $platform) => $platform->selectRaw('1')->from('responsibility_assignment_platforms as missing_platform')
                            ->join('product_marketplace_listings as missing_listing', 'missing_listing.marketplace_platform_id', '=', 'missing_platform.marketplace_platform_id')
                            ->whereColumn('missing_platform.assignment_id', 'missing_ra.id')->whereColumn('missing_listing.product_id', $productColumn));
                });
            $this->matchingRequiredProductScopes($assignment, $productColumn, 'missing_ra');
        });
    }

    public function canAccessProduct(User $user, int $productId): bool
    {
        $query = DB::table('products')->where('products.id', $productId);

        return $this->apply($query, 'products.id', $user)->exists();
    }

    public function applyInventories(Builder $query, string $inventoryAlias, User $user): Builder
    {
        if (! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $this->applyInventoriesForEmployees($query, $inventoryAlias, [$employeeId]);
    }

    /** @param array<int, int> $employeeIds */
    public function applyInventoriesForEmployees(Builder $query, string $inventoryAlias, array $employeeIds): Builder
    {
        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        if ($employeeIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $this->inventoryScope($query, $inventoryAlias, $employeeIds);
    }

    /** Match the original exact dimensions for an audited handover, including ended scope. */
    public function applyInventoriesForAssignments(Builder $query, string $inventoryAlias, array $assignmentIds): Builder
    {
        return $this->inventoryScope($query, $inventoryAlias, [], $assignmentIds);
    }

    private function inventoryScope(Builder $query, string $inventoryAlias, array $employeeIds, ?array $assignmentIds = null): Builder
    {
        return $query->whereExists(function (Builder $assignment) use ($employeeIds, $inventoryAlias, $assignmentIds): void {
            $assignment->selectRaw('1')
                ->from('responsibility_assignments as inventory_ra');
            if ($assignmentIds !== null) {
                $assignment->whereIn('inventory_ra.id', $assignmentIds);
            } else {
                $assignment->whereIn('inventory_ra.employee_id', $employeeIds)
                    ->where('inventory_ra.status', ResponsibilityAssignmentStatus::Active->value)
                    ->whereNull('inventory_ra.ended_at')
                    ->where('inventory_ra.effective_at', '<=', now());
            }
            $assignment
                ->where(function (Builder $platform) use ($inventoryAlias): void {
                    $platform->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_platforms as inventory_platform_none')
                        ->whereColumn('inventory_platform_none.assignment_id', 'inventory_ra.id'))
                        ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')
                            ->from('responsibility_assignment_platforms as inventory_platform_scope')
                            ->join('warehouses as inventory_platform_warehouse', 'inventory_platform_warehouse.marketplace_platform_id', '=', 'inventory_platform_scope.marketplace_platform_id')
                            ->whereColumn('inventory_platform_scope.assignment_id', 'inventory_ra.id')
                            ->whereColumn('inventory_platform_warehouse.id', "{$inventoryAlias}.warehouse_id"))
                        ->orWhere(function (Builder $physical) use ($inventoryAlias): void {
                            $physical->whereExists(fn (Builder $scope) => $scope->selectRaw('1')
                                ->from('warehouses as inventory_physical_warehouse')
                                ->whereColumn('inventory_physical_warehouse.id', "{$inventoryAlias}.warehouse_id")
                                ->whereNull('inventory_physical_warehouse.marketplace_platform_id'))
                                ->where(function (Builder $bounded): void {
                                    $bounded->whereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_warehouses as inventory_physical_warehouse_scope')->whereColumn('inventory_physical_warehouse_scope.assignment_id', 'inventory_ra.id'))
                                        ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_products as inventory_physical_product')->whereColumn('inventory_physical_product.assignment_id', 'inventory_ra.id'))
                                        ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_brands as inventory_physical_brand')->whereColumn('inventory_physical_brand.assignment_id', 'inventory_ra.id'))
                                        ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_categories as inventory_physical_category')->whereColumn('inventory_physical_category.assignment_id', 'inventory_ra.id'))
                                        ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_conditions as inventory_physical_condition')->whereColumn('inventory_physical_condition.assignment_id', 'inventory_ra.id'))
                                        ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('inventory_responsibility_quantities as inventory_physical_quantity')->whereColumn('inventory_physical_quantity.assignment_id', 'inventory_ra.id'));
                                });
                        });
                })
                ->where(function (Builder $condition) use ($inventoryAlias): void {
                    $condition->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_conditions as inventory_condition_none')
                        ->whereColumn('inventory_condition_none.assignment_id', 'inventory_ra.id'))
                        ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')
                            ->from('responsibility_assignment_conditions as inventory_condition_match')
                            ->join('products as inventory_condition_product', 'inventory_condition_product.condition', '=', 'inventory_condition_match.product_condition')
                            ->whereColumn('inventory_condition_match.assignment_id', 'inventory_ra.id')
                            ->whereColumn('inventory_condition_product.id', "{$inventoryAlias}.product_id"));
                })
                ->where(function (Builder $product) use ($inventoryAlias): void {
                    $product->whereExists(fn (Builder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_products as inventory_product_scope')
                        ->whereColumn('inventory_product_scope.assignment_id', 'inventory_ra.id')
                        ->whereColumn('inventory_product_scope.product_id', "{$inventoryAlias}.product_id"))
                        ->orWhere(function (Builder $dimensions) use ($inventoryAlias): void {
                            $this->matchingProductDimensions($dimensions, "{$inventoryAlias}.product_id", 'inventory_ra');
                        })
                        ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')
                            ->from('inventory_responsibility_quantities as inventory_quantity_scope')
                            ->whereColumn('inventory_quantity_scope.assignment_id', 'inventory_ra.id')
                            ->whereColumn('inventory_quantity_scope.product_inventory_id', "{$inventoryAlias}.id"))
                        ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')
                            ->from('responsibility_assignment_warehouses as inventory_warehouse_scope')
                            ->whereColumn('inventory_warehouse_scope.assignment_id', 'inventory_ra.id')
                            ->whereColumn('inventory_warehouse_scope.warehouse_id', "{$inventoryAlias}.warehouse_id"))
                        ->orWhere(function (Builder $platformOnly): void {
                            $platformOnly->whereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_platforms as inventory_platform_only')->whereColumn('inventory_platform_only.assignment_id', 'inventory_ra.id'))
                                ->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_products as inventory_no_product')->whereColumn('inventory_no_product.assignment_id', 'inventory_ra.id'))
                                ->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_brands as inventory_no_brand')->whereColumn('inventory_no_brand.assignment_id', 'inventory_ra.id'))
                                ->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_categories as inventory_no_category')->whereColumn('inventory_no_category.assignment_id', 'inventory_ra.id'))
                                ->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_conditions as inventory_no_condition')->whereColumn('inventory_no_condition.assignment_id', 'inventory_ra.id'))
                                ->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('inventory_responsibility_quantities as inventory_no_quantity')->whereColumn('inventory_no_quantity.assignment_id', 'inventory_ra.id'))
                                ->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('responsibility_assignment_warehouses as inventory_no_warehouse')->whereColumn('inventory_no_warehouse.assignment_id', 'inventory_ra.id'));
                        });
                });
            $this->matchingRequiredProductScopes($assignment, "{$inventoryAlias}.product_id", 'inventory_ra');
            $this->matchingRequiredWarehouseScope($assignment, "{$inventoryAlias}.product_id", 'inventory_ra', "{$inventoryAlias}.warehouse_id");
            $this->matchingRequiredQuantityScope($assignment, $inventoryAlias, 'inventory_ra');
        });
    }

    /**
     * Scope read-only Stock by Location visibility to an active assignment that
     * explicitly names this inventory's warehouse. All narrower dimensions on
     * that same assignment continue to apply.
     */
    public function applyWarehouseAssignedInventories(Builder $query, string $inventoryAlias, User $user): Builder
    {
        return $this->applyWarehouseVisibilityScope($query, $inventoryAlias, $user, false, true);
    }

    public function applyWarehouseAssignedInventoriesWithHolderVisibility(Builder $query, string $inventoryAlias, User $user): Builder
    {
        return $this->applyWarehouseVisibilityScope($query, $inventoryAlias, $user, true, true);
    }

    public function canViewWarehouseHolders(User $user, int $inventoryId): bool
    {
        if (! $this->requiresScope($user)) {
            return true;
        }

        $query = DB::table('product_inventories')->where('product_inventories.id', $inventoryId);
        $this->applyWarehouseAssignedInventoriesWithHolderVisibility($query, 'product_inventories', $user);

        return $query->exists();
    }

    private function applyWarehouseVisibilityScope(Builder $query, string $inventoryAlias, User $user, bool $holdersOnly, bool $includeShared): Builder
    {
        if (! $this->requiresScope($user)) {
            return $query->whereRaw('1 = 0');
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereExists(function (Builder $visibility) use ($employeeId, $inventoryAlias, $holdersOnly, $includeShared): void {
            $visibility->selectRaw('1')->where(function (Builder $paths) use ($employeeId, $inventoryAlias, $holdersOnly, $includeShared): void {
                $paths->whereExists(function (Builder $operational) use ($employeeId, $inventoryAlias): void {
                    $operational->selectRaw('1')
                        ->from('responsibility_assignments as warehouse_view_ra')
                        ->join('responsibility_assignment_warehouses as warehouse_view_scope', 'warehouse_view_scope.assignment_id', '=', 'warehouse_view_ra.id')
                        ->where('warehouse_view_ra.employee_id', $employeeId)
                        ->where('warehouse_view_ra.status', ResponsibilityAssignmentStatus::Active->value)
                        ->whereNull('warehouse_view_ra.ended_at')
                        ->where('warehouse_view_ra.effective_at', '<=', now())
                        ->whereColumn('warehouse_view_scope.warehouse_id', "{$inventoryAlias}.warehouse_id");

                    $this->matchingRequiredProductScopes($operational, "{$inventoryAlias}.product_id", 'warehouse_view_ra');
                    $this->matchingRequiredWarehousePlatformScope($operational, $inventoryAlias, 'warehouse_view_ra');
                    $this->matchingRequiredQuantityScope($operational, $inventoryAlias, 'warehouse_view_ra');
                });

                if ($includeShared) {
                    $paths->orWhereExists(function (Builder $sharedRead) use ($employeeId, $inventoryAlias, $holdersOnly): void {
                        $sharedRead->selectRaw('1')
                            ->from('warehouse_stock_visibility_grants as warehouse_visibility_grant')
                            ->join('products as warehouse_visibility_product', 'warehouse_visibility_product.id', '=', "{$inventoryAlias}.product_id")
                            ->where('warehouse_visibility_grant.employee_id', $employeeId)
                            ->where('warehouse_visibility_grant.status', 'active')
                            ->whereNull('warehouse_visibility_grant.ended_at')
                            ->where('warehouse_visibility_grant.effective_at', '<=', now())
                            ->where('warehouse_visibility_grant.view_stock', true)
                            ->whereColumn('warehouse_visibility_grant.warehouse_id', "{$inventoryAlias}.warehouse_id")
                            ->whereColumn('warehouse_visibility_grant.product_condition', 'warehouse_visibility_product.condition');

                        if ($holdersOnly) {
                            $sharedRead->where('warehouse_visibility_grant.view_employee_stock_holders', true);
                        }
                    });
                }
            });
        });
    }

    /** Whether this employee has an active assignment that explicitly scopes a warehouse. */
    public function hasActiveWarehouseAssignment(User $user): bool
    {
        $employeeId = $user->employee?->id;

        if (! $this->requiresScope($user) || $employeeId === null) {
            return false;
        }

        return DB::table('responsibility_assignments as warehouse_assignment')
            ->join('responsibility_assignment_warehouses as warehouse_scope', 'warehouse_scope.assignment_id', '=', 'warehouse_assignment.id')
            ->where('warehouse_assignment.employee_id', $employeeId)
            ->where('warehouse_assignment.status', ResponsibilityAssignmentStatus::Active->value)
            ->whereNull('warehouse_assignment.ended_at')
            ->where('warehouse_assignment.effective_at', '<=', now())
            ->exists();
    }

    public function inventoryIds(User $user): Builder
    {
        return $this->applyInventories(DB::table('product_inventories'), 'product_inventories', $user)
            ->select('product_inventories.id');
    }

    /**
     * Stock Requests may use existing operational product scope or a shared
     * warehouse grant that permits both stock and holder visibility. The
     * latter is required because the existing approval workflow snapshots and
     * displays the original allocation sources.
     */
    public function stockRequestInventoryIds(User $user): Builder
    {
        $query = DB::table('product_inventories');
        if (! $this->requiresScope($user)) {
            return $query->select('product_inventories.id');
        }

        return $query->where(function (Builder $visible) use ($user): void {
            $visible->where(fn (Builder $operational) => $this->applyInventories($operational, 'product_inventories', $user))
                ->orWhere(fn (Builder $shared) => $this->applyWarehouseAssignedInventoriesWithHolderVisibility($shared, 'product_inventories', $user));
        })->select('product_inventories.id');
    }

    public function canAccessInventory(User $user, int $inventoryId): bool
    {
        return $this->applyInventories(
            DB::table('product_inventories')->where('product_inventories.id', $inventoryId),
            'product_inventories',
            $user,
        )->exists();
    }

    private function matchingProductDimensions(Builder $query, string $productColumn, string $assignmentAlias): void
    {
        $query->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')
            ->from('responsibility_assignment_warehouses as dimension_warehouse')
            ->whereColumn('dimension_warehouse.assignment_id', "{$assignmentAlias}.id"))
            ->where(function (Builder $present) use ($assignmentAlias): void {
                $present->whereExists(fn (Builder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_brands as dimension_brand_present')
                    ->whereColumn('dimension_brand_present.assignment_id', "{$assignmentAlias}.id"))
                    ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_categories as dimension_category_present')
                        ->whereColumn('dimension_category_present.assignment_id', "{$assignmentAlias}.id"))
                    ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_conditions as dimension_condition_present')
                        ->whereColumn('dimension_condition_present.assignment_id', "{$assignmentAlias}.id"));
            })->where(function (Builder $brand) use ($productColumn, $assignmentAlias): void {
                $brand->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_brands as dimension_brand_none')
                    ->whereColumn('dimension_brand_none.assignment_id', "{$assignmentAlias}.id"))
                    ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_brands as dimension_brand_match')
                        ->join('products as dimension_brand_product', 'dimension_brand_product.brand_id', '=', 'dimension_brand_match.product_brand_id')
                        ->whereColumn('dimension_brand_match.assignment_id', "{$assignmentAlias}.id")
                        ->whereColumn('dimension_brand_product.id', $productColumn));
            })->where(function (Builder $category) use ($productColumn, $assignmentAlias): void {
                $category->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_categories as dimension_category_none')
                    ->whereColumn('dimension_category_none.assignment_id', "{$assignmentAlias}.id"))
                    ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_categories as dimension_category_match')
                        ->join('products as dimension_category_product', 'dimension_category_product.category_id', '=', 'dimension_category_match.product_category_id')
                        ->whereColumn('dimension_category_match.assignment_id', "{$assignmentAlias}.id")
                        ->whereColumn('dimension_category_product.id', $productColumn));
            })->where(function (Builder $condition) use ($productColumn, $assignmentAlias): void {
                $condition->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_conditions as dimension_condition_none')
                    ->whereColumn('dimension_condition_none.assignment_id', "{$assignmentAlias}.id"))
                    ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_conditions as dimension_condition_match')
                        ->join('products as dimension_condition_product', 'dimension_condition_product.condition', '=', 'dimension_condition_match.product_condition')
                        ->whereColumn('dimension_condition_match.assignment_id', "{$assignmentAlias}.id")
                        ->whereColumn('dimension_condition_product.id', $productColumn));
            });
    }

    private function matchingRequiredProductScopes(Builder $query, string $productColumn, string $assignmentAlias): void
    {
        foreach ([
            'products' => ['product_id', 'id'],
            'brands' => ['product_brand_id', 'brand_id'],
            'categories' => ['product_category_id', 'category_id'],
            'conditions' => ['product_condition', 'condition'],
        ] as $dimension => [$scopeColumn, $attribute]) {
            $table = 'responsibility_assignment_'.$dimension;
            $alias = 'required_'.$dimension;
            $query->where(function (Builder $required) use ($table, $alias, $scopeColumn, $attribute, $productColumn, $assignmentAlias): void {
                $required->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from($table.' as '.$alias.'_none')
                    ->whereColumn($alias.'_none.assignment_id', $assignmentAlias.'.id'))
                    ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')->from($table.' as '.$alias.'_match')
                        ->join('products as '.$alias.'_product', $alias.'_product.'.$attribute, '=', $alias.'_match.'.$scopeColumn)
                        ->whereColumn($alias.'_match.assignment_id', $assignmentAlias.'.id')
                        ->whereColumn($alias.'_product.id', $productColumn));
            });
        }
    }

    private function matchingRequiredWarehouseScope(Builder $query, string $productColumn, string $assignmentAlias, ?string $warehouseColumn = null): void
    {
        $query->where(function (Builder $required) use ($productColumn, $assignmentAlias, $warehouseColumn): void {
            $required->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')
                ->from('responsibility_assignment_warehouses as required_warehouse_none')
                ->whereColumn('required_warehouse_none.assignment_id', $assignmentAlias.'.id'))
                ->orWhereExists(function (Builder $scope) use ($productColumn, $assignmentAlias, $warehouseColumn): void {
                    $scope->selectRaw('1')->from('responsibility_assignment_warehouses as required_warehouse_match')
                        ->whereColumn('required_warehouse_match.assignment_id', $assignmentAlias.'.id');
                    if ($warehouseColumn !== null) {
                        $scope->whereColumn('required_warehouse_match.warehouse_id', $warehouseColumn);
                    } else {
                        $scope->join('product_inventories as required_warehouse_inventory', 'required_warehouse_inventory.warehouse_id', '=', 'required_warehouse_match.warehouse_id')
                            ->whereColumn('required_warehouse_inventory.product_id', $productColumn);
                    }
                });
        });
    }

    private function matchingRequiredQuantityScope(Builder $query, string $inventoryAlias, string $assignmentAlias): void
    {
        $query->where(fn (Builder $required) => $required
            ->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')->from('inventory_responsibility_quantities as required_quantity_none')
                ->whereColumn('required_quantity_none.assignment_id', "{$assignmentAlias}.id"))
            ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('inventory_responsibility_quantities as required_quantity_match')
                ->whereColumn('required_quantity_match.assignment_id', "{$assignmentAlias}.id")
                ->whereColumn('required_quantity_match.product_inventory_id', "{$inventoryAlias}.id")));
    }

    private function matchingRequiredWarehousePlatformScope(Builder $query, string $inventoryAlias, string $assignmentAlias): void
    {
        $query->where(function (Builder $required) use ($inventoryAlias, $assignmentAlias): void {
            $required->whereNotExists(fn (Builder $scope) => $scope->selectRaw('1')
                ->from('responsibility_assignment_platforms as warehouse_platform_none')
                ->whereColumn('warehouse_platform_none.assignment_id', "{$assignmentAlias}.id"))
                // An explicitly scoped neutral physical warehouse is one pool,
                // not a separate pool for every marketplace.
                ->orWhereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('warehouses as warehouse_platform_neutral')
                    ->whereColumn('warehouse_platform_neutral.id', "{$inventoryAlias}.warehouse_id")
                    ->whereNull('warehouse_platform_neutral.marketplace_platform_id'))
                ->orWhereExists(function (Builder $scope) use ($inventoryAlias, $assignmentAlias): void {
                    $scope->selectRaw('1')
                        ->from('responsibility_assignment_platforms as warehouse_platform_match')
                        ->join('warehouses as warehouse_platform_warehouse', 'warehouse_platform_warehouse.marketplace_platform_id', '=', 'warehouse_platform_match.marketplace_platform_id')
                        ->whereColumn('warehouse_platform_match.assignment_id', "{$assignmentAlias}.id")
                        ->whereColumn('warehouse_platform_warehouse.id', "{$inventoryAlias}.warehouse_id");
                });
        });
    }
}
