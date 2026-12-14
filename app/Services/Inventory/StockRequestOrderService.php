<?php

namespace App\Services\Inventory;

use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\StockRequestSourceStatus;
use App\Enums\StockRequestStatus;
use App\Models\ActivityLog;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\ProductInventory;
use App\Models\StockRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Orders\ExternalOrderIdentityService;
use App\Services\Orders\OrderResponsibilityScopeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Order identity and linkage only. This service never posts inventory. */
class StockRequestOrderService
{
    public function identity(int $platformId, string $number): string
    {
        return app(ExternalOrderIdentityService::class)->hash($platformId, $number);
    }

    public function assertOpen(Order $order): void
    {
        if ($order->status !== OrderStatus::Draft || $order->items()->whereHas('reservations')->exists()) {
            throw ValidationException::withMessages(['order_id' => 'Select an unreserved draft Sales Order. Cancelled, reserved and shipped orders cannot request more stock.']);
        }
    }

    public function outstandingItems(User $actor, Order $order): array
    {
        app(OrderAuthorization::class)->authorize($actor, OrderPermission::View, $order);
        $this->assertOpen($order);

        return $order->items()->get()->groupBy('product_id')->map(function ($lines, $productId) use ($actor, $order): array {
            $inventory = ProductInventory::query()->where('product_id', $productId)->where('warehouse_id', $order->warehouse_id)->firstOrFail();
            abort_unless(app(StockRequestService::class)->requestableInventory($actor, $inventory->id) !== null, 403);

            return ['product_inventory_id' => $inventory->id, 'quantity' => (int) $lines->sum('ordered_quantity')];
        })->values()->all();
    }

    public function matches(StockRequest $request, Order $order): bool
    {
        if ($request->marketplace_identity_hash !== null
            && ($order->web_sales_channel !== null || $order->marketplace_platform_id === null
                || $request->marketplace_identity_hash !== app(ExternalOrderIdentityService::class)->hash($order->marketplace_platform_id, $order->external_order_number))) {
            return false;
        }
        $expected = $request->items()->with('inventory')->get()->mapWithKeys(fn ($item) => [
            $item->inventory->product_id.':'.$item->inventory->warehouse_id => (int) $item->quantity,
        ])->sortKeys()->all();
        $actual = $order->items()->get()->groupBy('product_id')->mapWithKeys(fn ($lines, $id) => [
            $id.':'.$order->warehouse_id => (int) $lines->sum('ordered_quantity'),
        ])->sortKeys()->all();

        return $expected !== [] && $expected === $actual;
    }

    /** Check both commit directions when an order races request submission. */
    public function reconcileRequest(int $requestId): void
    {
        $request = StockRequest::query()->findOrFail($requestId);
        if ($request->marketplace_identity_hash === null || $request->order_id !== null) {
            return;
        }
        $ids = Order::query()->where('marketplace_platform_id', $request->marketplace_platform_id)
            ->whereRaw('LOWER(TRIM(external_order_number)) = ?', [mb_strtolower(trim($request->marketplace_order_number))])->pluck('id');
        foreach ($ids as $id) {
            $this->reconcile((int) $id);
        }
    }

    public function reconcile(int $orderId): void
    {
        DB::transaction(function () use ($orderId): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            if ($order->marketplace_platform_id === null || blank($order->external_order_number) || $order->web_sales_channel !== null) {
                return;
            }
            $hash = $this->identity($order->marketplace_platform_id, $order->external_order_number);
            $requests = StockRequest::query()->where('marketplace_identity_hash', $hash)->orderBy('id')->lockForUpdate()->get();
            foreach ($requests as $request) {
                if ($request->order_id !== null || app(StockRequestService::class)->isClosed($request)) {
                    continue;
                }
                $requester = $request->requester?->user;
                // References alone never authorize linking another employee's order.
                if (! $requester instanceof User || ! $request->requester->status
                    || ($order->handled_by_employee_id !== $request->requested_by_employee_id && $order->created_by_user_id !== $requester->id)
                    || ! app(OrderResponsibilityScopeService::class)->canAccessOrder($requester, $order)
                    || ! app(OrderAuthorization::class)->allows($requester, OrderPermission::View, $order)
                    || ! $this->matches($request, $order)) {
                    $this->flagForReview($request, $order, 'Requester, responsibility or product quantities do not match.');

                    continue;
                }
                // Reject ambiguous legacy references; never choose an arbitrary order.
                $candidates = Order::query()->where('marketplace_platform_id', $order->marketplace_platform_id)
                    ->whereRaw('LOWER(TRIM(external_order_number)) = ?', [mb_strtolower(trim($order->external_order_number))])
                    ->orderBy('id')->lockForUpdate()->pluck('id')->count();
                if ($candidates !== 1) {
                    $this->flagForReview($request, $order, 'Multiple legacy Sales Orders share this marketplace reference.');

                    continue;
                }
                $request->forceFill(['order_id' => $order->id])->save();
                app(ActivityLogger::class)->log('stock_request.order_linked', $order->createdBy, $request, [
                    'order_id' => $order->id, 'marketplace_reference_recorded' => true,
                    'inventory_unchanged' => true,
                ]);
            }
        }, 5);
    }

    private function flagForReview(StockRequest $request, Order $order, string $reason): void
    {
        if (! ActivityLog::query()->where('subject_type', $request->getMorphClass())->where('subject_id', $request->id)
            ->where('event', 'stock_request.order_link_review_required')->where('properties->order_id', $order->id)->exists()) {
            app(ActivityLogger::class)->log('stock_request.order_link_review_required', $order->createdBy, $request, [
                'order_id' => $order->id, 'reason' => $reason, 'inventory_unchanged' => true,
            ]);
        }
    }

    public function assertPreOrderCanTransfer(StockRequest $request): void
    {
        $platform = MarketplacePlatform::query()->lockForUpdate()->findOrFail($request->marketplace_platform_id);
        // Authorization reads may already have opened a REPEATABLE READ
        // snapshot. Use a current locking read after taking the platform lock.
        if (! $platform->status || $request->order_id !== null || Order::query()
            ->where('marketplace_platform_id', $platform->id)
            ->whereRaw('LOWER(TRIM(external_order_number)) = ?', [mb_strtolower(trim($request->marketplace_order_number))])
            ->lockForUpdate()->first(['id']) !== null) {
            throw ValidationException::withMessages(['execution' => 'This marketplace reference already has a Sales Order or is inactive. Further pre-order transfers are blocked; Owner review is required.']);
        }
        if ($request->status !== StockRequestStatus::Approved) {
            throw ValidationException::withMessages(['execution' => 'Every product and source must be fully approved before a marketplace order transfer.']);
        }
        foreach ($request->items()->with('sourceLines')->get() as $item) {
            if ($item->sourceLines->isEmpty() || (int) $item->sourceLines->sum('approved_quantity') !== $item->quantity
                || $item->sourceLines->contains(fn ($line) => $line->status !== StockRequestSourceStatus::Approved
                    || (int) $line->approved_quantity !== (int) $line->proposed_quantity)) {
                throw ValidationException::withMessages(['execution' => 'Every product and source must have its complete approved quantity.']);
            }
        }
    }
}
