<?php

namespace App\Services\Inventory;

use App\Contracts\InventoryPermissionResolver;
use App\Contracts\OrderPermissionResolver;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationStatus;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Boolean presentation only. Opening/confirming Release still uses fresh transactional authorization. */
class ReservationReleaseReadService
{
    public function __construct(
        private readonly OrderPermissionResolver $orders,
        private readonly InventoryPermissionResolver $inventories,
        private readonly OrderResponsibilityScopeService $orderScope,
        private readonly ResponsibilityProductScopeService $inventoryScope,
    ) {}

    /** @param Collection<int, Order> $orders @return array<int, bool> */
    public function decisions(User $actor, Collection $orders): array
    {
        $result = $orders->mapWithKeys(fn (Order $order): array => [$order->id => false])->all();
        if ($actor->employee?->status !== true || $orders->isEmpty()) {
            return $result;
        }

        // Bound every IN list. No result survives this call or crosses actors/requests.
        foreach ($orders->unique('id')->chunk(100) as $chunk) {
            $candidates = $this->orderScope->applyOrders(Order::query()->whereKey($chunk->pluck('id')), $actor)
                ->where('status', OrderStatus::Reserved)->whereNull('web_sales_channel')
                ->whereDoesntHave('fulfillment')->get();
            $candidates = $candidates->filter(fn (Order $order): bool =>
                $this->orders->allows($actor, OrderPermission::View, $order)
                && $this->orders->allows($actor, OrderPermission::Reserve, $order));
            if ($candidates->isEmpty()) {
                continue;
            }

            // Fetch complete bundles, not just the currently visible reservation rows.
            $bundles = InventoryReservation::query()
                ->join('order_items as release_items', 'release_items.id', '=', 'inventory_reservations.order_item_id')
                ->whereIn('release_items.order_id', $candidates->pluck('id'))
                ->select('inventory_reservations.*', 'release_items.order_id as release_order_id')
                ->with('inventory')->get()->groupBy('release_order_id');
            $inventoryIds = $bundles->flatten(1)->pluck('product_inventory_id')->unique()->values();
            $visibleIds = $this->inventoryScope->applyInventories(
                DB::table('product_inventories')->whereIn('product_inventories.id', $inventoryIds),
                'product_inventories', $actor,
            )->pluck('product_inventories.id')->flip();

            foreach ($candidates as $order) {
                $bundle = $bundles->get($order->id, collect());
                $active = $bundle->where('status', InventoryReservationStatus::Active);
                $result[$order->id] = $active->isNotEmpty()
                    && ! $bundle->contains('status', InventoryReservationStatus::Fulfilled)
                    && $active->every(fn (InventoryReservation $reservation): bool =>
                        $reservation->inventory !== null
                        && $visibleIds->has($reservation->product_inventory_id)
                        && $this->inventories->allows($actor, InventoryPermission::ReleaseReservation, $reservation->inventory));
            }
        }

        return $result;
    }
}
