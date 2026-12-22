<?php

namespace App\Services\Orders;

use App\DTOs\Inventory\InventoryAdjustmentData;
use App\Enums\InventoryPermission;
use App\Enums\OrderPermission;
use App\Enums\ProductCondition;
use App\Enums\StockMovementType;
use App\Models\CustomerReturn;
use App\Models\InventoryAdjustment;
use App\Models\InventoryAllocationEvent;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\OrderAmendmentLine;
use App\Models\OrderItem;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActivityLogger;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\InventoryAdjustmentService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class OrderShipmentStockCorrectionService
{
    private const FIELD = 'shipment_stock_warehouse';

    public function canPost(Order $order, User $actor): bool
    {
        return $order->web_sales_channel === null
            && app(OrderAmendmentService::class)->canCorrectShipped($order, $actor)
            && app(InventoryAuthorization::class)->allows($actor, InventoryPermission::AdjustStock)
            && $this->correctedWarehouseId($order) === null;
    }

    public function correctedWarehouseId(Order $order): ?int
    {
        $value = OrderAmendmentLine::query()->where('field', self::FIELD)
            ->whereHas('amendment', fn ($query) => $query->where('order_id', $order->id))
            ->value('new_value');

        return $value === null ? null : (int) json_decode($value, true, flags: JSON_THROW_ON_ERROR)['warehouse_id'];
    }

    public function effectiveWarehouse(Order $order): Warehouse
    {
        $corrected = $this->correctedWarehouseId($order);

        return $corrected === null ? $order->warehouse : Warehouse::query()->findOrFail($corrected);
    }

    public function post(Order $order, array $input, User $actor): OrderAmendment
    {
        app(OrderAuthorization::class)->authorize($actor, OrderPermission::Amend, $order);
        app(InventoryAuthorization::class)->authorize($actor, InventoryPermission::AdjustStock);
        $data = Validator::make($input, [
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'reason' => ['required', 'string', 'min:5', 'max:1500'],
            'idempotency_key' => ['required', 'uuid'],
            'confirmed_dispatch' => ['accepted'],
        ])->validate();
        $target = (int) $data['warehouse_id'];
        $key = $data['idempotency_key'];
        $reason = trim($data['reason']);
        $this->require(mb_strlen($reason) >= 5, 'Enter the reason and dispatch evidence for the stock correction.');
        $fingerprint = hash('sha256', json_encode([$order->id, $actor->id, $target, $reason], JSON_THROW_ON_ERROR));
        if ($prior = OrderAmendment::query()->where('idempotency_key', $key)->first()) {
            return $this->assertReplay($prior, $fingerprint);
        }

        $plan = $this->plan($order, $target, $actor);
        $entries = array_map(fn (array $row) => new InventoryAdjustmentData(
            inventoryId: $row['inventory_id'],
            type: $row['type'],
            quantity: $row['quantity'],
            reason: "Shipment warehouse correction for {$order->reference}: {$reason}",
            idempotencyKey: Uuid::uuid5($key, implode(':', [$row['inventory_id'], $row['account_id'], $row['type']]))->toString(),
            allocationAccountId: $row['account_id'],
            isNewPurchase: false,
            valuationUnitCost: $row['unit_cost'],
        ), array_values($plan));

        app(InventoryAdjustmentService::class)->postBatch(
            $entries,
            $actor,
            validateLockedContext: function () use ($order, $target, $actor, $plan): void {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                Warehouse::query()->whereKey([$locked->warehouse_id, $target])->orderBy('id')->lockForUpdate()->get();
                ProductInventory::query()->whereKey(array_column($plan, 'inventory_id'))->orderBy('id')->lockForUpdate()->get();
                $this->require($this->plan($locked, $target, $actor) === $plan, 'The shipment or valuation changed. Review the correction again.');
            },
            recordLockedContext: function (array $posted) use ($order, $target, $actor, $reason, $key, $fingerprint): void {
                $expiry = app(OrderAmendmentService::class)->expiresAt($order);
                $started = $expiry->copy()->subHours(app(OrderAmendmentService::class)->windowHours());
                $amendment = OrderAmendment::query()->create([
                    'order_id' => $order->id, 'amended_by_user_id' => $actor->id, 'reason' => $reason,
                    'window_started_at' => $started, 'window_expired_at' => $expiry,
                    'after_window_override' => now()->greaterThan($expiry), 'idempotency_key' => $key, 'request_hash' => $fingerprint,
                ]);
                $references = array_map(fn (InventoryAdjustment $row) => $row->reference, $posted);
                $amendment->lines()->create([
                    'field' => self::FIELD,
                    'old_value' => json_encode(['warehouse_id' => $order->warehouse_id, 'name' => $order->warehouse->name], JSON_THROW_ON_ERROR),
                    'new_value' => json_encode(['warehouse_id' => $target, 'name' => Warehouse::query()->findOrFail($target)->name,
                        'adjustments' => $references], JSON_THROW_ON_ERROR),
                ]);
                app(ActivityLogger::class)->log('order.shipment_warehouse_stock_reconciled', $actor, $order, [
                    'amendment_id' => $amendment->id, 'from_warehouse_id' => $order->warehouse_id,
                    'to_warehouse_id' => $target, 'adjustments' => $references,
                ]);
            },
        );

        return $this->assertReplay(OrderAmendment::query()->where('idempotency_key', $key)->firstOrFail(), $fingerprint);
    }

    private function assertReplay(OrderAmendment $amendment, string $fingerprint): OrderAmendment
    {
        $this->require($amendment->request_hash === $fingerprint && $amendment->lines()->where('field', self::FIELD)->exists(),
            'This submission key belongs to another correction.');

        return $amendment;
    }

    private function plan(Order $order, int $target, User $actor): array
    {
        $this->require($this->canPost($order, $actor), 'A stock correction is unavailable or has already been posted.');
        $this->require($target !== (int) $order->warehouse_id, 'Choose a different physical dispatch warehouse.');
        $this->require(! CustomerReturn::query()->where('order_id', $order->id)->exists(),
            'The order already has a return. Owner review is required.');
        $this->require(! InventoryAdjustment::query()->where('reason', 'like', '%'.$order->reference.'%')->exists(),
            'There are existing stock adjustments for this order. Owner review is required.');
        app(OrderFulfillmentLocationService::class)->assertSelectable(Warehouse::query()->findOrFail($target), $order->platform);

        $fulfilled = $order->fulfillment()->sole()->items()->with(['orderItem.product', 'inventory', 'movement', 'upgradeExecution'])->orderBy('id')->get();
        $this->require($fulfilled->pluck('order_item_id')->sort()->values()->all() === $order->items()->orderBy('id')->pluck('id')->all(),
            'The shipment does not cover every order line. Owner review is required.');
        $lines = [];
        foreach ($fulfilled as $line) {
            $item = $line->orderItem;
            $from = $line->inventory;
            $to = ProductInventory::query()->where('warehouse_id', $target)->where('product_id', $line->product_id)->first();
            $this->require($item->product?->condition === ProductCondition::New && $line->upgradeExecution === null
                && $from?->warehouse_id === $order->warehouse_id
                && $line->movement?->movement_type === StockMovementType::OrderFulfillment
                && $line->movement->product_inventory_id === $from->id && $line->movement->available_delta === -$line->quantity
                && $line->movement->reserved_delta === 0
                && $line->quantity === $item->ordered_quantity && $to !== null,
                "{$item->sku}: original direct shipment or destination inventory cannot be verified. Owner review is required.");
            foreach ([$from, $to] as $inventory) {
                app(InventoryAuthorization::class)->authorize($actor, InventoryPermission::AdjustStock, $inventory);
                $this->require(app(OrderResponsibilityScopeService::class)->canAccessProduct(
                    $actor, $line->product_id, $order->marketplace_platform_id, $inventory->warehouse_id,
                ), "{$item->sku}: the warehouse is outside your active responsibility.");
            }
            $cost = $line->inventory_unit_cost;
            $this->require($cost !== null && $to->average_cost === $cost
                && ($from->average_cost === $cost || ($from->average_cost === null && $from->available_quantity === 0
                    && $from->damaged_quantity === 0 && $from->qc_pending_quantity === 0 && $from->marketplace_non_sellable_quantity === 0)),
                "{$item->sku}: stock valuation differs between the warehouses. Owner review is required.");
            $sources = InventoryAllocationEvent::query()->where('product_inventory_id', $from->id)
                ->where('source_type', (new OrderItem)->getMorphClass())->where('source_id', $item->id)
                ->whereIn('event_type', ['direct_fulfilment_consumption', 'legacy_system_consumption'])->get();
            $this->require($sources->sum('quantity') === $line->quantity && $sources->every(fn ($event) => $event->from_account_id !== null && $event->quantity > 0),
                "{$item->sku}: original allocation cannot be proven. Owner review is required.");
            foreach ($sources as $source) {
                foreach ([$from->id => 'saleable_increase', $to->id => 'saleable_decrease'] as $id => $type) {
                    $group = $id.':'.$source->from_account_id;
                    $lines[$group] ??= ['inventory_id' => $id, 'type' => $type, 'account_id' => $source->from_account_id, 'unit_cost' => $cost, 'quantity' => 0];
                    $this->require($lines[$group]['unit_cost'] === $cost, "{$item->sku}: shipment costs differ between lines. Owner review is required.");
                    $lines[$group]['quantity'] += $source->quantity;
                }
            }
        }
        $this->require($lines !== [], 'No eligible shipment lines were found.');
        ksort($lines, SORT_NATURAL);

        return $lines;
    }

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['warehouse_id' => $message]);
        }
    }
}
