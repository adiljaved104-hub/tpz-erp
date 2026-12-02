<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Actions\Inventory\ReleaseInventoryReservation;
use App\DTOs\Inventory\ReleaseReservationData;
use App\Enums\InventoryPermission;
use App\Enums\OrderPermission;
use App\Models\InventoryReservation;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\InventoryReadService;
use App\Services\Inventory\ManualReservationOrderConversion;
use App\Services\Inventory\ManualStockReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryReservationController extends MobileController
{
    public function index(Request $request): JsonResponse
    {
        $authorization = app(InventoryAuthorization::class);
        abort_unless($authorization->allows($request->user(), InventoryPermission::View), 403);
        $query = app(InventoryReadService::class)->reservations($request->user())->with([
            'product:id,name,sku',
            'warehouse:id,name,code',
            'inventory:id,product_id,warehouse_id',
            'orderItem.order:id,reference',
        ])->orderByDesc('reserved_at')->orderByDesc('id');

        $term = trim((string) $request->query('q', ''));
        if ($term !== '') {
            $like = '%'.$term.'%';
            $query->where(fn ($reservations) => $reservations->where('reference', 'like', $like)
                ->orWhere('external_order_number', 'like', $like)
                ->orWhereHas('product', fn ($products) => $products->where('sku', 'like', $like)->orWhere('name', 'like', $like))
                ->orWhereHas('warehouse', fn ($warehouses) => $warehouses->where('code', 'like', $like)->orWhere('name', 'like', $like)));
            $request->merge(['q' => null]);
        }

        return $this->page(
            $request,
            $query,
            ['reference'],
            fn (InventoryReservation $reservation): array => $this->present($request, $reservation),
        );
    }

    public function show(Request $request, int $reservation): JsonResponse
    {
        return response()->json(['data' => $this->present($request, $this->readable($request, $reservation), true)]);
    }

    public function release(Request $request, int $reservation): JsonResponse
    {
        $reservation = $this->readable($request, $reservation);
        $data = $request->validate([
            'reason' => 'required|string|max:2000',
            'idempotency_key' => 'required|uuid',
        ]);
        app(ReleaseInventoryReservation::class)->handle(
            $reservation,
            new ReleaseReservationData($data['reason'], $data['idempotency_key']),
            $request->user(),
        );

        return $this->show($request, $reservation->id);
    }

    public function convert(Request $request, int $reservation): JsonResponse
    {
        return $this->convertReservation($request, $reservation, false);
    }

    public function convertAndShip(Request $request, int $reservation): JsonResponse
    {
        app(OrderAuthorization::class)->authorize($request->user(), OrderPermission::Fulfill);
        $request->validate(['confirm_shipment' => ['required', 'accepted']]);

        return $this->convertReservation($request, $reservation, true);
    }

    private function convertReservation(Request $request, int $reservation, bool $ship): JsonResponse
    {
        $record = $this->readable($request, $reservation);
        $data = $request->validate(['external_order_number' => ['nullable', 'string', 'max:255'], 'selling_price' => ['nullable', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/'],
            'invoice_customer_name' => ['nullable', 'string', 'max:255'], 'invoice_customer_address' => ['nullable', 'string', 'max:2000'], 'invoice_description' => ['nullable', 'string', 'max:2000']]);
        $order = app(ManualReservationOrderConversion::class)->convert($record->id, $request->user(), array_key_exists('external_order_number', $data) ? ($data['external_order_number'] ?? '') : null, $data['selling_price'] ?? null, ship: $ship,
            invoiceMetadata: array_intersect_key($data, array_flip(['invoice_customer_name', 'invoice_customer_address', 'invoice_description'])));

        return response()->json(['data' => ['order_id' => $order->id, 'order_reference' => $order->reference, 'status' => $order->status->value, 'target' => ['module' => 'orders', 'id' => $order->id]]]);
    }

    private function readable(Request $request, int $id): InventoryReservation
    {
        $reservation = app(InventoryReadService::class)->reservations($request->user())->with([
            'product:id,name,sku',
            'warehouse:id,name,code',
            'inventory:id,product_id,warehouse_id',
            'orderItem.order:id,reference',
        ])->findOrFail($id);
        abort_unless(app(InventoryAuthorization::class)->allows(
            $request->user(),
            InventoryPermission::View,
            $reservation->inventory,
        ), 403);

        return $reservation;
    }

    private function present(Request $request, InventoryReservation $reservation, bool $detail = false): array
    {
        $data = [
            'id' => $reservation->id,
            'title' => $reservation->reference.' · '.$reservation->product?->sku,
            'subtitle' => $reservation->product?->name,
            'meta' => $reservation->warehouse?->name.' · Qty '.$reservation->quantity,
            'status' => $reservation->status->value,
            'external_order_number' => $reservation->external_order_number,
        ];
        if (! $detail) {
            return $data;
        }
        $actions = [];
        if (app(ManualReservationOrderConversion::class)->eligible($request->user(), $reservation)) {
            $actions[] = $this->action('convert-to-order', 'Convert to Order', [
                $this->field('external_order_number', 'External / Marketplace Order ID', 'text', false, $reservation->external_order_number),
                ...($reservation->selling_price === null ? [$this->field('selling_price', 'Selling price per unit (AED)', 'number', true)] : []),
            ]);
        }
        if (app(ManualReservationOrderConversion::class)->eligibleForShipment($request->user(), $reservation)) {
            $actions[] = $this->action('convert-and-ship', 'Convert to Order & Mark Shipped', [
                $this->field('external_order_number', 'External / Marketplace Order ID', 'text', false, $reservation->external_order_number),
                ...($reservation->selling_price === null ? [$this->field('selling_price', 'Selling price per unit (AED)', 'number', true)] : []),
                $this->field('confirm_shipment', 'I confirm immediate physical stock deduction; mandatory QC still applies.', 'boolean', true, false),
            ], destructive: true, confirmationMessage: 'This will convert the existing hold and immediately deduct '.$reservation->quantity.' physical units through normal fulfillment. No invoice or payment is created.');
        }
        if (app(ManualStockReservationService::class)->allowsRelease($request->user(), $reservation)) {
            $actions[] = $this->action('release', 'Release reservation', [
                $this->field('reason', 'Release reason', 'multiline', true),
            ]);
        }

        return [...$data, 'fields' => [
            'reference' => $reservation->reference,
            'product' => $reservation->product?->name,
            'sku' => $reservation->product?->sku,
            'warehouse' => $reservation->warehouse?->name,
            'platform' => $reservation->platform?->name,
            'external_order_number' => $reservation->external_order_number,
            'reservation_date' => $reservation->reservation_date?->toDateString(),
            ...(app(OrderAuthorization::class)->allows($request->user(), OrderPermission::ViewSellingPrice) ? ['selling_price_aed' => $reservation->selling_price] : []),
            'quantity' => $reservation->quantity,
            'reservation_kind' => $reservation->reservation_kind?->value,
            'order_reference' => $reservation->orderItem?->order?->reference,
            'reason' => $reservation->reason,
            'reserved_at' => $reservation->reserved_at?->format('Y-m-d H:i'),
            'released_at' => $reservation->released_at?->format('Y-m-d H:i'),
            'fulfilled_at' => $reservation->fulfilled_at?->format('Y-m-d H:i'),
        ], 'actions' => $actions];
    }
}
