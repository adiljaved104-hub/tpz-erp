<?php

namespace App\Actions\Orders;

use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderService;

class ReserveDraftOrder
{
    public function __construct(private readonly OrderService $orders) {}

    /** @param  array<int, array<int, int>>|null  $stockSources */
    public function handle(Order $order, User $actor, ?array $stockSources = null): Order
    {
        return $this->orders->reserveDraft($order, $actor, $stockSources, authorizeExactSources: $stockSources !== null);
    }
}
