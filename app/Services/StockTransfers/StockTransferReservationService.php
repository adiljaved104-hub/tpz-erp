<?php

namespace App\Services\StockTransfers;

use App\DTOs\Inventory\ReleaseReservationData;
use App\DTOs\Inventory\ReserveInventoryData;
use App\Enums\StockTransferPermission;
use App\Enums\StockTransferStatus;
use App\Exceptions\InvalidStockTransferTransitionException;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\StockTransferReservation;
use App\Models\User;
use App\Services\Authorization\StockTransferAuthorization;
use App\Services\Inventory\InventoryService;
use App\Services\ReferenceSequenceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockTransferReservationService
{
    public function __construct(
        private readonly StockTransferAuthorization $authorization,
        private readonly InventoryService $inventory,
    ) {}

    /** @param array<int, array<int, int>> $sourcesByItem */
    public function reserve(StockTransfer $transfer, string $idempotencyKey, User $actor, array $sourcesByItem = []): StockTransfer
    {
        $this->authorization->authorize($actor, StockTransferPermission::Dispatch, $transfer);

        $references = [];
        foreach ($transfer->items()->get(['id']) as $item) {
            $references[$item->id] = [
                'reservation' => app(ReferenceSequenceService::class)->nextInventoryReservationReference(),
                'movement' => app(ReferenceSequenceService::class)->nextStockMovementReference(),
            ];
        }

        return DB::transaction(function () use ($transfer, $idempotencyKey, $actor, $references, $sourcesByItem): StockTransfer {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            $this->authorization->authorize($actor, StockTransferPermission::Dispatch, $transfer);
            if ($transfer->status !== StockTransferStatus::Draft) {
                throw new InvalidStockTransferTransitionException('Only a Draft Transfer can be reserved.');
            }
            foreach ($transfer->items()->lockForUpdate()->get() as $item) {
                $idempotency = $this->itemIdempotencyKey($idempotencyKey, (int) $item->id);
                $existing = StockTransferReservation::query()->where('stock_transfer_item_id', $item->id)->where('status', 'active')->first();
                if ($existing !== null) {
                    if (isset($sourcesByItem[$item->id])) {
                        $selected = $sourcesByItem[$item->id];
                        $held = $existing->reservation->allocationLines()->where('status', 'reserved')->pluck('quantity', 'account_id')->all();
                        ksort($selected);
                        ksort($held);
                        if ($held !== $selected) {
                            throw new InvalidStockTransferTransitionException('The active transfer hold has different allocation sources.');
                        }
                    }

                    continue;
                }
                $existingByKey = StockTransferReservation::query()->where('idempotency_key', $idempotency)->first();
                if ($existingByKey !== null) {
                    continue;
                }
                $inventory = $item->sourceInventory()->first();
                if ($inventory === null) {
                    $inventory = $item->product()->firstOrFail()->inventories()->where('warehouse_id', $transfer->source_warehouse_id)->firstOrFail();
                }
                $result = $this->inventory->reserve(new ReserveInventoryData(
                    (int) $inventory->id,
                    (int) $item->quantity,
                    'Stock Transfer reservation '.$transfer->reference,
                    (string) Str::uuid(),
                    $references[$item->id]['reservation'],
                    $references[$item->id]['movement'],
                    allocationSources: $sourcesByItem[$item->id] ?? null,
                ), $actor, company: true);
                StockTransferReservation::query()->create([
                    'stock_transfer_id' => $transfer->id,
                    'stock_transfer_item_id' => $item->id,
                    'inventory_reservation_id' => $result->source->id,
                    'quantity' => $item->quantity,
                    'status' => 'active',
                    'idempotency_key' => $idempotency,
                    'created_by_user_id' => $actor->id,
                ]);
            }

            return $transfer->refresh()->load('reservations');
        }, 5);
    }

    public function releaseForCancellation(StockTransfer $transfer, User $actor, array $movementReferences = []): void
    {
        foreach ($transfer->reservations()->where('status', 'active')->with('reservation')->lockForUpdate()->get() as $link) {
            $this->inventory->release($link->reservation, new ReleaseReservationData(
                'Stock Transfer cancelled.', (string) Str::uuid(), $movementReferences[$link->id] ?? null,
            ), $actor);
            $link->forceFill(['status' => 'released', 'released_at' => now()])->save();
        }
    }

    public function consumeForDispatch(StockTransferItem $item, int $shippedQuantity, User $actor, ?string $movementReference = null, ?string $reservationReference = null, ?string $reservationMovementReference = null): ?array
    {
        if (DB::transactionLevel() === 0) {
            throw new InvalidStockTransferTransitionException('Transfer dispatch requires a transaction.');
        }
        $links = StockTransferReservation::query()
            ->where('stock_transfer_item_id', $item->id)
            ->where('status', 'active')
            ->with('reservation')
            ->lockForUpdate()
            ->get();

        if ($links->isEmpty()) {
            return null;
        }
        $link = $links->sole();
        if ($link->reservation->product_inventory_id !== $item->source_product_inventory_id && $item->source_product_inventory_id !== null) {
            throw new InvalidStockTransferTransitionException('The reserved inventory does not match the transfer source.');
        }
        $held = $link->reservation->allocationLines()->where('status', 'reserved')->orderBy('account_id')
            ->lockForUpdate()->pluck('quantity', 'account_id')->all();
        if (array_sum($held) !== $link->quantity || $shippedQuantity < 1 || $shippedQuantity > $link->quantity) {
            throw new InvalidStockTransferTransitionException('The transfer hold must reconcile before dispatch.');
        }
        $sources = [];
        $remaining = $shippedQuantity;
        foreach ($held as $accountId => $quantity) {
            $take = min($quantity, $remaining);
            if ($take > 0) {
                $sources[$accountId] = $take;
                $held[$accountId] -= $take;
                $remaining -= $take;
            }
        }
        if ($shippedQuantity < $link->quantity) {
            $this->inventory->release($link->reservation, new ReleaseReservationData(
                'Stock Transfer partial dispatch; reservation resized.', (string) Str::uuid(), $movementReference,
            ), $actor);
            $remaining = $link->quantity - $shippedQuantity;
            $replacement = $this->inventory->reserve(new ReserveInventoryData(
                (int) $link->reservation->product_inventory_id,
                $remaining,
                'Stock Transfer reservation retained for remaining shipment.',
                (string) Str::uuid(),
                $reservationReference,
                $reservationMovementReference,
                allocationSources: array_filter($held),
            ), $actor, company: true);
            $link->forceFill(['status' => 'fulfilled', 'fulfilled_at' => now()])->save();
            StockTransferReservation::query()->create([
                'stock_transfer_id' => $link->stock_transfer_id,
                'stock_transfer_item_id' => $link->stock_transfer_item_id,
                'inventory_reservation_id' => $replacement->source->id,
                'quantity' => $remaining,
                'status' => 'active',
                'idempotency_key' => (string) Str::uuid(),
                'created_by_user_id' => $link->created_by_user_id,
            ]);

            return $sources;
        }
        $this->inventory->release($link->reservation, new ReleaseReservationData(
            'Stock Transfer dispatched; reservation consumed.', (string) Str::uuid(), $movementReference,
        ), $actor);
        $link->forceFill(['status' => 'fulfilled', 'fulfilled_at' => now()])->save();

        return $sources;
    }

    private function itemIdempotencyKey(string $key, int $itemId): string
    {
        $hex = substr(hash('sha256', $key.'|'.$itemId), 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    }
}
