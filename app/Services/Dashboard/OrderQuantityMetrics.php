<?php

namespace App\Services\Dashboard;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** Read-only aggregates; callers must supply their authorized, filtered orders query. */
final class OrderQuantityMetrics
{
    public function rows(Builder $authorized, bool $details = false, bool $includeAmount = false): QueryBuilder
    {
        $scope = clone $authorized;
        $scope->getQuery()->limit = null;
        $scope->getQuery()->offset = null;
        $ids = $scope->reorder()->toBase()->select('orders.id')->distinct();
        $lines = DB::table('order_items')->whereIn('order_id', clone $ids)
            ->select('order_id')->selectRaw('SUM(ordered_quantity) AS units')->groupBy('order_id');
        $orders = DB::table('orders')->whereIn('orders.id', clone $ids)
            ->leftJoinSub($lines, 'metric_lines', 'metric_lines.order_id', '=', 'orders.id')
            ->select(['orders.id', 'orders.status', 'orders.order_date', 'orders.delivered_at',
                'orders.marketplace_platform_id', 'orders.web_sales_channel'])
            ->selectRaw('COALESCE(metric_lines.units, 0) AS ordered_units');
        if ($includeAmount) {
            $orders->addSelect('orders.grand_total');
        }
        if (! $details) {
            return $orders;
        }

        // The normal Mark Shipped path snapshots every fulfilled line here,
        // including supplier-direct lines. Do not add the supplier delivery
        // ledger/events: those describe the same units before shipment.
        $fulfilled = DB::table('order_fulfillments')
            ->join('order_fulfillment_items', 'order_fulfillment_items.order_fulfillment_id', '=', 'order_fulfillments.id')
            ->whereIn('order_fulfillments.order_id', clone $ids)->select('order_fulfillments.order_id')
            ->selectRaw('SUM(order_fulfillment_items.quantity) AS units')->groupBy('order_fulfillments.order_id');
        $returns = DB::table('customer_returns')
            ->leftJoin('customer_return_items', 'customer_return_items.customer_return_id', '=', 'customer_returns.id')
            ->whereIn('customer_returns.order_id', clone $ids)->select('customer_returns.order_id')
            ->selectRaw("COUNT(DISTINCT customer_returns.id) AS records, SUM(CASE WHEN customer_returns.status <> 'cancelled' THEN customer_return_items.return_quantity ELSE 0 END) AS units")
            ->groupBy('customer_returns.order_id');

        return $orders->leftJoinSub($fulfilled, 'metric_fulfilled', 'metric_fulfilled.order_id', '=', 'orders.id')
            ->leftJoinSub($returns, 'metric_returns', 'metric_returns.order_id', '=', 'orders.id')
            ->selectRaw('COALESCE(metric_fulfilled.units, 0) AS fulfilled_units, COALESCE(metric_returns.records, 0) AS return_records, COALESCE(metric_returns.units, 0) AS returned_units');
    }

    public function totals(Builder $authorized): array
    {
        $row = DB::query()->fromSub($this->rows($authorized), 'metric_orders')
            ->selectRaw('COUNT(DISTINCT id) AS records, COALESCE(SUM(ordered_units), 0) AS units')->first();

        return ['records' => (int) $row->records, 'units' => (int) $row->units];
    }

    public function summary(Builder $authorized): array
    {
        $conditions = [
            'total' => ['1 = 1', 'ordered_units'],
            'fulfilled' => ["status = 'fulfilled'", 'fulfilled_units'],
            'cancelled' => ["status = 'cancelled'", 'ordered_units'],
            'pending' => ["status NOT IN ('fulfilled', 'cancelled')", 'ordered_units'],
            'shipped' => ["status = 'fulfilled' AND delivered_at IS NULL", 'fulfilled_units'],
            'delivered' => ["status <> 'cancelled' AND delivered_at IS NOT NULL", 'fulfilled_units'],
            'returns' => ['return_records > 0', 'returned_units'],
        ];
        $sql = [];
        foreach ($conditions as $key => [$condition, $units]) {
            $sql[] = "COUNT(DISTINCT CASE WHEN {$condition} THEN id END) AS {$key}_records";
            $sql[] = "COALESCE(SUM(CASE WHEN {$condition} THEN {$units} ELSE 0 END), 0) AS {$key}_units";
        }
        $row = DB::query()->fromSub($this->rows($authorized, true), 'metric_orders')->selectRaw(implode(', ', $sql))->first();
        $summary = [];
        foreach ($conditions as $key => $_) {
            $summary[$key] = ['records' => (int) $row->{$key.'_records'}, 'units' => (int) $row->{$key.'_units'}];
        }

        return $summary;
    }
}
