<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Exceptions\InventoryInvariantException;
use App\Models\InventoryAdjustment;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderStatusEvent;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** An involuntary stock shortfall does not cancel or reopen an already confirmed sale. */
class OrderReservationShortfallService
{
    public function markForReview(InventoryReservation $reservation, InventoryAdjustment $adjustment, User $actor, int $releasedQuantity): void
    {
        if (DB::transactionLevel() < 1 || $releasedQuantity < 1) {
            throw new InventoryInvariantException('Order shortfall status requires the enclosing adjustment transaction.');
        }
        $orderId = $reservation->orderItem?->order_id;
        if ($orderId === null) {
            throw new InventoryInvariantException('The affected reservation has no linked Order.');
        }
        $order = Order::query()->lockForUpdate()->findOrFail($orderId);
        if (in_array($order->status, [OrderStatus::Fulfilled, OrderStatus::Cancelled], true) || $order->fulfillment()->exists()) {
            throw new InventoryInvariantException('A closed or fulfilled Order reservation cannot be released by a stock adjustment.');
        }
        if (! in_array($order->status, [OrderStatus::Reserved, OrderStatus::Processing, OrderStatus::Confirmed], true)) {
            return;
        }
        $from = $order->status;
        $reason = 'Reservation reduced by inventory adjustment '.$adjustment->reference.'. Review stock sourcing before reservation or shipment.';
        $context = ['inventory_adjustment_id' => $adjustment->id, 'inventory_reservation_id' => $reservation->id, 'released_quantity' => $releasedQuantity];
        $order->forceFill(['status' => OrderStatus::PendingReview, 'reserved_by_user_id' => null, 'reserved_at' => null])->save();
        OrderStatusEvent::query()->create([
            'order_id' => $order->id, 'from_status' => $from, 'to_status' => OrderStatus::PendingReview,
            'actor_user_id' => $actor->id, 'reason' => $reason, 'context' => $context, 'created_at' => now(),
        ]);
        app(ActivityLogger::class)->log('order.reservation_shortfall', $actor, $order, [
            ...$context, 'order_reference' => $order->reference, 'from_status' => $from->value,
            'to_status' => OrderStatus::PendingReview->value, 'reason_recorded' => true,
        ]);
    }
}
