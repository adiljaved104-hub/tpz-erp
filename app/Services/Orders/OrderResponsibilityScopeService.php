<?php

namespace App\Services\Orders;

use App\Enums\EmployeeRole;
use App\Enums\ResponsibilityAssignmentStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class OrderResponsibilityScopeService
{
    public function requiresScope(User $user): bool
    {
        return in_array($user->employee?->role, [EmployeeRole::Manager, EmployeeRole::Staff], true);
    }

    public function applyProducts(Builder $query, User $user, ?int $platformId, int $warehouseId): Builder
    {
        return $this->applyProductScope($query, $user, $platformId, $warehouseId);
    }

    public function applyReceivingProducts(Builder $query, User $user, int $warehouseId): Builder
    {
        if ($warehouseId < 1 && $this->requiresScope($user)) {
            return $query->whereRaw('1 = 0');
        }

        return $this->applyProductScope($query, $user, null, $warehouseId, receiving: true);
    }

    public function canReceiveProduct(User $user, int $productId, int $warehouseId): bool
    {
        return $this->applyReceivingProducts(Product::query()->whereKey($productId), $user, $warehouseId)->exists();
    }

    private function applyProductScope(Builder $query, User $user, ?int $platformId, int $warehouseId, bool $receiving = false): Builder
    {
        if (! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;

        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereExists(fn (QueryBuilder $assignment) => $this->matchingAssignment(
            $assignment,
            $employeeId,
            'products.id',
            'products.brand_id',
            'products.category_id',
            'products.condition',
            $platformId,
            $warehouseId,
            $receiving,
        ));
    }

    public function canAccessProduct(User $user, int $productId, ?int $platformId, int $warehouseId): bool
    {
        return $this->applyProducts(Product::query()->whereKey($productId), $user, $platformId, $warehouseId)->exists();
    }

    public function hasMatchingActiveResponsibility(User $user, int $productId, ?int $platformId, int $warehouseId): bool
    {
        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return false;
        }

        return Product::query()->whereKey($productId)
            ->whereExists(fn (QueryBuilder $assignment) => $this->matchingAssignment(
                $assignment,
                $employeeId,
                'products.id',
                'products.brand_id',
                'products.category_id',
                'products.condition',
                $platformId,
                $warehouseId,
            ))->exists();
    }

    public function canAccessOrder(User $user, Order $order): bool
    {
        if (! $this->requiresScope($user)) {
            return true;
        }

        $productIds = $order->items()->pluck('product_id');

        return $productIds->isNotEmpty() && $productIds->every(fn (int $productId): bool => $this->canAccessProduct(
            $user,
            $productId,
            $order->marketplace_platform_id,
            $order->warehouse_id,
        ));
    }

    public function applyOrders(Builder $query, User $user, bool $forceResponsibility = false): Builder
    {
        if (! $forceResponsibility && ! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('items')->whereNotExists(function (QueryBuilder $uncovered) use ($employeeId): void {
            $uncovered->selectRaw('1')
                ->from('order_items as scoped_order_items')
                ->join('products as scoped_order_products', 'scoped_order_products.id', '=', 'scoped_order_items.product_id')
                ->whereColumn('scoped_order_items.order_id', 'orders.id')
                ->whereNotExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                    $assignment,
                    $employeeId,
                    'scoped_order_products.id',
                    'scoped_order_products.brand_id',
                    'scoped_order_products.category_id',
                    'scoped_order_products.condition',
                    'orders.marketplace_platform_id',
                    'orders.warehouse_id',
                ));
        });
    }

    public function applySalesReservations(Builder $query, User $user): Builder
    {
        if (! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereNotExists(function (QueryBuilder $uncovered) use ($employeeId): void {
            $uncovered->selectRaw('1')
                ->from('inventory_reservations as scoped_sales_holds')
                ->join('products as scoped_sales_products', 'scoped_sales_products.id', '=', 'scoped_sales_holds.product_id')
                ->whereColumn('scoped_sales_holds.sales_reservation_id', 'sales_reservations.id')
                ->whereNull('scoped_sales_holds.sales_reservation_recipe_line_id')
                ->whereNotExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                    $assignment,
                    $employeeId,
                    'scoped_sales_products.id',
                    'scoped_sales_products.brand_id',
                    'scoped_sales_products.category_id',
                    'scoped_sales_products.condition',
                    'sales_reservations.marketplace_platform_id',
                    'sales_reservations.warehouse_id',
                ));
        });
    }

    public function applyAfterSalesOrders(Builder $query, User $user, bool $forceResponsibility = false): Builder
    {
        if (! $forceResponsibility && ! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('items')->whereExists(function (QueryBuilder $uncovered) use ($employeeId): void {
            $uncovered->selectRaw('1')
                ->from('order_items as scoped_order_items')
                ->join('products as scoped_order_products', 'scoped_order_products.id', '=', 'scoped_order_items.product_id')
                ->whereColumn('scoped_order_items.order_id', 'orders.id')
                ->whereExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                    $assignment,
                    $employeeId,
                    'scoped_order_products.id',
                    'scoped_order_products.brand_id',
                    'scoped_order_products.category_id',
                    'scoped_order_products.condition',
                    'orders.marketplace_platform_id',
                    'orders.warehouse_id',
                ));
        });
    }

    /** Scope order_items within an orders query to the currently authorized product lines. */
    public function applyAfterSalesOrderItems(Builder $query, User $user): Builder
    {
        if (! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('product', fn (Builder $products) => $products->whereExists(
            fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                $assignment, $employeeId, 'products.id', 'products.brand_id', 'products.category_id',
                'products.condition', 'orders.marketplace_platform_id', 'orders.warehouse_id',
            ),
        ));
    }

    public function applyCustomerReturns(Builder $query, User $user, bool $forceResponsibility = false): Builder
    {
        if (! $forceResponsibility && ! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('items')->whereNotExists(function (QueryBuilder $uncovered) use ($employeeId): void {
            $uncovered->selectRaw('1')
                ->from('customer_return_items as scoped_order_items')
                ->join('products as scoped_order_products', 'scoped_order_products.id', '=', 'scoped_order_items.product_id')
                ->whereColumn('scoped_order_items.customer_return_id', 'customer_returns.id')
                ->whereNotExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                    $assignment,
                    $employeeId,
                    'scoped_order_products.id',
                    'scoped_order_products.brand_id',
                    'scoped_order_products.category_id',
                    'scoped_order_products.condition',
                    'customer_returns.marketplace_platform_id',
                    'customer_returns.fulfillment_warehouse_id',
                ));
        });
    }

    /** Read-only report coverage, using the original fulfillment location and actual marketplace. */
    public function applyCustomerReturnReports(Builder $query, int $employeeId): Builder
    {
        return $query->whereExists(fn (QueryBuilder $items) => $items->selectRaw('1')->from('customer_return_items as report_return_items')
            ->whereColumn('report_return_items.customer_return_id', 'customer_returns.id'))
            ->whereNotExists(function (QueryBuilder $uncovered) use ($employeeId): void {
                $uncovered->selectRaw('1')->from('customer_return_items as report_return_items')
                    ->join('products as report_return_products', 'report_return_products.id', '=', 'report_return_items.product_id')
                    ->whereColumn('report_return_items.customer_return_id', 'customer_returns.id')
                    ->whereNotExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                        $assignment, $employeeId, 'report_return_products.id', 'report_return_products.brand_id',
                        'report_return_products.category_id', 'report_return_products.condition',
                        'customer_returns.marketplace_platform_id', 'customer_returns.fulfillment_warehouse_id',
                    ));
            });
    }

    /** Whole-transfer access uses the same conjunctive matcher as direct actions. */
    public function applyStockTransfers(Builder $query, User $user): Builder
    {
        if (! $this->requiresScope($user)) {
            return $query;
        }
        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('items')->whereNotExists(function (QueryBuilder $uncovered) use ($employeeId): void {
            $uncovered->selectRaw('1')->from('stock_transfer_items as scoped_transfer_items')
                ->join('products as scoped_transfer_products', 'scoped_transfer_products.id', '=', 'scoped_transfer_items.product_id')
                ->join('warehouses as scoped_transfer_source', 'scoped_transfer_source.id', '=', 'stock_transfers.source_warehouse_id')
                ->join('warehouses as scoped_transfer_destination', 'scoped_transfer_destination.id', '=', 'stock_transfers.destination_warehouse_id')
                ->leftJoin('warehouses as scoped_transfer_platform', fn ($join) => $join->whereRaw("scoped_transfer_platform.id = CASE WHEN scoped_transfer_destination.location_type = 'marketplace_fulfilment' THEN scoped_transfer_destination.id WHEN scoped_transfer_source.location_type = 'marketplace_fulfilment' THEN scoped_transfer_source.id ELSE NULL END"))
                ->whereColumn('scoped_transfer_items.stock_transfer_id', 'stock_transfers.id')
                ->whereNotExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                    $assignment, $employeeId, 'scoped_transfer_products.id', 'scoped_transfer_products.brand_id',
                    'scoped_transfer_products.category_id', 'scoped_transfer_products.condition',
                    'scoped_transfer_platform.marketplace_platform_id', 'stock_transfers.source_warehouse_id',
                ));
        });
    }

    public function applyMarketplaceRemovals(Builder $query, User $user): Builder
    {
        if (! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereNotExists(function (QueryBuilder $uncovered) use ($employeeId): void {
            $uncovered->selectRaw('1')
                ->from('marketplace_return_removal_items as scoped_removal_items')
                ->join('products as scoped_removal_products', 'scoped_removal_products.id', '=', 'scoped_removal_items.product_id')
                ->whereColumn('scoped_removal_items.marketplace_return_removal_id', 'marketplace_return_removals.id')
                ->whereNotExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                    $assignment,
                    $employeeId,
                    'scoped_removal_products.id',
                    'scoped_removal_products.brand_id',
                    'scoped_removal_products.category_id',
                    'scoped_removal_products.condition',
                    'marketplace_return_removals.marketplace_platform_id',
                    'marketplace_return_removals.source_warehouse_id',
                ));
        });
    }

    /** Scope both damaged queue branches, each of which joins products as product. */
    public function applyDamagedItems(QueryBuilder $query, User $user, string $productColumn, ?string $platformColumn, string $warehouseColumn): QueryBuilder
    {
        if (! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
            $assignment,
            $employeeId,
            $productColumn,
            'product.brand_id',
            'product.category_id',
            'product.condition',
            $platformColumn,
            $warehouseColumn,
        ));
    }

    public function applyWarrantyCases(Builder $query, User $user): Builder
    {
        if (! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereExists(function (QueryBuilder $product) use ($employeeId): void {
            $product->selectRaw('1')
                ->from('products as scoped_case_products')
                ->whereColumn('scoped_case_products.id', 'warranty_repairs.product_id')
                ->whereExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                    $assignment,
                    $employeeId,
                    'scoped_case_products.id',
                    'scoped_case_products.brand_id',
                    'scoped_case_products.category_id',
                    'scoped_case_products.condition',
                    'warranty_repairs.marketplace_platform_id',
                    'warranty_repairs.warehouse_id',
                ));
        });
    }

    /** Product-line QC visibility only; never grants whole-order or technician execution access. */
    public function applyQcResponsibility(Builder $query, User $user): Builder
    {
        $employeeId = $user->employee?->status ? $user->employee->id : null;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereExists(function (QueryBuilder $product) use ($employeeId): void {
            $product->selectRaw('1')->from('qc_devices as scoped_qc_device')
                ->join('products as scoped_qc_product', 'scoped_qc_product.id', '=', 'scoped_qc_device.product_id')
                ->leftJoin('orders as scoped_qc_order', 'scoped_qc_order.id', '=', 'qc_inspections.order_id')
                ->join('warehouses as scoped_qc_warehouse', 'scoped_qc_warehouse.id', '=', 'qc_inspections.warehouse_id')
                ->whereColumn('scoped_qc_device.id', 'qc_inspections.device_id')
                ->where(function (QueryBuilder $context) use ($employeeId): void {
                    foreach (['scoped_qc_order.marketplace_platform_id' => true, 'scoped_qc_warehouse.marketplace_platform_id' => false] as $platform => $hasOrder) {
                        $context->orWhere(function (QueryBuilder $branch) use ($employeeId, $platform, $hasOrder): void {
                            $hasOrder ? $branch->whereNotNull('scoped_qc_order.id') : $branch->whereNull('scoped_qc_order.id');
                            $branch->whereExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                                $assignment, $employeeId, 'scoped_qc_product.id', 'scoped_qc_product.brand_id',
                                'scoped_qc_product.category_id', 'scoped_qc_product.condition', $platform, 'qc_inspections.warehouse_id',
                            ));
                        });
                    }
                });
        });
    }

    public function applySafetClaims(Builder $query, User $user, bool $forceResponsibility = false): Builder
    {
        if (! $forceResponsibility && ! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereExists(function (QueryBuilder $product) use ($employeeId): void {
            $product->selectRaw('1')
                ->from('products as scoped_claim_products')
                ->join('damaged_stock_events as scoped_claim_damage', 'scoped_claim_damage.id', '=', 'safet_claims.damaged_stock_event_id')
                ->whereColumn('scoped_claim_products.id', 'safet_claims.product_id')
                ->whereExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                    $assignment,
                    $employeeId,
                    'scoped_claim_products.id',
                    'scoped_claim_products.brand_id',
                    'scoped_claim_products.category_id',
                    'scoped_claim_products.condition',
                    'safet_claims.marketplace_platform_id',
                    'scoped_claim_damage.warehouse_id',
                ));
        });
    }

    public function applyComplaintCases(Builder $query, User $user): Builder
    {
        if (! $this->requiresScope($user)) {
            return $query;
        }

        $employeeId = $user->employee?->id;
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereExists(function (QueryBuilder $order) use ($employeeId): void {
            $order->selectRaw('1')
                ->from('orders as scoped_case_orders')
                ->whereColumn('scoped_case_orders.id', 'complaints.order_id')
                ->whereExists(function (QueryBuilder $product) use ($employeeId): void {
                    $product->selectRaw('1')
                        ->from('products as scoped_case_products')
                        ->whereColumn('scoped_case_products.id', 'complaints.product_id')
                        ->whereExists(fn (QueryBuilder $assignment) => $this->matchingAssignmentByColumns(
                            $assignment,
                            $employeeId,
                            'scoped_case_products.id',
                            'scoped_case_products.brand_id',
                            'scoped_case_products.category_id',
                            'scoped_case_products.condition',
                            'complaints.marketplace_platform_id',
                            'scoped_case_orders.warehouse_id',
                        ));
                });
        });
    }

    private function matchingAssignmentByColumns(QueryBuilder $query, int $employeeId, string $productColumn, string $brandColumn, string $categoryColumn, string $conditionColumn, ?string $platformColumn, string $warehouseColumn): QueryBuilder
    {
        $query->selectRaw('1')
            ->from('responsibility_assignments as order_ra')
            ->where('order_ra.employee_id', $employeeId)
            ->where('order_ra.status', ResponsibilityAssignmentStatus::Active->value)
            ->whereNull('order_ra.ended_at')
            ->where('order_ra.effective_at', '<=', now())
            ->where(function (QueryBuilder $platform) use ($platformColumn): void {
                $platform->whereNotExists(function (QueryBuilder $scope): void {
                    $scope->selectRaw('1')->from('responsibility_assignment_platforms as order_platform_scope')
                        ->whereColumn('order_platform_scope.assignment_id', 'order_ra.id');
                });
                if ($platformColumn !== null) {
                    $platform->orWhereExists(function (QueryBuilder $scope) use ($platformColumn): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_platforms as order_platform_match')
                            ->whereColumn('order_platform_match.assignment_id', 'order_ra.id')
                            ->whereColumn('order_platform_match.marketplace_platform_id', $platformColumn);
                    });
                }
            })
            ->where(function (QueryBuilder $condition) use ($conditionColumn): void {
                $condition->whereNotExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_conditions as order_condition_none')
                    ->whereColumn('order_condition_none.assignment_id', 'order_ra.id'))
                    ->orWhereExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_conditions as order_condition_match')
                        ->whereColumn('order_condition_match.assignment_id', 'order_ra.id')
                        ->whereColumn('order_condition_match.product_condition', $conditionColumn));
            })
            ->where(function (QueryBuilder $product) use ($productColumn, $brandColumn, $categoryColumn, $conditionColumn, $warehouseColumn): void {
                $product->whereExists(function (QueryBuilder $scope) use ($productColumn): void {
                    $scope->selectRaw('1')->from('responsibility_assignment_products as order_product_scope')
                        ->whereColumn('order_product_scope.assignment_id', 'order_ra.id')
                        ->whereColumn('order_product_scope.product_id', $productColumn);
                })->orWhere(function (QueryBuilder $dimensions) use ($brandColumn, $categoryColumn, $conditionColumn): void {
                    $this->matchingDimensions($dimensions, $brandColumn, $categoryColumn, $conditionColumn);
                })->orWhereExists(function (QueryBuilder $scope) use ($productColumn, $warehouseColumn): void {
                    $scope->selectRaw('1')->from('inventory_responsibility_quantities as order_quantity_scope')
                        ->join('product_inventories as order_quantity_inventory', 'order_quantity_inventory.id', '=', 'order_quantity_scope.product_inventory_id')
                        ->whereColumn('order_quantity_scope.assignment_id', 'order_ra.id')
                        ->whereColumn('order_quantity_inventory.product_id', $productColumn)
                        ->whereColumn('order_quantity_inventory.warehouse_id', $warehouseColumn);
                })->orWhereExists(function (QueryBuilder $scope) use ($warehouseColumn): void {
                    $scope->selectRaw('1')->from('responsibility_assignment_warehouses as order_warehouse_scope')
                        ->whereColumn('order_warehouse_scope.assignment_id', 'order_ra.id')
                        ->whereColumn('order_warehouse_scope.warehouse_id', $warehouseColumn);
                })->orWhere(function (QueryBuilder $platformOnly): void {
                    $platformOnly->whereExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_platforms as order_platform_only')
                            ->whereColumn('order_platform_only.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_products as order_no_product')
                            ->whereColumn('order_no_product.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_brands as order_no_brand')
                            ->whereColumn('order_no_brand.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_categories as order_no_category')
                            ->whereColumn('order_no_category.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_conditions as order_no_condition')
                            ->whereColumn('order_no_condition.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('inventory_responsibility_quantities as order_no_quantity')
                            ->whereColumn('order_no_quantity.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_warehouses as order_no_warehouse')
                            ->whereColumn('order_no_warehouse.assignment_id', 'order_ra.id');
                    });
                });
            });

        $this->matchingRequiredScopes($query, $productColumn, $brandColumn, $categoryColumn, $warehouseColumn, warehouseIsColumn: true);

        return $query;
    }

    private function matchingAssignment(QueryBuilder $query, int $employeeId, string $productColumn, string $brandColumn, string $categoryColumn, string $conditionColumn, string|int|null $platformId, int $warehouseId, bool $receiving = false): QueryBuilder
    {
        $query->selectRaw('1')
            ->from('responsibility_assignments as order_ra')
            ->where('order_ra.employee_id', $employeeId)
            ->where('order_ra.status', ResponsibilityAssignmentStatus::Active->value)
            ->whereNull('order_ra.ended_at')
            ->where('order_ra.effective_at', '<=', now())
            ->when(! $receiving, function (QueryBuilder $query) use ($platformId): void {
                $query->where(function (QueryBuilder $platform) use ($platformId): void {
                    $platform->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_platforms as order_platform_scope')
                            ->whereColumn('order_platform_scope.assignment_id', 'order_ra.id');
                    });

                    if ($platformId !== null) {
                        $platform->orWhereExists(function (QueryBuilder $scope) use ($platformId): void {
                            $scope->selectRaw('1')->from('responsibility_assignment_platforms as order_platform_match')
                                ->whereColumn('order_platform_match.assignment_id', 'order_ra.id')
                                ->where('order_platform_match.marketplace_platform_id', $platformId);
                        });
                    }
                });
            })
            ->where(function (QueryBuilder $condition) use ($conditionColumn): void {
                $condition->whereNotExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_conditions as order_condition_none')
                    ->whereColumn('order_condition_none.assignment_id', 'order_ra.id'))
                    ->orWhereExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_conditions as order_condition_match')
                        ->whereColumn('order_condition_match.assignment_id', 'order_ra.id')
                        ->whereColumn('order_condition_match.product_condition', $conditionColumn));
            })
            ->where(function (QueryBuilder $product) use ($productColumn, $brandColumn, $categoryColumn, $conditionColumn, $warehouseId, $receiving): void {
                $product->whereExists(function (QueryBuilder $scope) use ($productColumn): void {
                    $scope->selectRaw('1')->from('responsibility_assignment_products as order_product_scope')
                        ->whereColumn('order_product_scope.assignment_id', 'order_ra.id')
                        ->whereColumn('order_product_scope.product_id', $productColumn);
                })->orWhere(function (QueryBuilder $dimensions) use ($brandColumn, $categoryColumn, $conditionColumn): void {
                    $this->matchingDimensions($dimensions, $brandColumn, $categoryColumn, $conditionColumn);
                })->orWhereExists(function (QueryBuilder $scope) use ($productColumn, $warehouseId): void {
                    $scope->selectRaw('1')->from('inventory_responsibility_quantities as order_quantity_scope')
                        ->join('product_inventories as order_quantity_inventory', 'order_quantity_inventory.id', '=', 'order_quantity_scope.product_inventory_id')
                        ->whereColumn('order_quantity_scope.assignment_id', 'order_ra.id')
                        ->whereColumn('order_quantity_inventory.product_id', $productColumn)
                        ->where('order_quantity_inventory.warehouse_id', $warehouseId);
                })->orWhereExists(function (QueryBuilder $scope) use ($warehouseId): void {
                    $scope->selectRaw('1')->from('responsibility_assignment_warehouses as order_warehouse_scope')
                        ->whereColumn('order_warehouse_scope.assignment_id', 'order_ra.id')
                        ->where('order_warehouse_scope.warehouse_id', $warehouseId);
                })->orWhere(function (QueryBuilder $platformOnly) use ($receiving): void {
                    if ($receiving) {
                        $platformOnly->whereRaw('1 = 0');

                        return;
                    }

                    $platformOnly->whereExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_platforms as order_platform_only')
                            ->whereColumn('order_platform_only.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_products as order_no_product')
                            ->whereColumn('order_no_product.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_brands as order_no_brand')
                            ->whereColumn('order_no_brand.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_categories as order_no_category')
                            ->whereColumn('order_no_category.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_conditions as order_no_condition')
                            ->whereColumn('order_no_condition.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('inventory_responsibility_quantities as order_no_quantity')
                            ->whereColumn('order_no_quantity.assignment_id', 'order_ra.id');
                    })->whereNotExists(function (QueryBuilder $scope): void {
                        $scope->selectRaw('1')->from('responsibility_assignment_warehouses as order_no_warehouse')
                            ->whereColumn('order_no_warehouse.assignment_id', 'order_ra.id');
                    });
                });
            });

        $this->matchingRequiredScopes($query, $productColumn, $brandColumn, $categoryColumn, $warehouseId, warehouseIsColumn: false);

        return $query;
    }

    private function matchingDimensions(QueryBuilder $query, string $brandColumn, string $categoryColumn, string $conditionColumn): void
    {
        $query->whereNotExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
            ->from('responsibility_assignment_warehouses as order_dimension_warehouse')
            ->whereColumn('order_dimension_warehouse.assignment_id', 'order_ra.id'))
            ->where(function (QueryBuilder $present): void {
                $present->whereExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_brands as order_brand_present')
                    ->whereColumn('order_brand_present.assignment_id', 'order_ra.id'))
                    ->orWhereExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_categories as order_category_present')
                        ->whereColumn('order_category_present.assignment_id', 'order_ra.id'))
                    ->orWhereExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_conditions as order_condition_present')
                        ->whereColumn('order_condition_present.assignment_id', 'order_ra.id'));
            })->where(function (QueryBuilder $brand) use ($brandColumn): void {
                $brand->whereNotExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_brands as order_brand_none')
                    ->whereColumn('order_brand_none.assignment_id', 'order_ra.id'))
                    ->orWhereExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_brands as order_brand_match')
                        ->whereColumn('order_brand_match.assignment_id', 'order_ra.id')
                        ->whereColumn('order_brand_match.product_brand_id', $brandColumn));
            })->where(function (QueryBuilder $category) use ($categoryColumn): void {
                $category->whereNotExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_categories as order_category_none')
                    ->whereColumn('order_category_none.assignment_id', 'order_ra.id'))
                    ->orWhereExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_categories as order_category_match')
                        ->whereColumn('order_category_match.assignment_id', 'order_ra.id')
                        ->whereColumn('order_category_match.product_category_id', $categoryColumn));
            })->where(function (QueryBuilder $condition) use ($conditionColumn): void {
                $condition->whereNotExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                    ->from('responsibility_assignment_conditions as order_dimension_condition_none')
                    ->whereColumn('order_dimension_condition_none.assignment_id', 'order_ra.id'))
                    ->orWhereExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')
                        ->from('responsibility_assignment_conditions as order_dimension_condition_match')
                        ->whereColumn('order_dimension_condition_match.assignment_id', 'order_ra.id')
                        ->whereColumn('order_dimension_condition_match.product_condition', $conditionColumn));
            });
    }

    private function matchingRequiredScopes(QueryBuilder $query, string $productColumn, string $brandColumn, string $categoryColumn, string|int $warehouse, bool $warehouseIsColumn): void
    {
        foreach ([
            'products' => ['product_id', $productColumn],
            'brands' => ['product_brand_id', $brandColumn],
            'categories' => ['product_category_id', $categoryColumn],
            'warehouses' => ['warehouse_id', $warehouse],
        ] as $dimension => [$scopeColumn, $value]) {
            $table = 'responsibility_assignment_'.$dimension;
            $alias = 'order_required_'.$dimension;
            $query->where(function (QueryBuilder $required) use ($table, $alias, $scopeColumn, $value, $dimension, $warehouseIsColumn): void {
                $required->whereNotExists(fn (QueryBuilder $scope) => $scope->selectRaw('1')->from($table.' as '.$alias.'_none')
                    ->whereColumn($alias.'_none.assignment_id', 'order_ra.id'))
                    ->orWhereExists(function (QueryBuilder $scope) use ($table, $alias, $scopeColumn, $value, $dimension, $warehouseIsColumn): void {
                        $scope->selectRaw('1')->from($table.' as '.$alias.'_match')
                            ->whereColumn($alias.'_match.assignment_id', 'order_ra.id');
                        if ($dimension === 'warehouses' && ! $warehouseIsColumn) {
                            $scope->where($alias.'_match.'.$scopeColumn, $value);
                        } else {
                            $scope->whereColumn($alias.'_match.'.$scopeColumn, $value);
                        }
                    });
            });
        }
    }
}
