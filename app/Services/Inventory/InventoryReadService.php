<?php

namespace App\Services\Inventory;

use App\Enums\InventoryPermission;
use App\Models\InventoryReservation;
use App\Models\ProductInventory;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferReservation;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use App\Services\Responsibilities\WarehouseStockActionScopeService;
use App\Services\StockTransfers\StockTransferResponsibilityScopeService;
use Illuminate\Database\Eloquent\Builder;

class InventoryReadService
{
    public function __construct(
        private readonly InventoryAuthorization $authorization,
        private readonly ResponsibilityProductScopeService $responsibilities,
        private readonly WarehouseStockActionScopeService $warehouseActions,
    ) {}

    public function inventories(User $user): Builder
    {
        $query = $this->inventoryQuery($user);
        $this->responsibilities->applyInventories($query->getQuery(), 'product_inventories', $user);

        return $query;
    }

    /**
     * Stock Adjustment grid visibility preserves operational responsibilities
     * and adds only active, view-enabled adjustment grants when the actor also
     * has the separate inventory.adjust_stock permission.
     */
    public function adjustmentGridInventories(User $user): Builder
    {
        $query = $this->inventoryQuery($user);

        if (! $this->authorization->allows($user, InventoryPermission::AdjustStock)) {
            $this->responsibilities->applyInventories($query->getQuery(), 'product_inventories', $user);

            return app(InventoryAdjustmentScopeService::class)->project($user, $query);
        }

        $query->where(function (Builder $visible) use ($user): void {
            $visible->whereIn('product_inventories.id', $this->responsibilities->inventoryIds($user));
            $visible->orWhereIn('product_inventories.id', $this->warehouseActions->adjustmentInventoryIds($user));
        });

        return app(InventoryAdjustmentScopeService::class)->project($user, $query);
    }

    private function inventoryQuery(User $user): Builder
    {
        $fields = ['id', 'product_id', 'warehouse_id', 'available_quantity', 'reserved_quantity', 'damaged_quantity', 'created_at', 'updated_at'];

        if ($this->authorization->allows($user, InventoryPermission::ViewFinancials)) {
            $fields[] = 'average_cost';
        }

        return ProductInventory::query()->select($fields)->with(['product:id,sku,name,status', 'warehouse:id,name,code,status']);
    }

    public function reservations(User $user): Builder
    {
        $this->authorization->authorize($user, InventoryPermission::View);
        $query = InventoryReservation::query();
        if (! $this->responsibilities->requiresScope($user)) {
            return $query;
        }

        return $query->whereIn('product_inventory_id', $this->responsibilities->inventoryIds($user))
            ->where(function (Builder $context) use ($user): void {
                $context->whereHas('orderItem.order', fn (Builder $orders) => app(OrderResponsibilityScopeService::class)->applyOrders($orders, $user))
                    ->orWhereHas('upgradeSelection.orderItem.order', fn (Builder $orders) => app(OrderResponsibilityScopeService::class)->applyOrders($orders, $user))
                    ->orWhereIn('id', StockTransferReservation::query()->select('inventory_reservation_id')
                        ->whereIn('stock_transfer_id', app(StockTransferResponsibilityScopeService::class)->apply(StockTransfer::query(), $user)->select('stock_transfers.id')))
                    ->orWhere(fn (Builder $manual) => $manual->whereNull('order_item_id')->whereNull('order_item_upgrade_selection_id')
                        ->whereNotIn('id', StockTransferReservation::query()->select('inventory_reservation_id')));
            });
    }

    /**
     * Sales workspace holds: standard sales orders and proven independent
     * manual reservations, within the existing current-responsibility scope.
     */
    public function salesReservations(User $user): Builder
    {
        return $this->reservations($user)
            ->whereNull('sales_reservation_id')
            ->where(function (Builder $query): void {
                $query->whereHas('orderItem.order', fn ($order) => $order->whereNull('web_sales_channel'))
                    ->orWhere(function (Builder $manual): void {
                        $manual->whereNull('order_item_id')->whereNull('order_item_upgrade_selection_id')
                            ->whereNull('upgrade_recipe_line_id')
                            ->where('reservation_key', 'like', ManualStockReservationService::KEY_PREFIX.'%')
                            ->whereNotIn('id', StockTransferReservation::query()->select('inventory_reservation_id'));
                    });
            });
    }

    public function movements(User $user): Builder
    {
        $fields = [
            'id', 'reference', 'movement_group', 'product_inventory_id', 'product_id', 'warehouse_id',
            'movement_type', 'quantity', 'available_delta', 'reserved_delta', 'damaged_delta',
            'available_before', 'available_after', 'reserved_before', 'reserved_after',
            'damaged_before', 'damaged_after', 'source_type', 'source_id', 'reason',
            'actor_user_id', 'occurred_at', 'created_at',
        ];

        if ($this->authorization->allows($user, InventoryPermission::ViewFinancials)) {
            array_push($fields, 'unit_cost', 'average_cost_before', 'average_cost_after');
        }

        return StockMovement::query()->select($fields)
            ->whereIn('product_inventory_id', $this->responsibilities->inventoryIds($user))
            ->with(['product:id,sku,name,model', 'warehouse:id,name,code', 'actor:id,name,email']);
    }
}
