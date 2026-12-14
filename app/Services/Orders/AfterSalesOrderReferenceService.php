<?php

namespace App\Services\Orders;

use App\Enums\OrderPermission;
use App\Models\Order;
use App\Models\OrderFulfillmentItem;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\OrderAuthorization;
use Illuminate\Database\Eloquent\Builder;

/** Minimal order context for after-sales only; never grants normal Sales access. */
class AfterSalesOrderReferenceService extends OrderReferenceSearchService
{
    public function query(User $user): Builder
    {
        app(OrderAuthorization::class)->authorize($user, OrderPermission::View);
        $query = Order::query()->select([
            'id', 'reference', 'external_order_number', 'order_date', 'status',
            'warehouse_id', 'marketplace_platform_id',
        ]);

        return app(OrderResponsibilityScopeService::class)->applyAfterSalesOrders($query, $user);
    }

    public function items(Order $order, User $user): Builder
    {
        $products = app(OrderResponsibilityScopeService::class)->applyProducts(
            Product::query(), $user, $order->marketplace_platform_id, $order->warehouse_id,
        )->select('products.id');

        return $order->items()->getQuery()->whereIn('product_id', $products);
    }

    public function fulfillmentItems(Order $order, User $user): Builder
    {
        return OrderFulfillmentItem::query()
            ->whereIn('order_item_id', $this->items($order, $user)->select('order_items.id'));
    }
}
