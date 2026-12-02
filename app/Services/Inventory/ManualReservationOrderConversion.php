<?php

namespace App\Services\Inventory;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationStatus;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Exceptions\InventoryInvariantException;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderStatusEvent;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Orders\OrderService;
use App\Services\ReferenceSequenceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManualReservationOrderConversion
{
    public function eligible(User $actor, InventoryReservation $reservation): bool
    {
        return $reservation->converted_order_id === null
            && $reservation->status === InventoryReservationStatus::Active
            && app(ManualStockReservationService::class)->isManual($reservation)
            && $this->authorized($actor, $reservation)
            && $this->sourcesEligible($actor, $reservation);
    }

    public function eligibleForShipment(User $actor, InventoryReservation $reservation): bool
    {
        return $this->eligible($actor, $reservation)
            && app(OrderAuthorization::class)->allows($actor, OrderPermission::Fulfill);
    }

    private function sourcesEligible(User $actor, InventoryReservation $reservation): bool
    {
        $lines = $reservation->allocationLines()->where('status', 'reserved')->with('account')->get();

        return $lines->sum('quantity') === $reservation->quantity
            && $lines->every(fn ($line) => app(InventoryAllocationService::class)->canConsumeFromAccount($actor, $line->account, $reservation->inventory));
    }

    private function authorized(User $actor, InventoryReservation $reservation): bool
    {
        $orders = app(OrderAuthorization::class);

        return app(ManualStockReservationService::class)->canView($actor, $reservation)
            && app(InventoryAuthorization::class)->allows($actor, InventoryPermission::Reserve, $reservation->inventory)
            && collect([OrderPermission::Create, OrderPermission::Reserve, OrderPermission::View, OrderPermission::ViewSellingPrice, OrderPermission::EditSellingPrice])
                ->every(fn ($permission) => $orders->allows($actor, $permission));
    }

    public function convert(int $id, User $actor, ?string $externalOrderNumber = null, ?string $sellingPrice = null, bool $ship = false, array $invoiceMetadata = []): Order
    {
        $invoiceMetadata = Validator::make($invoiceMetadata, [
            'invoice_customer_name' => ['nullable', 'string', 'max:255'],
            'invoice_customer_address' => ['nullable', 'string', 'max:2000'],
            'invoice_description' => ['nullable', 'string', 'max:2000'],
        ])->validate();
        $reservation = InventoryReservation::query()->findOrFail($id);
        throw_unless($this->authorized($actor, $reservation), AuthorizationException::class);
        if ($ship) {
            app(OrderAuthorization::class)->authorize($actor, OrderPermission::Fulfill);
        }
        $date = $reservation->reservation_date?->toDateString() ?? $reservation->reserved_at->toDateString();
        // Durable reference allocation stays outside the business transaction.
        $reference = $reservation->converted_order_id === null
            ? app(ReferenceSequenceService::class)->nextSalesOrderReference((int) substr($date, 0, 4)) : null;
        $key = (string) Str::uuid();
        $shipmentKey = (string) Str::uuid();
        $shipmentReferences = $ship && $reservation->converted_order_id === null
            ? app(OrderService::class)->preallocatePlainItemFulfillmentReferences($date) : null;

        try {
            return DB::transaction(function () use ($id, $actor, $externalOrderNumber, $sellingPrice, $reference, $key, $date, $ship, $shipmentKey, $shipmentReferences, $invoiceMetadata): Order {
                $locked = InventoryReservation::query()->lockForUpdate()->findOrFail($id);
                throw_unless($this->authorized($actor, $locked), AuthorizationException::class);
                if ($locked->converted_order_id !== null) {
                    $order = Order::query()->findOrFail($locked->converted_order_id);
                    app(OrderAuthorization::class)->authorize($actor, OrderPermission::View, $order);
                    if ($ship) {
                        app(OrderAuthorization::class)->authorize($actor, OrderPermission::Fulfill, $order);
                        if ($order->status !== OrderStatus::Fulfilled || $order->fulfillment === null) {
                            throw ValidationException::withMessages(['reservation' => 'This hold was already converted without shipment. Open the Sales Order and use its authorized shipping workflow.']);
                        }
                    }

                    return $order;
                }
                if (! $this->eligible($actor, $locked)) {
                    throw ValidationException::withMessages(['reservation' => 'Only an active, unconverted manual stock hold can be converted.']);
                }
                $price = $locked->selling_price ?? $sellingPrice;
                $reservedExternalNumber = $locked->external_order_number;
                $externalNumber = $externalOrderNumber ?? $reservedExternalNumber;
                Validator::make(['selling_price' => $price, 'external_order_number' => $externalNumber], [
                    'selling_price' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/'],
                    'external_order_number' => ['nullable', 'string', 'max:255'],
                ])->validate();
                $lines = $locked->allocationLines()->where('status', 'reserved')->with('account')->orderBy('id')->lockForUpdate()->get();
                if ($lines->sum('quantity') !== $locked->quantity || $lines->contains(fn ($line) => ! app(InventoryAllocationService::class)->canConsumeFromAccount($actor, $line->account, $locked->inventory))) {
                    throw ValidationException::withMessages(['reservation' => 'The held allocation sources are not eligible for your Sales Order. Ask an authorized stock holder to review.']);
                }
                $data = new SaveAndReserveOrderData($locked->warehouse_id, $locked->marketplace_platform_id, $externalNumber,
                    $date, $actor->employee->id, 'Converted from reservation '.$locked->reference,
                    [new OrderItemData($locked->product_id, $locked->quantity, $price, invoiceDescription: $invoiceMetadata['invoice_description'] ?? null)], $key,
                    invoiceCustomerName: $invoiceMetadata['invoice_customer_name'] ?? null, invoiceCustomerAddress: $invoiceMetadata['invoice_customer_address'] ?? null);
                // Reuse the exact Sales draft validation, numbering, snapshots and VAT
                // calculator, but supply the already committed sequence reference.
                $order = app(OrderService::class)->saveDraft($data, $actor, preallocatedReference: $reference);
                app(OrderAuthorization::class)->authorize($actor, OrderPermission::Reserve, $order);
                $item = $order->items()->sole();
                $locked->forceFill(['order_item_id' => $item->id, 'converted_order_id' => $order->id,
                    'converted_by_user_id' => $actor->id, 'converted_at' => now(), 'selling_price' => $price,
                    'external_order_number' => $order->external_order_number])->save();
                $order->forceFill(['status' => OrderStatus::Reserved, 'reserved_by_user_id' => $actor->id, 'reserved_at' => $locked->reserved_at])->save();
                OrderStatusEvent::query()->create(['order_id' => $order->id, 'from_status' => OrderStatus::Draft, 'to_status' => OrderStatus::Reserved,
                    'actor_user_id' => $actor->id, 'reason' => 'Existing manual hold adopted', 'context' => ['reservation_id' => $locked->id], 'created_at' => now()]);
                app(ActivityLogger::class)->log('inventory.reservation_converted_to_order', $actor, $locked,
                    ['reservation_reference' => $locked->reference, 'order_id' => $order->id, 'order_reference' => $order->reference, 'quantity' => $locked->quantity,
                        'reserved_external_order_number' => $reservedExternalNumber, 'external_order_number' => $order->external_order_number]);

                if ($ship) {
                    // Only this original plain item is adopted. No reservation is
                    // released/recreated, and all deductions/QC/costing stay in fulfill().
                    $shipmentReferences['movement_references'] = [$item->id => $shipmentReferences['movement_references'][0]];
                    $shipmentReferences['posting_keys'] = [$item->id => $shipmentReferences['posting_keys'][0]];
                    $order = app(OrderService::class)->fulfill($order, $shipmentKey, $actor, $shipmentReferences);
                    app(ActivityLogger::class)->log('inventory.reservation_converted_and_shipped', $actor, $locked,
                        ['order_id' => $order->id, 'order_reference' => $order->reference, 'fulfillment_reference' => $order->fulfillment->reference, 'quantity' => $locked->quantity]);
                }

                return $order->load('items.reservations');
            }, 5);
        } catch (InventoryInvariantException $exception) {
            if (! $ship) {
                throw $exception;
            }
            throw ValidationException::withMessages(['reservation' => $exception->getMessage().' Shipment was not completed; the original manual reservation remains unchanged.']);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['external_order_number' => 'This order identity is already in use. Refresh and review the existing order. No conversion was saved.']);
        }
    }
}
