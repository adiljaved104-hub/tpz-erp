<?php

namespace App\Services\Orders;

use App\DTOs\Orders\CancelOrderData;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\OrderUpgradePlan;
use App\DTOs\Orders\PreparedOrderReservation;
use App\DTOs\Orders\PreparedPlainOrderReferences;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\EmployeeRole;
use App\Enums\ManualSourcingStatus;
use App\Enums\OrderPermission;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\ProductStatus;
use App\Enums\WebSalesPermission;
use App\Exceptions\InvalidOrderTransitionException;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\InventoryReservation;
use App\Models\ManualSourcingShipmentPosting;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\OrderFulfillment;
use App\Models\OrderFulfillmentItem;
use App\Models\OrderItem;
use App\Models\OrderItemUpgradeSelection;
use App\Models\OrderLineFulfillment;
use App\Models\OrderStatusEvent;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\QcOrderAssignment;
use App\Models\ResponsibilityAssignment;
use App\Models\StockRequest;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActivityLogger;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\QcOrderDispatchAuthorization;
use App\Services\Authorization\WebSalesAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Inventory\InventoryService;
use App\Services\Invoices\MarketplaceInvoiceMetadata;
use App\Services\Qc\RenewedQcDispatchService;
use App\Services\Qc\RenewedQcRequirement;
use App\Services\ReferenceSequenceService;
use App\Services\Responsibilities\ResponsibilityAllocationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        private readonly OrderAuthorization $authorization,
        private readonly OrderResponsibilityScopeService $responsibilities,
        private readonly OrderFulfillmentLocationService $locations,
        private readonly OrderTotalsCalculator $totals,
        private readonly ExternalOrderIdentityService $externalIdentity,
        private readonly OrderReferenceSearchService $orderReferences,
        private readonly ReferenceSequenceService $references,
        private readonly InventoryService $inventory,
        private readonly OrderUpgradePlanningService $upgradePlanning,
        private readonly OrderUpgradeService $upgrades,
        private readonly ActivityLogger $activity,
        private readonly ResponsibilityAllocationService $allocations,
        private readonly OrderLineFulfillmentService $lineFulfillments,
    ) {}

    /** Save drafts without touching inventory; configured drafts retain immutable upgrade selections. */
    public function saveDraft(SaveAndReserveOrderData $data, User $actor, ?Order $existing = null, ?string $preallocatedReference = null): Order
    {
        $this->authorization->authorize($actor, $existing ? OrderPermission::UpdateDraft : OrderPermission::Create, $existing);
        $this->authorization->authorize($actor, OrderPermission::EditSellingPrice, $existing);
        if ($existing !== null) {
            $this->assertDraftChannel($existing, $data);
        }
        $reference = $existing?->reference ?? $preallocatedReference ?? $this->references->nextSalesOrderReference((int) substr($data->orderDate, 0, 4));

        return DB::transaction(function () use ($data, $actor, $existing, $reference): Order {
            User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            if ($existing === null && ($retry = Order::query()->where('idempotency_key', $data->idempotencyKey)->first())) {
                $this->authorization->authorize($actor, OrderPermission::View, $retry);
                $this->authorization->authorizeWebMutation($actor, $retry);
                $this->assertDraftChannel($retry, $data);
                if ($retry->created_by_user_id !== $actor->id) {
                    throw new AuthorizationException;
                }

                return $retry;
            }
            $order = $existing === null ? new Order : Order::query()->lockForUpdate()->findOrFail($existing->id);
            if ($existing !== null) {
                $this->authorization->authorize($actor, OrderPermission::UpdateDraft, $order);
                $this->assertDraftChannel($order, $data);
                if ($order->status !== OrderStatus::Draft || $order->items()->whereHas('reservations')->exists()
                    || $order->items()->whereHas('upgradeSelection')->exists()) {
                    throw new InvalidOrderTransitionException('Only plain-product drafts without reservations can be edited here.');
                }
            }
            $validated = $this->validate($data, $actor, $existing);
            $this->externalIdentity->assertAvailableForPosting($data->platformId, $validated['external_identity_hash'], $existing?->id);
            $calculated = $this->totals->calculate($data->items);
            $products = Product::query()->products()->whereKey(collect($data->items)->pluck('productId'))->lockForUpdate()->get()->keyBy('id');
            foreach ($data->items as $item) {
                if ($products->get($item->productId)?->status !== ProductStatus::Active) {
                    throw ValidationException::withMessages(['items' => 'Drafts require active Products.']);
                }
                if ($existing !== null && ($item->salesConfigurationId !== null || $item->upgradeRecipeId !== null)) {
                    throw ValidationException::withMessages(['items' => 'Existing editable drafts require plain Products.']);
                }
            }
            $upgradePlans = $this->upgradePlanning->plans($data->items);
            $order->warehouse_id = $validated['warehouse_id'];
            $order->marketplace_platform_id = $validated['marketplace_platform_id'];
            $order->external_order_number = $validated['external_order_number'];
            $order->external_identity_hash = $validated['external_identity_hash'];
            $order->order_date = $validated['order_date'];
            $order->handled_by_employee_id = $validated['handled_by_employee_id'];
            $order->notes = $validated['notes'];
            foreach (['web_sales_channel', 'customer_name', 'customer_phone', 'customer_address', 'delivery_type', 'courier_name', 'tracking_number', 'invoice_customer_name', 'invoice_customer_address', 'invoice_customer_trn'] as $field) {
                $order->{$field} = $validated[$field];
            }
            foreach (['subtotal', 'discount_total', 'vat_total', 'grand_total'] as $field) {
                $order->{$field} = $calculated[$field];
            }
            if ($existing === null) {
                $order->reference = $reference;
                $order->source = OrderSource::Manual;
                $order->status = OrderStatus::Draft;
                $order->created_by_user_id = $actor->id;
                $order->idempotency_key = $data->idempotencyKey;
            }
            $order->save();
            foreach ($order->items()->get() as $old) {
                $old->delete();
            }
            foreach ($calculated['lines'] as $index => $line) {
                $product = $products->get($line['product_id']);
                $item = $order->items()->create([...$line, 'line_number' => $index + 1, 'line_key' => (string) Str::uuid(),
                    'product_name' => $product->name, 'sku' => $product->sku, 'brand_name' => $product->displayBrandName(),
                    'invoice_description' => $validated['invoice_descriptions'][$index] ?? null]);
                if ($upgradePlans[$index] instanceof OrderUpgradePlan) {
                    $this->upgradePlanning->lockAndCreateSelection($item, $upgradePlans[$index], $actor);
                }
            }
            $this->timeline($order, $existing ? OrderStatus::Draft : null, OrderStatus::Draft, $actor, 'Draft saved');
            $this->activity->log($existing ? 'order.draft_updated' : 'order.created', $actor, $order, ['order_reference' => $order->reference]);

            return $order->refresh();
        }, 5);
    }

    private function assertDraftChannel(Order $order, SaveAndReserveOrderData $data): void
    {
        if (($order->web_sales_channel === null) !== ($data->webSalesChannel === null)) {
            throw ValidationException::withMessages(['web_sales_channel' => 'An existing Order cannot be converted between standard Sales and Web Sales by editing its channel.']);
        }
    }

    /** Validate the shared sales form without creating an Order or moving stock. */
    public function validateReservationForm(SaveAndReserveOrderData $data, User $actor): array
    {
        $this->authorization->authorize($actor, OrderPermission::Create);
        $this->authorization->authorize($actor, OrderPermission::Reserve);
        $this->authorization->authorize($actor, OrderPermission::EditSellingPrice);
        $validated = $this->validate($data, $actor);
        $this->totals->calculate($data->items);

        return $validated;
    }

    public function saveAndReserve(SaveAndReserveOrderData $data, User $actor): Order
    {
        $this->authorization->authorize($actor, OrderPermission::Create);
        $this->authorization->authorize($actor, OrderPermission::Reserve);
        $this->authorization->authorize($actor, OrderPermission::EditSellingPrice);

        if ($existing = Order::query()->where('idempotency_key', $data->idempotencyKey)->first()) {
            $this->authorization->authorize($actor, OrderPermission::View, $existing);
            abort_unless($existing->created_by_user_id === $actor->id, 403);

            return $existing->load(['items.reservations', 'items.upgradeSelection', 'statusEvents']);
        }
        $prepared = $this->prepareReservation($data, $actor);
        try {
            return DB::transaction(fn () => $this->postPreparedReservation($prepared, $actor), 5);
        } catch (UniqueConstraintViolationException $exception) {
            if ($existing = Order::query()->where('idempotency_key', $data->idempotencyKey)->first()) {
                $this->authorization->authorize($actor, OrderPermission::View, $existing);
                abort_unless($existing->created_by_user_id === $actor->id, 403);

                return $existing->load(['items.reservations', 'items.upgradeSelection', 'statusEvents']);
            }
            if ($data->platformId !== null && filled($data->externalOrderNumber)) {
                $identityHash = $this->externalIdentity->hash($data->platformId, $data->externalOrderNumber);

                throw ValidationException::withMessages([
                    'external_order_number' => $this->orderReferences->duplicateValidationMessage($actor, $identityHash),
                ]);
            }
            throw $exception;
        }
    }

    public function prepareReservation(SaveAndReserveOrderData $data, User $actor): PreparedOrderReservation
    {
        $this->authorization->authorize($actor, OrderPermission::Create);
        $this->authorization->authorize($actor, OrderPermission::Reserve);
        $this->authorization->authorize($actor, OrderPermission::EditSellingPrice);
        $validated = $this->validate($data, $actor);
        $upgradePlans = $this->upgradePlanning->plans($data->items);
        $reference = $this->references->nextSalesOrderReference((int) substr($validated['order_date'], 0, 4));
        $reservationReferences = [];
        $movementReferences = [];
        $postingKeys = [];
        $lineKeys = [];

        foreach ($data->items as $index => $item) {
            $lineKeys[$index] = (string) Str::uuid();
            $reservationReferences[$index]['base'] = $this->references->nextInventoryReservationReference();
            $movementReferences[$index]['base'] = $this->references->nextStockMovementReference();
            $postingKeys[$index]['base'] = (string) Str::uuid();
            foreach ($upgradePlans[$index]?->installLines() ?? [] as $line) {
                $lineId = (int) $line['upgrade_recipe_line_id'];
                $reservationReferences[$index]['components'][$lineId] = $this->references->nextInventoryReservationReference();
                $movementReferences[$index]['components'][$lineId] = $this->references->nextStockMovementReference();
                $postingKeys[$index]['components'][$lineId] = (string) Str::uuid();
            }
        }

        return new PreparedOrderReservation($data, $reference, $reservationReferences, $movementReferences, $postingKeys, $lineKeys, $upgradePlans);
    }

    /** Allocate all references for a plain-product Order before its business transaction. */
    public function preallocatePlainReservationReferences(int $year, int $itemCount, User $actor): PreparedPlainOrderReferences
    {
        $this->authorization->authorize($actor, OrderPermission::Create);
        $this->authorization->authorize($actor, OrderPermission::Reserve);
        $this->authorization->authorize($actor, OrderPermission::EditSellingPrice);
        if ($itemCount < 1 || $itemCount > 100) {
            throw ValidationException::withMessages(['items' => 'An Order must contain between 1 and 100 items.']);
        }

        $reference = $this->references->nextSalesOrderReference($year);
        $reservationReferences = [];
        $movementReferences = [];
        $postingKeys = [];
        $lineKeys = [];
        foreach (range(0, $itemCount - 1) as $index) {
            $lineKeys[$index] = (string) Str::uuid();
            $reservationReferences[$index]['base'] = $this->references->nextInventoryReservationReference();
            $movementReferences[$index]['base'] = $this->references->nextStockMovementReference();
            $postingKeys[$index]['base'] = (string) Str::uuid();
        }

        return new PreparedPlainOrderReferences(
            $reference,
            $reservationReferences,
            $movementReferences,
            $postingKeys,
            $lineKeys,
        );
    }

    /** Build a plain-product reservation plan after quotation Products exist, without allocating references. */
    public function preparePlainReservation(
        SaveAndReserveOrderData $data,
        User $actor,
        PreparedPlainOrderReferences $references,
    ): PreparedOrderReservation {
        $this->authorization->authorize($actor, OrderPermission::Create);
        $this->authorization->authorize($actor, OrderPermission::Reserve);
        $this->authorization->authorize($actor, OrderPermission::EditSellingPrice);
        $this->validate($data, $actor);
        if (count($data->items) !== count($references->lineKeys)
            || collect($data->items)->contains(fn (OrderItemData $item): bool => $item->salesConfigurationId !== null || $item->upgradeRecipeId !== null)) {
            throw new \LogicException('Prepared plain Order references do not match the quotation lines.');
        }

        return new PreparedOrderReservation(
            $data,
            $references->reference,
            $references->reservationReferences,
            $references->movementReferences,
            $references->postingKeys,
            $references->lineKeys,
            array_fill(0, count($data->items), null),
        );
    }

    /**
     * Internal posting operation. The caller owns the transaction and must let failures roll it back.
     * The optional stock provisioner runs after identities exist, before any reservation.
     *
     * @param  ?\Closure(Order):void  $provisionStock
     */
    public function postPreparedReservation(PreparedOrderReservation $prepared, User $actor, ?\Closure $provisionStock = null): Order
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Order posting requires an active transaction.');
        }
        $this->authorization->authorize($actor, OrderPermission::Create);
        $this->authorization->authorize($actor, OrderPermission::Reserve);
        $this->authorization->authorize($actor, OrderPermission::EditSellingPrice);
        $data = $prepared->data;
        $validated = $this->validate($data, $actor);
        $this->externalIdentity->assertAvailableForPosting($data->platformId, $validated['external_identity_hash']);
        $calculated = $this->totals->calculate($data->items);
        $upgradePlans = $prepared->upgradePlans;
        $reference = $prepared->reference;
        $reservationReferences = $prepared->reservationReferences;
        $movementReferences = $prepared->movementReferences;
        $postingKeys = $prepared->postingKeys;
        $lineKeys = $prepared->lineKeys;
        $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($validated['warehouse_id']);
        $platform = $validated['marketplace_platform_id'] === null
            ? null
            : MarketplacePlatform::query()->lockForUpdate()->findOrFail($validated['marketplace_platform_id']);

        $this->locations->assertSelectable($warehouse, $platform);

        if ($this->responsibilities->requiresScope($actor)) {
            ResponsibilityAssignment::query()->active()->where('employee_id', $actor->employee->id)->lockForUpdate()->get();
        }

        $products = Product::query()->products()
            ->with('brandRelation')
            ->whereKey(collect($data->items)->pluck('productId')->sort()->values())
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $inventories = ProductInventory::query()
            ->where('warehouse_id', $warehouse->id)
            ->whereIn('product_id', $products->keys())
            ->orderBy('product_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('product_id');

        $requiredByProduct = collect($data->items)->groupBy(fn (OrderItemData $item): int => $item->productId)
            ->map(fn ($items): int => (int) $items->sum(fn (OrderItemData $item): int => $item->quantity));
        foreach ($requiredByProduct as $productId => $requiredQuantity) {
            $product = $products->get((int) $productId);
            $inventory = $inventories->get((int) $productId);

            if ($product?->status !== ProductStatus::Active || ($provisionStock === null && ($inventory === null || $inventory->sellableQuantity() < $requiredQuantity))) {
                throw ValidationException::withMessages(['items' => $this->stockError($product, $warehouse, $inventory)]);
            }
        }
        foreach ($data->items as $item) {
            if (! $this->responsibilities->canAccessProduct($actor, $item->productId, $platform?->id, $warehouse->id)) {
                throw ValidationException::withMessages(['items' => 'A Product is outside your active Responsibility Assignments.']);
            }
        }

        $allocationAssignments = [];
        foreach ($requiredByProduct as $productId => $requiredQuantity) {
            $inventory = $inventories->get((int) $productId);
            if ($inventory !== null) {
                $allocation = $this->allocations->lockAndAssert($actor, $inventory, $platform?->id, (int) $requiredQuantity);
                $allocationAssignments[(int) $productId] = $allocation['assignment_id'] ?? null;
            }
        }

        $order = Order::query()->create([
            'reference' => $reference,
            'source' => OrderSource::Manual,
            'web_sales_channel' => $validated['web_sales_channel'],
            'status' => OrderStatus::Draft,
            'warehouse_id' => $warehouse->id,
            'marketplace_platform_id' => $platform?->id,
            'external_order_number' => $validated['external_order_number'],
            'external_identity_hash' => $validated['external_identity_hash'],
            'customer_name' => $validated['customer_name'],
            'customer_phone' => $validated['customer_phone'],
            'customer_address' => $validated['customer_address'],
            'invoice_customer_name' => $validated['invoice_customer_name'],
            'invoice_customer_address' => $validated['invoice_customer_address'],
            'invoice_customer_trn' => $validated['invoice_customer_trn'],
            'delivery_type' => $validated['delivery_type'],
            'courier_name' => $validated['courier_name'],
            'tracking_number' => $validated['tracking_number'],
            'order_date' => $validated['order_date'],
            'subtotal' => $calculated['subtotal'],
            'discount_total' => $calculated['discount_total'],
            'vat_total' => $calculated['vat_total'],
            'grand_total' => $calculated['grand_total'],
            'handled_by_employee_id' => $validated['handled_by_employee_id'],
            'notes' => $validated['notes'],
            'idempotency_key' => $data->idempotencyKey,
            'created_by_user_id' => $actor->id,
        ]);
        $this->timeline($order, null, OrderStatus::Draft, $actor, null, ['item_count' => count($data->items)]);
        $movementGroup = (string) Str::uuid();
        $totalQuantity = 0;

        $createdItems = [];
        foreach ($calculated['lines'] as $index => $line) {
            $product = $products->get($line['product_id']);
            $item = $order->items()->create([
                ...$line,
                'line_number' => $index + 1,
                'line_key' => $lineKeys[$index],
                'product_name' => $product->name,
                'invoice_description' => $validated['invoice_descriptions'][$index] ?? null,
                'sku' => $product->sku,
                'brand_name' => $product->displayBrandName(),
            ]);
            $createdItems[$index] = $item->setRelation('order', $order);
        }
        $order->setRelation('items', new Collection($createdItems));
        if ($provisionStock !== null) {
            $provisionStock($order);
        }
        $this->upgrades->assertInstallStock($upgradePlans, $warehouse->id);
        foreach ($createdItems as $index => $item) {
            $this->inventory->reserveOrderItem(
                $item->setRelation('order', $order),
                $actor,
                $reservationReferences[$index]['base'],
                $movementReferences[$index]['base'],
                $postingKeys[$index]['base'],
                $movementGroup,
                $allocationAssignments[$item->product_id] ?? null,
                $data->items[$index]->allocationSources,
                $data->items[$index]->allocationSources !== null,
                "items.{$index}.allocation_sources",
            );
            if ($upgradePlans[$index] instanceof OrderUpgradePlan) {
                $selection = $this->upgradePlanning->lockAndCreateSelection($item, $upgradePlans[$index], $actor);
                $this->upgrades->reserveComponents(
                    $selection,
                    $upgradePlans[$index],
                    $actor,
                    $reservationReferences[$index]['components'] ?? [],
                    $movementReferences[$index]['components'] ?? [],
                    $postingKeys[$index]['components'] ?? [],
                    $movementGroup,
                );
            }
            $totalQuantity += $item->ordered_quantity;
        }

        $order->forceFill([
            'status' => OrderStatus::Reserved,
            'reserved_by_user_id' => $actor->id,
            'reserved_at' => now(),
        ])->save();
        $this->timeline($order, OrderStatus::Draft, OrderStatus::Reserved, $actor, null, [
            'item_count' => count($data->items),
            'total_quantity' => $totalQuantity,
        ]);
        $this->activity->log('order.created', $actor, $order, [
            'order_reference' => $order->reference,
            'warehouse_id' => $order->warehouse_id,
            'platform_id' => $order->marketplace_platform_id,
            'item_count' => count($data->items),
            'handled_by_employee_id' => $order->handled_by_employee_id,
        ]);
        $this->activity->log('order.reserved', $actor, $order, [
            'order_reference' => $order->reference,
            'item_count' => count($data->items),
            'reserved_quantity' => $totalQuantity,
        ]);

        return $order->load(['items.reservations', 'items.upgradeSelection', 'statusEvents', 'warehouse', 'platform', 'handledBy']);
    }

    /** Explicit creation-time exception, never an implicit change to saveAsShipped(). */
    public function saveAndDirectShipRenewed(SaveAndReserveOrderData $data, User $actor, string $reason, bool $confirmed, string $source = 'web'): Order
    {
        if ($data->webSalesChannel !== null || $data->platformId === null) {
            throw ValidationException::withMessages(['marketplace_platform_id' => 'Select a Platform for this explicit Renewed Platform shipment.']);
        }

        return $this->createRenewedOverrideShipment($data, $actor, $reason, $confirmed, $source);
    }

    public function saveAndDirectShipRenewedWebSale(SaveAndReserveOrderData $data, User $actor, string $reason, bool $confirmed): Order
    {
        abort_if($data->webSalesChannel === null || $data->platformId !== null, 403);

        return $this->createRenewedOverrideShipment($data, $actor, $reason, $confirmed, 'web');
    }

    private function createRenewedOverrideShipment(SaveAndReserveOrderData $data, User $actor, string $reason, bool $confirmed, string $source): Order
    {
        $this->authorization->authorize($actor, OrderPermission::Create);
        if ($data->webSalesChannel !== null) {
            app(WebSalesAuthorization::class)->authorize($actor, WebSalesPermission::Create);
            app(WebSalesAuthorization::class)->authorize($actor, WebSalesPermission::RenewedDirectShip);
        } else {
            $this->authorization->authorize($actor, OrderPermission::RenewedDirectShip);
        }
        Validator::make(['reason' => trim($reason), 'confirmed' => $confirmed, 'source' => $source], [
            'reason' => ['required', 'string', 'min:5', 'max:2000'], 'confirmed' => ['accepted'], 'source' => ['in:web,mobile'],
        ])->validate();
        if ($retry = Order::query()->where('idempotency_key', $data->idempotencyKey)->first()) {
            $this->authorization->authorizeRenewedDirectShip($actor, $retry);
            abort_unless($retry->created_by_user_id === $actor->id && $retry->web_sales_channel?->value === $data->webSalesChannel, 403);
            if ($retry->status !== OrderStatus::Fulfilled || ! $retry->fulfillment) {
                throw ValidationException::withMessages(['idempotency_key' => 'This submission already belongs to another Order workflow.']);
            }
            $this->assertQcOverrideReplay(['reason' => $reason], $retry->fulfillment);

            return $retry;
        }
        $prepared = $this->prepareReservation($data, $actor);
        // Synthetic identities only map line-index references to the real item IDs
        // after posting. No draft, reservation or stock is persisted here.
        $plannedItems = new Collection;
        foreach ($prepared->upgradePlans as $index => $plan) {
            $item = new OrderItem(['id' => $index + 1]);
            $item->setRelation('upgradeSelection', $plan === null ? null : new OrderItemUpgradeSelection(['recipe_snapshot' => $plan->recipeSnapshot]));
            $plannedItems->push($item);
        }
        $references = $this->allocateFulfillmentReferences(new Order(['order_date' => $data->orderDate]), $plannedItems);
        try {
            return DB::transaction(function () use ($prepared, $actor, $references, $data, $reason, $source): Order {
                User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                if ($retry = Order::query()->where('idempotency_key', $data->idempotencyKey)->first()) {
                    $this->authorization->authorizeRenewedDirectShip($actor, $retry);
                    abort_unless($retry->created_by_user_id === $actor->id && $retry->web_sales_channel?->value === $data->webSalesChannel, 403);
                    if ($retry->status !== OrderStatus::Fulfilled || ! $retry->fulfillment) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This submission already belongs to another Order workflow.']);
                    }
                    $this->assertQcOverrideReplay(['reason' => $reason], $retry->fulfillment);

                    return $retry;
                }
                $order = $this->postPreparedReservation($prepared, $actor);
                $mapped = $references;
                foreach (['movement_references', 'posting_keys', 'upgrade_movement_references', 'upgrade_posting_keys', 'upgrade_execution_keys'] as $key) {
                    $mapped[$key] = [];
                    foreach ($order->items()->orderBy('line_number')->get() as $index => $item) {
                        if (array_key_exists($index + 1, $references[$key])) {
                            $mapped[$key][$item->id] = $references[$key][$index + 1];
                        }
                    }
                }

                return $this->fulfillRenewedDirect($order, $data->idempotencyKey, $actor, $reason, $source, $mapped);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['external_order_number' => 'This submission or Platform Order number already exists. Review the existing Order before retrying.']);
        }
    }

    public function saveAsShipped(SaveAndReserveOrderData $data, User $actor): Order
    {
        $this->authorization->authorize($actor, OrderPermission::Create);
        $this->authorization->authorize($actor, OrderPermission::Fulfill);
        $this->authorization->authorize($actor, OrderPermission::EditSellingPrice);

        if ($existing = Order::query()->where('idempotency_key', $data->idempotencyKey)->first()) {
            $this->authorization->authorize($actor, OrderPermission::View, $existing);
            abort_unless($existing->created_by_user_id === $actor->id, 403);

            if ($existing->status === OrderStatus::Fulfilled) {
                return $existing->load(['items.fulfillmentItem', 'fulfillment.items', 'statusEvents']);
            }

            throw new InvalidOrderTransitionException('This submission key belongs to an Order that was not fulfilled.');
        }

        $validated = $this->validate($data, $actor);
        $calculated = $this->totals->calculate($data->items);
        $upgradePlans = $this->upgradePlanning->plans($data->items);
        $year = (int) substr($validated['order_date'], 0, 4);
        $qcRequirement = app(RenewedQcRequirement::class);
        if (! $qcRequirement->isMarketplaceHeldStock(Warehouse::query()->find($data->warehouseId), $data->platformId, $data->webSalesChannel !== null)
            && Product::query()->whereKey(collect($data->items)->pluck('productId'))->get(['condition'])
                ->contains(fn (Product $product): bool => $qcRequirement->conditionRequires($product->condition))) {
            throw ValidationException::withMessages(['items' => 'Renewed products must be reserved first, then scanned and shipped through QC Pending Dispatch.']);
        }
        $orderReference = $this->references->nextSalesOrderReference($year);
        $fulfillmentReference = $this->references->nextOrderFulfillmentReference($year);
        $movementReferences = [];
        $postingKeys = [];
        $executionKeys = [];
        $lineKeys = [];

        foreach ($data->items as $index => $item) {
            $lineKeys[$index] = (string) Str::uuid();
            $movementReferences[$index]['base'] = $this->references->nextStockMovementReference();
            $postingKeys[$index]['base'] = (string) Str::uuid();
            if ($upgradePlans[$index] instanceof OrderUpgradePlan) {
                $executionKeys[$index] = (string) Str::uuid();
                foreach ($upgradePlans[$index]->lines as $line) {
                    if (! in_array($line['operation'], ['install', 'remove_and_return', 'remove_as_damaged'], true)) {
                        continue;
                    }
                    $lineId = (int) $line['upgrade_recipe_line_id'];
                    $movementReferences[$index]['upgrade'][$lineId] = $this->references->nextStockMovementReference();
                    $postingKeys[$index]['upgrade'][$lineId] = (string) Str::uuid();
                }
            }
        }

        try {
            return DB::transaction(function () use ($data, $actor, $validated, $calculated, $upgradePlans, $orderReference, $fulfillmentReference, $movementReferences, $postingKeys, $executionKeys, $lineKeys): Order {
                $this->externalIdentity->assertAvailableForPosting($data->platformId, $validated['external_identity_hash']);
                $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($validated['warehouse_id']);
                $platform = $validated['marketplace_platform_id'] === null
                    ? null
                    : MarketplacePlatform::query()->lockForUpdate()->findOrFail($validated['marketplace_platform_id']);

                $this->locations->assertSelectable($warehouse, $platform);

                if ($this->responsibilities->requiresScope($actor)) {
                    ResponsibilityAssignment::query()->active()->where('employee_id', $actor->employee->id)->lockForUpdate()->get();
                }

                $products = Product::query()->products()
                    ->with('brandRelation')
                    ->whereKey(collect($data->items)->pluck('productId')->sort()->values())
                    ->lockForUpdate()->get()->keyBy('id');
                if (! app(RenewedQcRequirement::class)->isMarketplaceHeldStock($warehouse, $platform?->id, $data->webSalesChannel !== null)
                    && $products->contains(fn (Product $product): bool => app(RenewedQcRequirement::class)->conditionRequires($product->condition))) {
                    throw ValidationException::withMessages(['items' => 'Renewed products must be reserved first, then scanned and shipped through QC Pending Dispatch.']);
                }
                if (app(RenewedQcRequirement::class)->isMarketplaceHeldStock($warehouse, $platform?->id, $data->webSalesChannel !== null)) {
                    app(RenewedQcRequirement::class)->assertMarketplaceSourceSafe($warehouse, $products);
                }
                $inventories = ProductInventory::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->whereIn('product_id', $products->keys())
                    ->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');

                $requiredByProduct = collect($data->items)->groupBy(fn (OrderItemData $item): int => $item->productId)
                    ->map(fn ($items): int => (int) $items->sum(fn (OrderItemData $item): int => $item->quantity));
                foreach ($requiredByProduct as $productId => $requiredQuantity) {
                    $product = $products->get((int) $productId);
                    $inventory = $inventories->get((int) $productId);

                    if ($product?->status !== ProductStatus::Active || $inventory === null || $inventory->sellableQuantity() < $requiredQuantity) {
                        throw ValidationException::withMessages(['items' => $this->stockError($product, $warehouse, $inventory)]);
                    }
                    if ($inventory->average_cost === null) {
                        throw ValidationException::withMessages(['items' => "{$product->sku} has no Inventory Average Cost and cannot be shipped."]);
                    }
                }
                foreach ($data->items as $item) {
                    if (! $this->responsibilities->canAccessProduct($actor, $item->productId, $platform?->id, $warehouse->id)) {
                        throw ValidationException::withMessages(['items' => 'A Product is outside your active Responsibility Assignments.']);
                    }
                }
                $allocationAssignments = [];
                foreach ($requiredByProduct as $productId => $requiredQuantity) {
                    $allocation = $this->allocations->lockAndAssert($actor, $inventories->get((int) $productId), $platform?->id, (int) $requiredQuantity);
                    $allocationAssignments[(int) $productId] = $allocation['assignment_id'] ?? null;
                }
                $this->upgrades->assertInstallStock($upgradePlans, $warehouse->id);

                $order = Order::query()->create([
                    'reference' => $orderReference,
                    'source' => OrderSource::Manual,
                    'web_sales_channel' => $validated['web_sales_channel'],
                    'status' => OrderStatus::Draft,
                    'warehouse_id' => $warehouse->id,
                    'marketplace_platform_id' => $platform?->id,
                    'external_order_number' => $validated['external_order_number'],
                    'external_identity_hash' => $validated['external_identity_hash'],
                    'customer_name' => $validated['customer_name'],
                    'customer_phone' => $validated['customer_phone'],
                    'customer_address' => $validated['customer_address'],
                    'invoice_customer_name' => $validated['invoice_customer_name'],
                    'invoice_customer_address' => $validated['invoice_customer_address'],
                    'invoice_customer_trn' => $validated['invoice_customer_trn'],
                    'delivery_type' => $validated['delivery_type'],
                    'courier_name' => $validated['courier_name'],
                    'tracking_number' => $validated['tracking_number'],
                    'order_date' => $validated['order_date'],
                    'subtotal' => $calculated['subtotal'],
                    'discount_total' => $calculated['discount_total'],
                    'vat_total' => $calculated['vat_total'],
                    'grand_total' => $calculated['grand_total'],
                    'handled_by_employee_id' => $validated['handled_by_employee_id'],
                    'notes' => $validated['notes'],
                    'idempotency_key' => $data->idempotencyKey,
                    'created_by_user_id' => $actor->id,
                ]);
                $this->timeline($order, null, OrderStatus::Draft, $actor, null, ['item_count' => count($data->items)]);

                foreach ($calculated['lines'] as $index => $line) {
                    $product = $products->get($line['product_id']);
                    $item = $order->items()->create([
                        ...$line,
                        'line_number' => $index + 1,
                        'line_key' => $lineKeys[$index],
                        'product_name' => $product->name,
                        'invoice_description' => $validated['invoice_descriptions'][$index] ?? null,
                        'sku' => $product->sku,
                        'brand_name' => $product->displayBrandName(),
                    ]);
                    if ($upgradePlans[$index] instanceof OrderUpgradePlan) {
                        $this->upgradePlanning->lockAndCreateSelection($item, $upgradePlans[$index], $actor);
                    }
                }

                $fulfillment = OrderFulfillment::query()->create([
                    'reference' => $fulfillmentReference,
                    'order_id' => $order->id,
                    'movement_group' => (string) Str::uuid(),
                    'idempotency_key' => $data->idempotencyKey,
                    'fulfilled_by_user_id' => $actor->id,
                    'fulfilled_at' => now(),
                ]);
                $order->setRelation('fulfillment', $fulfillment);
                $this->upgrades->lockFulfillmentInventories($order->load('items.upgradeSelection'));
                $quantity = 0;

                foreach ($order->items()->with('upgradeSelection')->orderBy('line_number')->get() as $item) {
                    $index = $item->line_number - 1;
                    $fulfillmentItem = $this->inventory->fulfillOrderItem(
                        $item->setRelation('order', $order),
                        $fulfillment,
                        $actor,
                        $movementReferences[$index]['base'],
                        $postingKeys[$index]['base'],
                        null,
                        $allocationAssignments[$item->product_id] ?? null,
                        $data->items[$index]->allocationSources,
                    );
                    if ($item->upgradeSelection !== null) {
                        $this->upgrades->execute(
                            $item->upgradeSelection,
                            $fulfillmentItem,
                            $actor,
                            $executionKeys[$index],
                            $movementReferences[$index]['upgrade'] ?? [],
                            $postingKeys[$index]['upgrade'] ?? [],
                            true,
                        );
                    }
                    $quantity += $item->ordered_quantity;
                }

                $order->forceFill(['status' => OrderStatus::Fulfilled])->save();
                $this->timeline($order, OrderStatus::Draft, OrderStatus::Fulfilled, $actor, null, [
                    'item_count' => count($data->items),
                    'fulfilled_quantity' => $quantity,
                    'direct' => true,
                ]);
                $this->activity->log('order.created', $actor, $order, [
                    'order_reference' => $order->reference,
                    'warehouse_id' => $order->warehouse_id,
                    'platform_id' => $order->marketplace_platform_id,
                    'item_count' => count($data->items),
                    'handled_by_employee_id' => $order->handled_by_employee_id,
                ]);
                $this->activity->log('order.fulfilled', $actor, $order, [
                    'order_reference' => $order->reference,
                    'fulfillment_reference' => $fulfillment->reference,
                    'item_count' => count($data->items),
                    'fulfilled_quantity' => $quantity,
                    'direct' => true,
                ]);

                return $order->load(['items.upgradeSelection.execution', 'items.fulfillmentItem.upgradeExecution', 'fulfillment.items', 'statusEvents', 'warehouse', 'platform', 'handledBy']);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            if ($existing = Order::query()->where('idempotency_key', $data->idempotencyKey)->first()) {
                $this->authorization->authorize($actor, OrderPermission::View, $existing);
                abort_unless($existing->created_by_user_id === $actor->id, 403);

                return $existing->load(['items.fulfillmentItem', 'fulfillment.items', 'statusEvents']);
            }

            if ($validated['external_identity_hash'] !== null) {
                throw ValidationException::withMessages([
                    'external_order_number' => $this->orderReferences->duplicateValidationMessage($actor, $validated['external_identity_hash']),
                ]);
            }

            throw $exception;
        }
    }

    /** @return array{fulfillment_reference:string,movement_references:array<int,string>,posting_keys:array<int,string>,upgrade_movement_references:array<int,array<int,string>>,upgrade_posting_keys:array<int,array<int,string>>,upgrade_execution_keys:array<int,string>} */
    public function preallocateFulfillmentReferences(Order $order): array
    {
        $items = $order->items()->with('upgradeSelection')->orderBy('line_number')->get();

        return $this->allocateFulfillmentReferences($order, $items);
    }

    /** Allocate through the canonical allocator before a single plain order line exists. */
    public function preallocatePlainItemFulfillmentReferences(string $orderDate): array
    {
        // Zero is a temporary reference-bundle key, never a persisted record ID.
        // The caller binds it to the created item inside its atomic transaction.
        $item = (new OrderItem)->forceFill(['id' => 0])->setRelation('upgradeSelection', null);

        return $this->allocateFulfillmentReferences(new Order(['order_date' => $orderDate]), new Collection([$item]));
    }

    public function fulfill(Order $order, string $idempotencyKey, User $actor, ?array $preallocatedReferences = null): Order
    {
        return $this->fulfillCore($order, $idempotencyKey, $actor,
            fn (Order $candidate) => $this->authorization->authorize($actor, OrderPermission::Fulfill, $candidate),
            $preallocatedReferences);
    }

    /** Fulfill through the dedicated QC dispatch capability while sharing the normal posting transaction. */
    public function fulfillFromQcDispatch(Order $order, string $idempotencyKey, User $actor): Order
    {
        $dispatchAuthorization = app(QcOrderDispatchAuthorization::class);

        return $this->fulfillCore($order, $idempotencyKey, $actor,
            fn (Order $candidate) => $dispatchAuthorization->authorizeShip($actor, $candidate));
    }

    public function canDirectShipRenewedPlatform(Order $order, User $actor): bool
    {
        return $order->isPlatformSale() && $order->status === OrderStatus::Reserved
            && $this->authorization->allows($actor, OrderPermission::RenewedDirectShip, $order)
            && app(RenewedQcRequirement::class)->orderHasRequiredLine($order);
    }

    private function qcOverrideEvent(Order $order): string
    {
        return $order->web_sales_channel !== null
            ? 'web_sales.renewed_direct_shipped_qc_override'
            : 'order.platform_renewed_direct_shipped_qc_override';
    }

    /** A distinct capability; normal fulfillment never receives an implicit QC exception. */
    public function fulfillRenewedDirect(Order $order, string $idempotencyKey, User $actor, string $reason, string $source, ?array $preallocatedReferences = null): Order
    {
        $override = Validator::make(['reason' => trim($reason), 'source' => $source], [
            'reason' => ['required', 'string', 'min:5', 'max:2000'], 'source' => ['required', 'in:web,mobile'],
        ])->validate();

        return $this->fulfillCore($order, $idempotencyKey, $actor, function (Order $candidate) use ($actor): void {
            $this->authorization->authorize($actor, OrderPermission::Fulfill, $candidate);
            $this->authorization->authorizeRenewedDirectShip($actor, $candidate);
        }, $preallocatedReferences, $override);
    }

    private function assertQcOverrideReplay(?array $override, OrderFulfillment $fulfillment): void
    {
        if ($override !== null && ! ActivityLog::query()->where('event', $this->qcOverrideEvent($fulfillment->order))
            ->where('subject_type', (new Order)->getMorphClass())->where('subject_id', $fulfillment->order_id)
            ->where('properties->idempotency_key', $fulfillment->idempotency_key)->exists()) {
            throw ValidationException::withMessages(['idempotency_key' => 'This Order was already shipped through a different workflow. Open the existing shipment; it cannot be recorded as a QC override.']);
        }
    }

    /** @param  \Closure(Order): void  $authorize */
    private function fulfillCore(Order $order, string $idempotencyKey, User $actor, \Closure $authorize, ?array $preallocatedReferences = null, ?array $qcOverride = null): Order
    {
        $authorize($order);

        if ($existing = OrderFulfillment::query()->where('idempotency_key', $idempotencyKey)->first()) {
            if ($existing->order_id !== $order->id) {
                throw ValidationException::withMessages(['idempotency_key' => 'This shipment key belongs to a different Order.']);
            }

            $this->assertQcOverrideReplay($qcOverride, $existing);

            return $existing->order->load(['items.reservations', 'items.upgradeSelection.execution', 'items.fulfillmentItem.upgradeExecution', 'fulfillment.items', 'statusEvents']);
        }

        Validator::make(['idempotency_key' => $idempotencyKey], ['idempotency_key' => ['required', 'uuid']])->validate();
        $items = $order->items()->with('upgradeSelection')->orderBy('line_number')->get();
        $refs = $preallocatedReferences ?? $this->allocateFulfillmentReferences($order, $items);
        $fulfillmentReference = $refs['fulfillment_reference'];
        $movementReferences = collect($refs['movement_references']);
        $postingKeys = collect($refs['posting_keys']);
        $upgradeMovementReferences = $refs['upgrade_movement_references'];
        $upgradePostingKeys = $refs['upgrade_posting_keys'];
        $upgradeExecutionKeys = $refs['upgrade_execution_keys'];

        try {
            return DB::transaction(function () use ($order, $idempotencyKey, $actor, $fulfillmentReference, $movementReferences, $postingKeys, $upgradeMovementReferences, $upgradePostingKeys, $upgradeExecutionKeys, $authorize, $qcOverride): Order {
                $order = Order::query()->lockForUpdate()->findOrFail($order->id);
                $authorize($order);

                if ($existing = OrderFulfillment::query()->where('idempotency_key', $idempotencyKey)->first()) {
                    if ($existing->order_id !== $order->id) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This shipment key belongs to a different Order.']);
                    }

                    $this->assertQcOverrideReplay($qcOverride, $existing);

                    return $existing->order->load(['items.reservations', 'items.upgradeSelection.execution', 'items.fulfillmentItem.upgradeExecution', 'fulfillment.items', 'statusEvents']);
                }

                if ($order->status !== OrderStatus::Reserved) {
                    throw new InvalidOrderTransitionException('Only a fully Reserved Order can be shipped.');
                }

                $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($order->warehouse_id);
                $platform = $order->marketplace_platform_id === null ? null : MarketplacePlatform::query()->lockForUpdate()->findOrFail($order->marketplace_platform_id);

                $this->locations->assertSelectable($warehouse, $platform);
                if ($this->responsibilities->requiresScope($actor)) {
                    ResponsibilityAssignment::query()->active()->where('employee_id', $actor->employee->id)->lockForUpdate()->get();
                }

                $items = $order->items()->with(['reservation', 'componentReservations', 'upgradeSelection'])->orderBy('line_number')->lockForUpdate()->get();
                $manualLines = $order->manualSourcingLines()->lockForUpdate()->get()->keyBy('order_item_id');

                if ($items->isEmpty() || $items->contains(fn (OrderItem $item): bool => $item->reservation === null && $manualLines->get($item->id)?->source_mode !== 'supplier_direct')) {
                    throw new InvalidOrderTransitionException('Every Order Item must have its linked active reservation before shipping.');
                }

                foreach ($items as $item) {
                    if ($manualLines->get($item->id)?->source_mode === 'supplier_direct' && $item->reservation === null) {
                        continue;
                    }
                    if (! $this->responsibilities->canAccessProduct($actor, $item->product_id, $platform?->id, $warehouse->id)) {
                        throw ValidationException::withMessages(['items' => 'A Product is outside your active Responsibility Assignments.']);
                    }
                }

                $order->setRelation('warehouse', $warehouse);
                $qcReadiness = app(RenewedQcDispatchService::class)->assertCanShip($order, $actor, directOverride: $qcOverride !== null);
                $this->upgrades->lockFulfillmentInventories($order->setRelation('items', $items));

                $fulfillment = OrderFulfillment::query()->create([
                    'reference' => $fulfillmentReference,
                    'order_id' => $order->id,
                    'movement_group' => (string) Str::uuid(),
                    'idempotency_key' => $idempotencyKey,
                    'fulfilled_by_user_id' => $actor->id,
                    'fulfilled_at' => now(),
                ]);
                $quantity = 0;

                foreach ($items as $item) {
                    if ($manualLines->get($item->id)?->source_mode === 'supplier_direct' && $item->reservation === null) {
                        $sourcingLine = $manualLines->get($item->id);
                        $receiptItem = $sourcingLine->purchaseReceipt?->items()
                            ->where('product_id', $item->product_id)
                            ->sole();
                        if ($receiptItem === null || $receiptItem->accepted_quantity !== $item->ordered_quantity) {
                            throw ValidationException::withMessages(['items' => 'Direct fulfilment requires an exact, posted supplier receipt for every sold unit.']);
                        }
                        $inventory = ProductInventory::query()
                            ->where('product_id', $item->product_id)
                            ->where('warehouse_id', $order->warehouse_id)
                            ->lockForUpdate()
                            ->firstOrFail();
                        $unitCost = (string) $receiptItem->inventory_unit_cost;
                        OrderFulfillmentItem::query()->create([
                            'order_fulfillment_id' => $fulfillment->id,
                            'order_item_id' => $item->id,
                            'product_inventory_id' => $inventory->id,
                            'product_id' => $item->product_id,
                            'warehouse_id' => $order->warehouse_id,
                            'quantity' => $item->ordered_quantity,
                            'inventory_unit_cost' => $unitCost,
                            'cogs_total' => bcmul($unitCost, (string) $item->ordered_quantity, 4),
                            'posting_key' => $postingKeys[$item->id],
                            'created_at' => now(),
                        ]);
                        // Supplier-direct units never pass through physical warehouse custody.
                        // Their original receipt cost is snapshotted for COGS and Customer Returns.
                        $quantity += $item->ordered_quantity;

                        continue;
                    }
                    $fulfillmentItem = $this->inventory->fulfillOrderItem(
                        $item->setRelation('order', $order),
                        $fulfillment,
                        $actor,
                        $movementReferences[$item->id],
                        $postingKeys[$item->id],
                        $item->reservation,
                    );
                    if ($item->upgradeSelection !== null) {
                        $this->upgrades->execute(
                            $item->upgradeSelection,
                            $fulfillmentItem,
                            $actor,
                            $upgradeExecutionKeys[$item->id],
                            $upgradeMovementReferences[$item->id] ?? [],
                            $upgradePostingKeys[$item->id] ?? [],
                            false,
                        );
                    }
                    $quantity += $item->ordered_quantity;
                }

                $order->forceFill(['status' => OrderStatus::Fulfilled])->save();
                $this->timeline($order, OrderStatus::Reserved, OrderStatus::Fulfilled, $actor, null, [
                    'item_count' => $items->count(),
                    'fulfilled_quantity' => $quantity,
                    'direct' => false,
                ]);
                $this->activity->log('order.fulfilled', $actor, $order, [
                    'order_reference' => $order->reference,
                    'fulfillment_reference' => $fulfillment->reference,
                    'item_count' => $items->count(),
                    'fulfilled_quantity' => $quantity,
                    'used_reservations' => true,
                ]);
                if ($qcOverride !== null) {
                    $this->activity->log($this->qcOverrideEvent($order), $actor, $order, [
                        'order_id' => $order->id, 'order_reference' => $order->reference,
                        'fulfillment_id' => $fulfillment->id, 'fulfillment_reference' => $fulfillment->reference,
                        'idempotency_key' => $idempotencyKey, 'employee_id' => $actor->employee->id,
                        'user_id' => $actor->id, 'reason' => $qcOverride['reason'], 'source' => $qcOverride['source'],
                        'shipped_at' => now()->utc()->toIso8601String(), 'qc_readiness' => $qcReadiness,
                        'items' => $items->map(fn (OrderItem $item): array => [
                            'order_item_id' => $item->id, 'product_id' => $item->product_id,
                            'sku' => $item->sku, 'product' => $item->product_name, 'quantity' => $item->ordered_quantity,
                        ])->values()->all(),
                    ] + ($order->isPlatformSale() ? [
                        'marketplace_platform_id' => $platform->id, 'marketplace_name' => $platform->name,
                        'marketplace_code' => $platform->code,
                    ] : []));
                }

                return $order->load(['items.reservations', 'items.upgradeSelection.execution', 'items.fulfillmentItem.upgradeExecution', 'fulfillment.items', 'statusEvents']);
            }, 5);
        } catch (QueryException $exception) {
            // A concurrent retry with the same key may collide on databases
            // without row-level SELECT ... FOR UPDATE support (notably SQLite).
            // Wait briefly for the winning transaction to commit, then return
            // only a committed fulfillment for this exact Order/key pair.
            $existing = null;
            $deadline = microtime(true) + 5;
            do {
                try {
                    $existing = OrderFulfillment::query()->where('idempotency_key', $idempotencyKey)->first();
                } catch (QueryException) {
                    // The competing SQLite transaction may still own the write lock.
                }

                if ($existing !== null || microtime(true) >= $deadline) {
                    break;
                }

                usleep(50_000);
            } while (true);

            if (! $existing) {
                throw $exception;
            }
            if ($existing->order_id !== $order->id) {
                throw ValidationException::withMessages(['idempotency_key' => 'This shipment key belongs to a different Order.']);
            }

            $this->assertQcOverrideReplay($qcOverride, $existing);

            return $existing->order->load(['items.reservations', 'items.upgradeSelection.execution', 'items.fulfillmentItem.upgradeExecution', 'fulfillment.items', 'statusEvents']);
        }
    }

    /** @param Collection<int, OrderItem> $items */
    private function allocateFulfillmentReferences(Order $order, Collection $items): array
    {
        $year = (int) $order->order_date->format('Y');
        $movementReferences = $items->mapWithKeys(fn (OrderItem $item): array => [$item->id => $this->references->nextStockMovementReference()])->all();
        $postingKeys = $items->mapWithKeys(fn (OrderItem $item): array => [$item->id => (string) Str::uuid()])->all();
        $upgradeMovementReferences = [];
        $upgradePostingKeys = [];
        $upgradeExecutionKeys = [];
        foreach ($items as $item) {
            if ($item->upgradeSelection === null) {
                continue;
            }
            $upgradeExecutionKeys[$item->id] = (string) Str::uuid();
            foreach ($item->upgradeSelection->recipe_snapshot['lines'] ?? [] as $line) {
                if (! in_array($line['operation'], ['install', 'remove_and_return', 'remove_as_damaged'], true)) {
                    continue;
                }
                $lineId = (int) $line['upgrade_recipe_line_id'];
                $upgradeMovementReferences[$item->id][$lineId] = $this->references->nextStockMovementReference();
                $upgradePostingKeys[$item->id][$lineId] = (string) Str::uuid();
            }
        }

        return [
            'fulfillment_reference' => $this->references->nextOrderFulfillmentReference($year),
            'movement_references' => $movementReferences,
            'posting_keys' => $postingKeys,
            'upgrade_movement_references' => $upgradeMovementReferences,
            'upgrade_posting_keys' => $upgradePostingKeys,
            'upgrade_execution_keys' => $upgradeExecutionKeys,
        ];
    }

    public function cancellationBlockReason(Order $order): ?string
    {
        if ($order->web_sales_channel === null) {
            return in_array($order->status, [OrderStatus::Draft, OrderStatus::Reserved], true)
                ? null : 'Only Draft or Reserved Orders can be cancelled before fulfilment.';
        }

        if (! in_array($order->status, [OrderStatus::Draft, OrderStatus::Reserved, OrderStatus::PendingReview, OrderStatus::Confirmed], true)) {
            return 'Only unshipped Web Sales can be cancelled.';
        }

        if ($order->delivered_at !== null || $order->fulfillment()->exists() || $order->taxInvoices()->exists()
            || OrderLineFulfillment::query()->where('order_id', $order->id)->exists()
            || $order->items()->whereHas('fulfillmentItem')->exists()
            || ManualSourcingShipmentPosting::query()->where('order_id', $order->id)->exists()) {
            return 'Shipment, delivery or Tax Invoice records already exist. Use the appropriate correction or return workflow.';
        }

        if (QcOrderAssignment::query()->where('order_id', $order->id)->active()->exists()
            || StockRequest::query()->where('order_id', $order->id)->whereIn('status', ['pending', 'partially_approved', 'approved'])->exists()) {
            return 'Resolve active QC assignments or linked Stock Requests before cancelling this Web Sale.';
        }

        if ($order->manualSourcingLines()->where(function ($query): void {
            $query->whereNotIn('status', [ManualSourcingStatus::PendingSourcing->value, ManualSourcingStatus::Cancelled->value])
                ->orWhereNotNull('purchase_id')->orWhereNotNull('purchase_receipt_id')
                ->orWhereNotNull('receipt_confirmed_at')->orWhereNotNull('fulfilled_at')
                ->orWhereHas('receiptEvents')->orWhereHas('supplierDirectDeliveries');
        })->exists()) {
            return 'Sourcing purchases, receipts or delivery records require separate review before cancellation.';
        }

        return null;
    }

    public function cancel(Order $order, CancelOrderData $data, User $actor): Order
    {
        $this->authorization->authorizeWebMutation($actor, $order, WebSalesPermission::View);
        if ($order->status === OrderStatus::Cancelled && $order->cancellation_idempotency_key === $data->idempotencyKey) {
            $this->authorization->authorize($actor, OrderPermission::View, $order);

            return $order->load(['items.reservations', 'items.upgradeSelection', 'statusEvents']);
        }

        $this->authorization->authorize($actor, OrderPermission::Cancel, $order);
        if ($order->web_sales_channel !== null) {
            app(WebSalesAuthorization::class)->authorize($actor, WebSalesPermission::Cancel, $order);
        }
        $reason = trim($data->reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'A cancellation reason is required and may not exceed 2000 characters.']);
        }

        $reservations = $order->items()->with('reservations')->get()->flatMap->reservations
            ->filter(fn ($reservation) => $reservation?->status?->value === 'active');
        $movementReferences = $reservations->mapWithKeys(fn (InventoryReservation $reservation): array => [$reservation->id => $this->references->nextStockMovementReference()]);
        $releaseKeys = $reservations->mapWithKeys(fn (InventoryReservation $reservation): array => [$reservation->id => (string) Str::uuid()]);

        return DB::transaction(function () use ($order, $data, $actor, $reason, $movementReferences, $releaseKeys): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->authorization->authorizeWebMutation($actor, $order, WebSalesPermission::View);

            if ($order->status === OrderStatus::Cancelled && $order->cancellation_idempotency_key === $data->idempotencyKey) {
                $this->authorization->authorize($actor, OrderPermission::View, $order);

                return $order->load(['items.reservations', 'items.upgradeSelection', 'statusEvents']);
            }

            $this->authorization->authorize($actor, OrderPermission::Cancel, $order);

            if ($order->web_sales_channel !== null) {
                app(WebSalesAuthorization::class)->authorize($actor, WebSalesPermission::Cancel, $order);
                $order->manualSourcingLines()->lockForUpdate()->get();
            }
            if ($blocked = $this->cancellationBlockReason($order)) {
                throw new InvalidOrderTransitionException($blocked);
            }

            $from = $order->status;
            $movementGroup = (string) Str::uuid();
            $reservations = $order->items()->with('reservations')->get()->flatMap->reservations;

            $releasedCount = 0;

            foreach ($reservations as $reservation) {
                if ($reservation->status?->value !== 'active') {
                    continue;
                }

                if (! isset($movementReferences[$reservation->id], $releaseKeys[$reservation->id])) {
                    throw new InvalidOrderTransitionException('Reservations changed during cancellation. Reload and try again.');
                }

                $this->inventory->releaseOrderReservation(
                    $reservation,
                    $actor,
                    $movementReferences[$reservation->id],
                    $releaseKeys[$reservation->id],
                    $movementGroup,
                    $reason,
                );
                $releasedCount++;
            }

            if ($order->web_sales_channel !== null) {
                foreach ($order->manualSourcingLines()->where('status', ManualSourcingStatus::PendingSourcing->value)->lockForUpdate()->get() as $line) {
                    $line->forceFill(['status' => ManualSourcingStatus::Cancelled])->save();
                    $this->activity->log('web_sales.manual_sourcing_cancelled', $actor, $line, [
                        'order_id' => $order->id,
                        'reason' => $reason,
                    ]);
                }
            }

            $order->forceFill([
                'status' => OrderStatus::Cancelled,
                'cancelled_by_user_id' => $actor->id,
                'cancellation_idempotency_key' => $data->idempotencyKey,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ])->save();
            $this->timeline($order, $from, OrderStatus::Cancelled, $actor, $reason);
            $this->activity->log('order.cancelled', $actor, $order, [
                'order_reference' => $order->reference,
                'released_reservation_count' => $releasedCount,
                'reason_recorded' => true,
            ]);

            return $order->load(['items.reservations', 'items.upgradeSelection', 'statusEvents']);
        }, 5);
    }

    /**
     * @param  array<int, array<int, int>>|null  $exactAllocationSourcesByItemId
     * @param  (\Closure(Order, Collection<int, OrderItem>): void)|null  $afterReserved
     */
    /** @return array{reservation_references:array<int,string>,movement_references:array<int,string>,posting_keys:array<int,string>,upgrade_plans:array<int,mixed>,component_reservation_references:array<int,array<int,string>>,component_movement_references:array<int,array<int,string>>,component_posting_keys:array<int,array<int,string>>} */
    public function preallocateReservationReferences(Order $order): array
    {
        $items = $order->items()->with('upgradeSelection')->orderBy('line_number')->get();
        $reservationReferences = $items->mapWithKeys(fn (OrderItem $item): array => [$item->id => $this->references->nextInventoryReservationReference()])->all();
        $movementReferences = $items->mapWithKeys(fn (OrderItem $item): array => [$item->id => $this->references->nextStockMovementReference()])->all();
        $postingKeys = $items->mapWithKeys(fn (OrderItem $item): array => [$item->id => (string) Str::uuid()])->all();
        $upgradePlans = [];
        $componentReservationReferences = [];
        $componentMovementReferences = [];
        $componentPostingKeys = [];
        foreach ($items as $item) {
            if ($item->upgradeSelection === null) {
                continue;
            }
            $plan = $this->upgradePlanning->planFromSelection($item->upgradeSelection);
            $upgradePlans[$item->id] = $plan;
            foreach ($plan->installLines() as $line) {
                $lineId = (int) $line['upgrade_recipe_line_id'];
                $componentReservationReferences[$item->id][$lineId] = $this->references->nextInventoryReservationReference();
                $componentMovementReferences[$item->id][$lineId] = $this->references->nextStockMovementReference();
                $componentPostingKeys[$item->id][$lineId] = (string) Str::uuid();
            }
        }

        return compact('reservationReferences', 'movementReferences', 'postingKeys', 'upgradePlans', 'componentReservationReferences', 'componentMovementReferences', 'componentPostingKeys');
    }

    public function reserveDraft(Order $order, User $actor, ?array $exactAllocationSourcesByItemId = null, ?User $scopeActor = null, ?\Closure $afterReserved = null, ?array $preallocatedReferences = null, bool $authorizeExactSources = false): Order
    {
        $this->authorization->authorize($actor, OrderPermission::Reserve, $order);
        $items = $order->items()->with('upgradeSelection')->orderBy('line_number')->get();
        $refs = $preallocatedReferences ?? $this->preallocateReservationReferences($order);
        $reservationReferences = collect($refs['reservationReferences']);
        $movementReferences = collect($refs['movementReferences']);
        $postingKeys = collect($refs['postingKeys']);
        $upgradePlans = $refs['upgradePlans'];
        $componentReservationReferences = $refs['componentReservationReferences'];
        $componentMovementReferences = $refs['componentMovementReferences'];
        $componentPostingKeys = $refs['componentPostingKeys'];

        return DB::transaction(function () use ($order, $actor, $exactAllocationSourcesByItemId, $scopeActor, $afterReserved, $reservationReferences, $movementReferences, $postingKeys, $upgradePlans, $componentReservationReferences, $componentMovementReferences, $componentPostingKeys, $authorizeExactSources): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->authorization->authorize($actor, OrderPermission::Reserve, $order);
            $scopeActor ??= $actor;

            if (! in_array($order->status, [OrderStatus::Draft, OrderStatus::PendingReview], true)) {
                throw new InvalidOrderTransitionException('Only a Draft or pending manual-sourcing Order can be reserved.');
            }

            $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($order->warehouse_id);
            $platform = $order->marketplace_platform_id === null ? null : MarketplacePlatform::query()->lockForUpdate()->findOrFail($order->marketplace_platform_id);

            $this->locations->assertSelectable($warehouse, $platform);

            if ($this->responsibilities->requiresScope($scopeActor)) {
                ResponsibilityAssignment::query()->active()->where('employee_id', $scopeActor->employee->id)->lockForUpdate()->get();
            }

            $items = $order->items()->with('upgradeSelection')->orderBy('line_number')->lockForUpdate()->get();
            if ($authorizeExactSources && $exactAllocationSourcesByItemId !== null) {
                if (! app(InventoryAllocationService::class)->canSelectOrderSources($actor)) {
                    throw new AuthorizationException;
                }
                if (array_diff(array_keys($exactAllocationSourcesByItemId), $items->modelKeys()) !== []) {
                    throw ValidationException::withMessages(['items' => 'Select stock sources only for lines of this saved Order.']);
                }
            }
            $manualLines = $order->manualSourcingLines()->lockForUpdate()->get()->keyBy('order_item_id');
            // Supplier-direct lines are fulfilled by the atomic manual-sourcing
            // shipment transaction and must never reserve warehouse stock.
            $physicalItems = $items->reject(fn (OrderItem $item): bool => $manualLines->get($item->id)?->source_mode === 'supplier_direct');
            $unreservedItems = $physicalItems->reject(function (OrderItem $item) use ($order): bool {
                $reservation = $item->reservation()->lockForUpdate()->first();
                if ($reservation === null || $reservation->status->value === 'released') {
                    if ($reservation !== null && $reservation->allocationLines()->where('status', 'reserved')->exists()) {
                        throw ValidationException::withMessages(['items' => 'Released reservation attribution is inconsistent. Owner reconciliation is required.']);
                    }
                    if ($item->fulfillmentItem()->exists() || $item->allocationConsumptionEvents()->exists()) {
                        throw ValidationException::withMessages(['items' => 'This line already records stock consumption. Owner reconciliation is required before shipment; stock cannot be deducted again.']);
                    }

                    return false;
                }
                if ($reservation->status->value !== 'active' || $reservation->quantity !== $item->ordered_quantity
                    || $reservation->product_id !== $item->product_id || $reservation->warehouse_id !== $order->warehouse_id
                    || (int) $reservation->allocationLines()->where('status', 'reserved')->sum('quantity') !== $item->ordered_quantity) {
                    throw ValidationException::withMessages(['items' => 'Existing reservation evidence is inconsistent. Owner reconciliation is required.']);
                }

                return true;
            });

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Add at least one Product before reserving.']);
            }

            $inventories = ProductInventory::query()
                ->where('warehouse_id', $warehouse->id)
                ->whereIn('product_id', $physicalItems->pluck('product_id'))
                ->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');

            $requiredByProduct = $unreservedItems->groupBy('product_id')->map(fn ($group): int => (int) $group->sum('ordered_quantity'));
            foreach ($requiredByProduct as $productId => $requiredQuantity) {
                $product = Product::query()->products()->lockForUpdate()->findOrFail((int) $productId);
                $inventory = $inventories->get((int) $productId);

                if ($product->status !== ProductStatus::Active || $inventory === null || $inventory->sellableQuantity() < $requiredQuantity) {
                    throw ValidationException::withMessages(['items' => $this->stockError($product, $warehouse, $inventory)]);
                }
            }
            foreach ($items as $item) {
                $manualLine = $manualLines->get($item->id);
                if ($manualLine?->source_mode === 'supplier_direct') {
                    if (! in_array($manualLine->status?->value, ['supplier_direct_fulfilled', 'ready_for_allocation'], true)) {
                        throw ValidationException::withMessages(['items' => 'Supplier-direct lines require verified delivery before reservation.']);
                    }

                    continue;
                }
                if ($manualLine !== null && $manualLine->status?->value !== 'ready_for_allocation') {
                    throw ValidationException::withMessages(['items' => 'Manual warehouse lines require a fully confirmed GRN before reservation.']);
                }
                $product = Product::query()->products()->lockForUpdate()->findOrFail($item->product_id);
                if (! $this->responsibilities->canAccessProduct($scopeActor, $item->product_id, $platform?->id, $warehouse->id)) {
                    throw ValidationException::withMessages(['items' => 'A Product is outside your active Responsibility Assignments.']);
                }
                if ($item->upgradeSelection !== null) {
                    $this->upgradePlanning->assertSelectionCurrent($item->upgradeSelection);
                }
            }
            $allocationAssignments = [];
            foreach ($requiredByProduct as $productId => $requiredQuantity) {
                $allocation = $this->allocations->lockAndAssert($scopeActor, $inventories->get((int) $productId), $platform?->id, (int) $requiredQuantity);
                $allocationAssignments[(int) $productId] = $allocation['assignment_id'] ?? null;
            }
            $this->upgrades->assertInstallStock(array_values($upgradePlans), $warehouse->id);

            $movementGroup = (string) Str::uuid();
            $quantity = 0;

            foreach ($unreservedItems as $item) {
                $sources = $exactAllocationSourcesByItemId[$item->id] ?? null;
                $recordedSources = false;
                if ($order->web_sales_channel !== null && $manualLines->isNotEmpty() && $manualLines->get($item->id) === null && $sources === null) {
                    $sources = $item->stock_source_snapshot['accounts'] ?? null;
                    if (! is_array($sources) || $sources === []) {
                        throw ValidationException::withMessages(['items' => 'This mixed Web Sale has no recorded stock source for '.$item->sku.'. Owner-approved sourcing reconciliation is required.']);
                    }
                    app(InventoryAllocationService::class)->assertOrderSources($inventories->get($item->product_id), $sources, $item->ordered_quantity, $actor);
                    $recordedSources = true;
                }
                $this->inventory->reserveOrderItem(
                    $item->setRelation('order', $order),
                    $actor,
                    $reservationReferences[$item->id],
                    $movementReferences[$item->id],
                    $postingKeys[$item->id],
                    $movementGroup,
                    $allocationAssignments[$item->product_id] ?? null,
                    $sources,
                    $authorizeExactSources || $recordedSources,
                );
                if ($item->upgradeSelection !== null) {
                    $this->upgrades->reserveComponents(
                        $item->upgradeSelection,
                        $upgradePlans[$item->id],
                        $actor,
                        $componentReservationReferences[$item->id] ?? [],
                        $componentMovementReferences[$item->id] ?? [],
                        $componentPostingKeys[$item->id] ?? [],
                        $movementGroup,
                    );
                }
                $quantity += $item->ordered_quantity;
            }

            $order->forceFill(['status' => OrderStatus::Reserved, 'reserved_by_user_id' => $actor->id, 'reserved_at' => now()])->save();
            if ($afterReserved !== null) {
                $afterReserved($order, $items);
            }
            $this->timeline($order, $order->getRawOriginal('status') === OrderStatus::PendingReview->value ? OrderStatus::PendingReview : OrderStatus::Draft, OrderStatus::Reserved, $actor, null, ['item_count' => $items->count(), 'total_quantity' => $quantity]);
            $this->activity->log('order.reserved', $actor, $order, [
                'order_reference' => $order->reference,
                'item_count' => $items->count(),
                'reserved_quantity' => $quantity,
            ]);

            return $order->load(['items.reservations', 'items.upgradeSelection', 'statusEvents']);
        }, 5);
    }

    /** @return array<string, mixed> */
    private function validate(SaveAndReserveOrderData $data, User $actor, ?Order $existing = null): array
    {
        $items = array_map(fn (OrderItemData $item): array => [
            'product_id' => $item->productId,
            'quantity' => $item->quantity,
            'selling_price' => trim($item->sellingPrice),
            'discount_total' => trim($item->discountTotal),
            'vat_rate' => trim($item->vatRate),
            'notes' => $item->notes,
            'sales_configuration_id' => $item->salesConfigurationId,
            'upgrade_recipe_id' => $item->upgradeRecipeId,
        ], $data->items);
        $externalNumber = $data->externalOrderNumber === null ? null : trim($data->externalOrderNumber);
        $externalHash = $this->externalIdentity->hash($data->platformId, $externalNumber);
        $handledBy = $data->handledByEmployeeId ?? $existing?->handled_by_employee_id ?? $actor->employee?->id;
        $validated = Validator::make([
            ...app(MarketplaceInvoiceMetadata::class)->forOrder($data),
            'warehouse_id' => $data->warehouseId,
            'marketplace_platform_id' => $data->platformId,
            'external_order_number' => $externalNumber === '' ? null : $externalNumber,
            'external_identity_hash' => $externalHash,
            'web_sales_channel' => $data->webSalesChannel,
            'customer_name' => $data->customerName === null ? null : trim($data->customerName),
            'customer_phone' => $data->customerPhone === null ? null : trim($data->customerPhone),
            'customer_address' => $data->customerAddress === null ? null : trim($data->customerAddress),
            'delivery_type' => $data->deliveryType,
            'courier_name' => $data->courierName === null ? null : trim($data->courierName),
            'tracking_number' => $data->trackingNumber === null ? null : trim($data->trackingNumber),
            'order_date' => $data->orderDate,
            'handled_by_employee_id' => $handledBy,
            'notes' => $data->notes === null ? null : trim($data->notes),
            'idempotency_key' => $data->idempotencyKey,
            'items' => $items,
        ], [
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'marketplace_platform_id' => ['nullable', 'integer', 'exists:marketplace_platforms,id'],
            'external_order_number' => ['nullable', 'string', 'max:255'],
            'external_identity_hash' => ['nullable', 'string', 'size:64'],
            'web_sales_channel' => ['nullable', 'in:website,whatsapp,walk_in,other'],
            'customer_name' => ['nullable', 'required_with:web_sales_channel', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'required_with:web_sales_channel', 'string', 'max:40', 'regex:/^\+?[0-9][0-9\s().-]{5,39}$/'],
            'customer_address' => ['nullable', 'string', 'max:2000'],
            'invoice_customer_name' => ['nullable', 'string', 'max:255'],
            'invoice_customer_address' => ['nullable', 'string', 'max:2000'],
            'invoice_customer_trn' => ['nullable', 'string', 'regex:/^[0-9]{15}$/'],
            'invoice_descriptions' => ['array'],
            'invoice_descriptions.*' => ['nullable', 'string', 'max:2000'],
            'delivery_type' => ['nullable', 'required_with:web_sales_channel', 'in:courier,shop_pickup'],
            'courier_name' => ['nullable', 'required_if:delivery_type,courier', 'string', 'max:100'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'order_date' => ['required', 'date'],
            'handled_by_employee_id' => ['required', 'integer', 'exists:employees,id'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'idempotency_key' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'items.*.selling_price' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/'],
            'items.*.discount_total' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/'],
            'items.*.vat_rate' => ['required', 'regex:/^\d{1,3}(?:\.\d{1,4})?$/'],
            'items.*.notes' => ['nullable', 'string', 'max:2000'],
            'items.*.sales_configuration_id' => ['nullable', 'integer', 'required_with:items.*.upgrade_recipe_id', 'exists:sales_configurations,id'],
            'items.*.upgrade_recipe_id' => ['nullable', 'integer', 'required_with:items.*.sales_configuration_id', 'exists:upgrade_recipes,id'],
        ])->after(function ($validator) use ($data, $actor, $handledBy, $externalHash, $existing): void {
            $warehouse = Warehouse::query()->find($data->warehouseId);
            $platform = $data->platformId === null ? null : MarketplacePlatform::query()->find($data->platformId);
            $employee = Employee::query()->find($handledBy);

            if ($externalHash !== null && ($warning = $this->externalIdentity->warning($data->platformId, $data->externalOrderNumber, $actor, $existing?->id)) !== null) {
                $validator->errors()->add('external_order_number', $warning);
            }

            if ($warehouse === null || ! $this->locations->isSelectable($warehouse, $platform)) {
                $validator->errors()->add('warehouse_id', 'Select an active Fulfilled From location available for this Platform.');
            }
            if ($platform !== null && $platform->status !== true) {
                $validator->errors()->add('marketplace_platform_id', 'Select an active Platform.');
            }
            if ($employee?->status !== true) {
                $validator->errors()->add('handled_by_employee_id', 'Handled By must be an active Employee.');
            }
            if (! in_array($actor->employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin], true)
                && $handledBy !== ($existing?->handled_by_employee_id ?? $actor->employee?->id)) {
                $validator->errors()->add('handled_by_employee_id', 'The selling employee must remain the original handler. Only Owner/Admin may assign another handler.');
            }
            foreach ($data->items as $index => $item) {
                if ($item->allocationSources !== null && ! app(InventoryAllocationService::class)->canSelectOrderSources($actor)) {
                    $validator->errors()->add("items.{$index}.allocation_sources", 'You are not authorized to select Stock Sources manually. ERP uses your authorized allocation automatically. Request additional stock through Stock Request.');
                }
                if (! $this->responsibilities->canAccessProduct($actor, $item->productId, $data->platformId, $data->warehouseId)) {
                    $validator->errors()->add("items.{$index}.product_id", 'This Product is outside your active Responsibility Assignments.');
                }
            }
        })->validate();

        return $validated;
    }

    private function stockError(?Product $product, Warehouse $location, ?ProductInventory $inventory): string
    {
        $sellable = $inventory?->sellableQuantity() ?? 0;
        $productLabel = $product?->sku ?? 'This Product';

        return "Only {$sellable} sellable units of {$productLabel} are available at {$location->name}.";
    }

    /** @param array<string, mixed> $context */
    private function timeline(Order $order, ?OrderStatus $from, OrderStatus $to, User $actor, ?string $reason = null, array $context = []): void
    {
        OrderStatusEvent::query()->create([
            'order_id' => $order->id,
            'from_status' => $from,
            'to_status' => $to,
            'actor_user_id' => $actor->id,
            'reason' => $reason,
            'context' => $context === [] ? null : $context,
            'created_at' => now(),
        ]);
    }
}
