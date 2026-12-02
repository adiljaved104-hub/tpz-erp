<?php

namespace App\Services\Orders;

use App\Models\Employee;
use App\Models\MarketplacePlatform;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\User;
use App\Services\Qc\RenewedQcDispatchService;
use App\Services\Search\SearchQuery;
use Illuminate\Database\Eloquent\Builder;

/** Presentation queries only; callers supply the authorized, channel-specific base. */
class SalesOrderQueryService
{
    public function search(Builder $query, string $search): Builder
    {
        foreach (SearchQuery::tokens($search) as $token) {
            $query->where(fn (Builder $match) => $match
                ->where(fn ($q) => SearchQuery::matchModel($q, ['orders.reference', 'orders.external_order_number'], $token))
                ->orWhereHas('items', fn ($q) => SearchQuery::matchModel($q, ['sku', 'product_name', 'brand_name'], $token))
                ->orWhereHas('items.product', fn ($q) => SearchQuery::matchModel($q, ['products.sku', 'products.name', 'products.model', 'products.condition'], $token))
                ->orWhereHas('items.product.brandRelation', fn ($q) => SearchQuery::matchModel($q, ['name'], $token))
                ->orWhereHas('platform', fn ($q) => SearchQuery::matchModel($q, ['name', 'code'], $token))
                ->orWhereHas('handledBy', fn ($q) => SearchQuery::matchModel($q, ['name', 'employee_id'], $token)));
        }

        return $query;
    }

    public function filters(Builder $query, User $user, array $filters): Builder
    {
        foreach (['platform' => 'marketplace_platform_id', 'handler' => 'handled_by_employee_id'] as $key => $column) {
            if (filled($filters[$key] ?? null)) {
                if ($key === 'platform' && $filters[$key] === 'manual') {
                    $query->whereNull('orders.'.$column);
                } else {
                    $query->where('orders.'.$column, (int) $filters[$key]);
                }
            }
        }
        if (filled($filters['brand'] ?? null)) {
            $query->whereHas('items.product', fn ($q) => $q->where('brand_id', (int) $filters['brand']));
        }
        if (filled($filters['condition'] ?? null)) {
            $query->whereHas('items.product', fn ($q) => $q->where('condition', $filters['condition']));
        }
        if (filled($filters['qc'] ?? null)) {
            $status = $filters['qc'];
            $ids = [];
            // Evaluate the same verified display policy BEFORE pagination. Chunking
            // avoids a query limit silently excluding authorized matches.
            if (array_key_exists($status, RenewedQcDispatchService::presentationLabels())) {
                (clone $query)->select('orders.*')->reorder()->chunkById(100, function ($orders) use (&$ids, $status, $user): void {
                    foreach ($orders as $order) {
                        if (app(RenewedQcDispatchService::class)->presentation($order, $user)['status'] === $status) {
                            $ids[] = $order->id;
                        }
                    }
                }, 'orders.id', 'id');
            }
            $query->whereIn('orders.id', $ids);
        }

        return $query;
    }

    public function options(User $user): array
    {
        $base = app(OrderReadService::class)->standardOrders($user);
        $ids = (clone $base)->select('orders.id');
        $platforms = MarketplacePlatform::query()->whereIn('id', (clone $base)->select('marketplace_platform_id'))->orderBy('name')->pluck('name', 'id')->all();
        if ((clone $base)->whereNull('marketplace_platform_id')->exists()) {
            $platforms = ['manual' => 'Manual / No Platform'] + $platforms;
        }

        return ['platform' => $platforms,
            'handler' => Employee::query()->whereIn('id', (clone $base)->select('handled_by_employee_id'))->orderBy('name')->pluck('name', 'id')->all(),
            'brand' => ProductBrand::query()->whereHas('products', fn ($q) => $q->whereIn('id', OrderItem::query()->whereIn('order_id', $ids)->select('product_id')))->orderBy('name')->pluck('name', 'id')->all(),
            'condition' => Product::query()->whereIn('id', OrderItem::query()->whereIn('order_id', $ids)->select('product_id'))->distinct()->pluck('condition')->filter()->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all(),
            'qc' => RenewedQcDispatchService::presentationLabels()];
    }
}
