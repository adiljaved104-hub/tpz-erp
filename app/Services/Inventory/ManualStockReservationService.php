<?php

namespace App\Services\Inventory;

use App\DTOs\Inventory\InventoryMutationResult;
use App\DTOs\Inventory\ReleaseReservationData;
use App\DTOs\Inventory\ReserveInventoryData;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationStatus;
use App\Models\ActivityLog;
use App\Models\InventoryReservation;
use App\Models\ProductInventory;
use App\Models\StockTransferReservation;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;

class ManualStockReservationService
{
    public const KEY_PREFIX = 'manual-stock:';

    public function __construct(
        private readonly InventoryAuthorization $authorization,
        private readonly InventoryAllocationService $ledger,
        private readonly InventoryService $inventory,
    ) {}

    public function available(User $actor, ProductInventory $record): int
    {
        if (! $this->authorization->allows($actor, InventoryPermission::Reserve, $record)) {
            return 0;
        }

        return min(max(0, $record->sellableQuantity()), $this->ledger->manualAvailable($record, $actor));
    }

    public function isManual(InventoryReservation $record): bool
    {
        if ($record->sales_reservation_id !== null || $record->order_item_id !== null || $record->order_item_upgrade_selection_id !== null
            || $record->upgrade_recipe_line_id !== null
            || StockTransferReservation::query()->where('inventory_reservation_id', $record->id)->exists()) {
            return false;
        }

        if (str_starts_with((string) $record->reservation_key, self::KEY_PREFIX)) {
            return true;
        }

        // Legacy direct reservations have an audited inventory posting. Do not
        // classify unproven historical or transfer records merely by a null order.
        return str_starts_with((string) $record->reservation_key, 'inventory-reservation:')
            && ActivityLog::query()->where('subject_type', $record->getMorphClass())
                ->where('subject_id', $record->id)->where('event', 'inventory.reserved')
                ->where('actor_user_id', $record->reserved_by_user_id)
                ->where('properties->reason_recorded', true)->exists();
    }

    public function canView(User $actor, InventoryReservation $record): bool
    {
        if (! $this->authorization->allows($actor, InventoryPermission::View, $record->inventory)) {
            return false;
        }

        // Current responsibility and the separate Release permission govern
        // access; releasing returns the original allocation, never to actor.
        return true;
    }

    public function allowsRelease(User $actor, InventoryReservation $record): bool
    {
        return $record->status === InventoryReservationStatus::Active
            && $this->isManual($record)
            && $this->canView($actor, $record)
            && $this->authorization->allows($actor, InventoryPermission::ReleaseReservation, $record->inventory);
    }

    public function reserve(ReserveInventoryData $data, User $actor): InventoryMutationResult
    {
        return $this->inventory->reserve($data, $actor, manual: true);
    }

    public function release(InventoryReservation $record, ReleaseReservationData $data, User $actor): InventoryMutationResult
    {
        return $this->inventory->release($record, $data, $actor, manual: true);
    }
}
