<?php

namespace App\Services\Inventory;

use App\DTOs\Inventory\ReserveInventoryData;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\OrderUpgradePlan;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationKind;
use App\Enums\InventoryReservationStatus;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\OrderStatusEvent;
use App\Models\ProductInventory;
use App\Models\SalesReservation;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Orders\ExternalOrderIdentityService;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderUpgradePlanningService;
use App\Services\Qc\RenewedQcExceptionSalesService;
use App\Services\ReferenceSequenceService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesReservationService
{
    public function __construct(
        private readonly InventoryAuthorization $inventoryAuthorization,
        private readonly OrderAuthorization $orderAuthorization,
        private readonly OrderService $orders,
        private readonly ExternalOrderIdentityService $externalIdentity,
        private readonly OrderUpgradePlanningService $upgrades,
        private readonly InventoryService $inventory,
        private readonly InventoryAllocationService $allocations,
        private readonly ReferenceSequenceService $references,
        private readonly ActivityLogger $activity,
    ) {}

    public function canCreate(User $actor): bool
    {
        return $this->inventoryAuthorization->allows($actor, InventoryPermission::View)
            && $this->inventoryAuthorization->allows($actor, InventoryPermission::ViewLocationBalances)
            && $this->inventoryAuthorization->allows($actor, InventoryPermission::Reserve)
            && $this->orderAuthorization->allows($actor, OrderPermission::View)
            && $this->orderAuthorization->allows($actor, OrderPermission::Create)
            && $this->orderAuthorization->allows($actor, OrderPermission::Reserve)
            && $this->orderAuthorization->allows($actor, OrderPermission::ViewSellingPrice)
            && $this->orderAuthorization->allows($actor, OrderPermission::EditSellingPrice);
    }

    public function visible(User $actor): Builder
    {
        $this->orderAuthorization->authorize($actor, OrderPermission::View);
        $this->inventoryAuthorization->authorize($actor, InventoryPermission::View);
        $inventoryScope = app(ResponsibilityProductScopeService::class);
        $query = SalesReservation::query()->whereHas('holds');
        if ($inventoryScope->requiresScope($actor)) {
            $query->whereDoesntHave('holds', fn (Builder $holds) => $holds->whereNotIn('product_inventory_id', $inventoryScope->inventoryIds($actor)));
        }

        return app(OrderResponsibilityScopeService::class)->applySalesReservations($query, $actor);
    }

    public function create(SaveAndReserveOrderData $data, User $actor): SalesReservation
    {
        abort_unless($this->canCreate($actor) && $data->webSalesChannel === null, 403);

        $payload = get_object_vars($data);
        $payload['items'] = array_map(get_object_vars(...), $data->items);
        $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        if ($previous = SalesReservation::query()->where('idempotency_key', $data->idempotencyKey)->first()) {
            return $this->existing($previous, $actor, $fingerprint);
        }

        $validated = $this->orders->validateReservationForm($data, $actor);
        $payload['handledByEmployeeId'] = (int) $validated['handled_by_employee_id'];
        $plans = $this->upgrades->plans($data->items);
        $payload['upgrade_fingerprints'] = $this->planFingerprints($plans);
        $requirements = $this->requirements($data, $plans);
        $references = [];
        foreach ($requirements as $key => $requirement) {
            $references[$key] = [
                $this->references->nextInventoryReservationReference(),
                $this->references->nextStockMovementReference(),
                (string) Str::uuid(),
            ];
        }

        try {
            return DB::transaction(function () use ($data, $actor, $payload, $fingerprint, $validated, $requirements, $references): SalesReservation {
                User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                if ($previous = SalesReservation::query()->where('idempotency_key', $data->idempotencyKey)->first()) {
                    return $this->existing($previous, $actor, $fingerprint);
                }
                $this->orders->validateReservationForm($data, $actor);
                $this->externalIdentity->assertAvailableForPosting($data->platformId, $validated['external_identity_hash']);
                $inventories = ProductInventory::query()->where('warehouse_id', $data->warehouseId)
                    ->whereIn('product_id', array_column($requirements, 'product'))
                    ->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
                $reference = 'SRV-'.Str::after(reset($references)[0], 'RSV-');
                $group = SalesReservation::query()->create([
                    'reference' => $reference,
                    'warehouse_id' => $data->warehouseId,
                    'marketplace_platform_id' => $data->platformId,
                    'reserved_by_user_id' => $actor->id,
                    'open_external_identity_hash' => $validated['external_identity_hash'],
                    'order_payload' => $payload,
                    'idempotency_key' => $data->idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                ]);

                foreach ($requirements as $key => $requirement) {
                    $inventory = $inventories->get($requirement['product']);
                    if ($inventory === null) {
                        throw ValidationException::withMessages(['items' => 'A product or required upgrade part has no stock at the selected warehouse.']);
                    }
                    $item = $data->items[$requirement['line'] - 1];
                    $base = $requirement['recipe'] === null;
                    [$reservationRef, $movementRef, $postingKey] = $references[$key];
                    $result = $this->inventory->reserve(new ReserveInventoryData(
                        productInventoryId: $inventory->id,
                        quantity: $requirement['quantity'],
                        reason: 'Sales Reservation '.$reference,
                        idempotencyKey: $postingKey,
                        reservationReference: $reservationRef,
                        movementReference: $movementRef,
                        platformId: $base ? $data->platformId : null,
                        reservationDate: $data->orderDate,
                        sellingPrice: $base ? $item->sellingPrice : null,
                        allocationSources: $base ? $item->allocationSources : null,
                    ), $actor, manual: true);
                    $result->source->forceFill([
                        'sales_reservation_id' => $group->id,
                        'sales_reservation_line' => $requirement['line'],
                        'sales_reservation_recipe_line_id' => $requirement['recipe'],
                    ])->save();
                }

                $this->activity->log('sales_reservation.created', $actor, $group, ['reference' => $reference, 'items' => count($data->items)]);

                return $group;
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            if ($previous = SalesReservation::query()->where('idempotency_key', $data->idempotencyKey)->first()) {
                return $this->existing($previous, $actor, $fingerprint);
            }
            if ($validated['external_identity_hash'] !== null && SalesReservation::query()->where('open_external_identity_hash', $validated['external_identity_hash'])->exists()) {
                throw ValidationException::withMessages(['external_order_number' => 'An open Sales Reservation already uses this marketplace order number.']);
            }

            throw $exception;
        }
    }

    public function convert(int $id, User $actor): Order
    {
        abort_unless($this->canCreate($actor), 403);
        $group = $this->visible($actor)->findOrFail($id);
        if ($group->converted_order_id !== null) {
            return $this->convertedOrder($group, $actor);
        }
        $data = $this->orderData($group);
        $reference = $this->references->nextSalesOrderReference((int) substr($data->orderDate, 0, 4));

        try {
            return DB::transaction(function () use ($id, $actor, $data, $reference): Order {
                if ($data->platformId !== null && filled($data->externalOrderNumber)) {
                    MarketplacePlatform::query()->lockForUpdate()->findOrFail($data->platformId);
                }
                $group = $this->visible($actor)->lockForUpdate()->findOrFail($id);
                if ($group->converted_order_id !== null) {
                    return $this->convertedOrder($group, $actor);
                }
                if ($group->released_at !== null) {
                    throw ValidationException::withMessages(['reservation' => 'This Sales Reservation was released.']);
                }
                $plans = $this->upgrades->plans($data->items);
                if ($this->planFingerprints($plans) !== $group->order_payload['upgrade_fingerprints']) {
                    throw ValidationException::withMessages(['reservation' => 'The reserved upgrade configuration changed. Release this reservation and select the current configuration.']);
                }
                $requirements = $this->requirements($data, $plans);
                $holds = $group->holds()->orderBy('id')->lockForUpdate()->get();
                if ($holds->count() !== count($requirements)) {
                    $this->incompleteHold();
                }
                $inventories = ProductInventory::query()->whereKey($holds->pluck('product_inventory_id'))
                    ->orderBy('product_id')->lockForUpdate()->get()->keyBy('id');
                foreach ($holds->groupBy('product_inventory_id') as $inventoryId => $inventoryHolds) {
                    $inventory = $inventories->get($inventoryId);
                    if ($inventory === null || $inventory->reserved_quantity < $inventoryHolds->sum('quantity')
                        || $inventory->available_quantity < $inventory->reserved_quantity) {
                        $this->incompleteHold();
                    }
                }

                foreach ($holds as $hold) {
                    $hold->setRelation('inventory', $inventories[$hold->product_inventory_id]);
                    $key = $hold->sales_reservation_line.':'.($hold->sales_reservation_recipe_line_id ?? 0);
                    $required = $requirements[$key] ?? null;
                    if ($required === null || $hold->status !== InventoryReservationStatus::Active || $hold->order_item_id !== null
                        || $hold->product_id !== $required['product'] || $hold->quantity !== $required['quantity']
                        || $hold->warehouse_id !== $group->warehouse_id) {
                        $this->incompleteHold();
                    }
                    unset($requirements[$key]);
                    $this->inventoryAuthorization->authorize($actor, InventoryPermission::Reserve, $hold->inventory);
                    $sources = $hold->allocationLines()->where('status', 'reserved')->with('account')->orderBy('id')->lockForUpdate()->get();
                    if ((int) $sources->sum('quantity') !== $hold->quantity
                        || $sources->contains(fn ($line): bool => ! $this->allocations->canConsumeFromAccount($actor, $line->account, $hold->inventory))) {
                        throw ValidationException::withMessages(['reservation' => 'The original stock sources are no longer eligible. Ask an authorized stock holder to review.']);
                    }
                }

                if ($group->open_external_identity_hash !== $this->externalIdentity->hash($data->platformId, $data->externalOrderNumber)) {
                    $this->incompleteHold();
                }
                // Transfer only this locked group's identity. A failed draft rolls it back with the holds.
                $group->open_external_identity_hash = null;
                $group->save();
                $order = $this->orders->saveDraft($data, $actor, preallocatedReference: $reference);
                $this->orderAuthorization->authorize($actor, OrderPermission::Reserve, $order);
                $items = $order->items()->with('upgradeSelection')->get()->keyBy('line_number');
                foreach ($holds as $hold) {
                    $item = $items[$hold->sales_reservation_line];
                    $recipeLineId = $hold->sales_reservation_recipe_line_id;
                    $hold->forceFill([
                        'order_item_id' => $item->id,
                        'reservation_kind' => $recipeLineId === null ? InventoryReservationKind::BaseProduct : InventoryReservationKind::UpgradeComponent,
                        'order_item_upgrade_selection_id' => $recipeLineId === null ? null : $item->upgradeSelection->id,
                        'upgrade_recipe_line_id' => $recipeLineId,
                    ])->save();
                    if ($recipeLineId === null) {
                        app(RenewedQcExceptionSalesService::class)->sync($hold, $item, $actor);
                    }
                }
                $order->forceFill(['status' => OrderStatus::Reserved, 'reserved_by_user_id' => $group->reserved_by_user_id, 'reserved_at' => $group->created_at])->save();
                OrderStatusEvent::query()->create([
                    'order_id' => $order->id,
                    'from_status' => OrderStatus::Draft,
                    'to_status' => OrderStatus::Reserved,
                    'actor_user_id' => $actor->id,
                    'reason' => 'Existing Sales Reservation adopted',
                    'context' => ['sales_reservation_id' => $group->id],
                    'created_at' => now(),
                ]);
                $group->forceFill(['converted_order_id' => $order->id])->save();
                $this->activity->log('sales_reservation.converted', $actor, $group, ['order_id' => $order->id, 'order_reference' => $order->reference]);

                return $order;
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            if ($data->platformId === null || blank($data->externalOrderNumber)) {
                throw $exception;
            }

            throw ValidationException::withMessages(['external_order_number' => 'This marketplace order number is already in use. The reservation was kept.']);
        }
    }

    public function release(int $id, string $reason, User $actor): void
    {
        Validator::make(['reason' => trim($reason)], ['reason' => ['required', 'string', 'max:2000']])->validate();
        $this->inventoryAuthorization->authorize($actor, InventoryPermission::ReleaseReservation);
        $group = $this->visible($actor)->findOrFail($id);
        $references = [];
        foreach ($group->holds()->where('status', InventoryReservationStatus::Active)->pluck('id') as $holdId) {
            $references[$holdId] = [$this->references->nextStockMovementReference(), (string) Str::uuid()];
        }

        DB::transaction(function () use ($id, $reason, $actor, $references): void {
            $group = $this->visible($actor)->lockForUpdate()->findOrFail($id);
            if ($group->released_at !== null) {
                return;
            }
            if ($group->converted_order_id !== null) {
                throw ValidationException::withMessages(['reservation' => 'Use the linked Sales Order to release its stock.']);
            }
            $holds = $group->holds()->orderBy('product_inventory_id')->orderBy('id')->lockForUpdate()->with('inventory')->get();
            $movementGroup = (string) Str::uuid();
            foreach ($holds as $hold) {
                $this->inventoryAuthorization->authorize($actor, InventoryPermission::ReleaseReservation, $hold->inventory);
                if ($hold->status === InventoryReservationStatus::Released) {
                    continue;
                }
                if ($hold->status !== InventoryReservationStatus::Active || $hold->order_item_id !== null || ! isset($references[$hold->id])) {
                    $this->incompleteHold();
                }
                [$reference, $key] = $references[$hold->id];
                $this->inventory->releaseOrderReservation($hold, $actor, $reference, $key, $movementGroup, trim($reason));
            }

            $group->forceFill(['released_at' => now(), 'released_by_user_id' => $actor->id, 'open_external_identity_hash' => null])->save();
            $this->activity->log('sales_reservation.released', $actor, $group, ['reason' => trim($reason)]);
        }, 5);
    }

    private function existing(SalesReservation $group, User $actor, string $fingerprint): SalesReservation
    {
        abort_unless($group->reserved_by_user_id === $actor->id, 403);
        if ($group->request_fingerprint !== $fingerprint) {
            throw ValidationException::withMessages(['items' => 'This reservation was already saved with different details. Reopen the form to start a new one.']);
        }

        return $this->visible($actor)->findOrFail($group->id);
    }

    private function convertedOrder(SalesReservation $group, User $actor): Order
    {
        $order = $group->convertedOrder()->firstOrFail();
        $this->orderAuthorization->authorize($actor, OrderPermission::View, $order);

        return $order;
    }

    private function orderData(SalesReservation $group): SaveAndReserveOrderData
    {
        $payload = $group->order_payload;
        unset($payload['upgrade_fingerprints']);
        $payload['idempotencyKey'] = (string) Str::uuid();
        $payload['items'] = array_map(fn (array $item): OrderItemData => new OrderItemData(...$item), $payload['items']);

        return new SaveAndReserveOrderData(...$payload);
    }

    /** @param array<int, OrderUpgradePlan|null> $plans */
    private function planFingerprints(array $plans): array
    {
        return array_map(fn (?OrderUpgradePlan $plan): ?string => $plan === null ? null : hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)), $plans);
    }

    /** @param array<int, OrderUpgradePlan|null> $plans */
    private function requirements(SaveAndReserveOrderData $data, array $plans): array
    {
        $holds = [];
        foreach ($data->items as $index => $item) {
            $line = $index + 1;
            $holds[$line.':0'] = ['line' => $line, 'product' => $item->productId, 'quantity' => $item->quantity, 'recipe' => null];
            foreach ($plans[$index]?->installLines() ?? [] as $part) {
                $recipe = (int) $part['upgrade_recipe_line_id'];
                $holds[$line.':'.$recipe] = ['line' => $line, 'product' => (int) $part['component_product_id'], 'quantity' => (int) $part['quantity'], 'recipe' => $recipe];
            }
        }

        return $holds;
    }

    private function incompleteHold(): never
    {
        throw ValidationException::withMessages(['reservation' => 'The original hold no longer covers every line. Review the reservation before proceeding.']);
    }
}
