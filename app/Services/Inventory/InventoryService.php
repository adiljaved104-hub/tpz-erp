<?php

namespace App\Services\Inventory;

use App\DTOs\Inventory\InventoryMutationResult;
use App\DTOs\Inventory\MoveToDamagedData;
use App\DTOs\Inventory\PostOpeningStockData;
use App\DTOs\Inventory\ReleaseReservationData;
use App\DTOs\Inventory\ReserveInventoryData;
use App\DTOs\Inventory\RestoreDamagedData;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationKind;
use App\Enums\InventoryReservationStatus;
use App\Enums\ProductCondition;
use App\Enums\ProductStatus;
use App\Enums\QuotationPermission;
use App\Enums\StockMovementBucket;
use App\Enums\StockMovementType;
use App\Exceptions\DuplicateInventoryPostingException;
use App\Exceptions\ExactDecimalUnavailableException;
use App\Exceptions\InactiveInventorySubjectException;
use App\Exceptions\InsufficientInventoryException;
use App\Exceptions\InventoryInvariantException;
use App\Models\Component;
use App\Models\InventoryAdjustment;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationReservationLine;
use App\Models\InventoryReservation;
use App\Models\OpeningStockEntry;
use App\Models\OrderFulfillment;
use App\Models\OrderFulfillmentItem;
use App\Models\OrderItem;
use App\Models\OrderItemUpgradeSelection;
use App\Models\OrderUpgradeExecution;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\PurchaseReceiptItem;
use App\Models\QuotationSourcingPosting;
use App\Models\StockMovement;
use App\Models\StockMovementBucketChange;
use App\Models\StockTransferItem;
use App\Models\UpgradeRecipeLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActivityLogger;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\QuotationAuthorization;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Qc\RenewedQcExceptionSalesService;
use App\Services\ReferenceSequenceService;
use App\Services\Responsibilities\ResponsibilityAllocationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class InventoryService
{
    public function __construct(
        private readonly InventoryAuthorization $authorization,
        private readonly InventoryBalanceService $balances,
        private readonly WeightedAverageCostCalculator $costs,
        private readonly ReferenceSequenceService $references,
        private readonly ActivityLogger $activity,
        private readonly ResponsibilityAllocationService $allocations,
        private readonly InventoryAllocationService $allocationLedger,
        private readonly RenewedQcExceptionSalesService $qcExceptionSales,
    ) {}

    public function postOpeningStock(PostOpeningStockData $data, User $actor): InventoryMutationResult
    {
        $this->authorization->authorize($actor, InventoryPermission::PostOpeningStock);
        $validated = Validator::make([
            'product_id' => $data->productId,
            'warehouse_id' => $data->warehouseId,
            'available_quantity' => $data->availableQuantity,
            'damaged_quantity' => $data->damagedQuantity,
            'unit_cost' => trim($data->unitCost),
            'reason' => trim($data->reason),
            'idempotency_key' => $data->idempotencyKey,
            'allocation_account_id' => $data->allocationAccountId,
        ], [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'available_quantity' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'damaged_quantity' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'unit_cost' => ['required', 'regex:/^\d{1,11}(?:\.\d{1,4})?$/'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
            'allocation_account_id' => ['nullable', 'integer', 'exists:inventory_allocation_accounts,id'],
        ])->after(function ($validator) use ($data): void {
            if ($data->availableQuantity + $data->damagedQuantity <= 0) {
                $validator->errors()->add('available_quantity', 'Opening Stock requires a positive available or damaged quantity.');
            }
        })->validate();

        if ($existing = OpeningStockEntry::query()->where('idempotency_key', $validated['idempotency_key'])->first()) {
            if ($existing->product_id !== $validated['product_id']
                || $existing->warehouse_id !== $validated['warehouse_id']
                || $existing->available_quantity !== $validated['available_quantity']
                || $existing->damaged_quantity !== $validated['damaged_quantity']
                || $existing->unit_cost !== $this->costs->normalize($validated['unit_cost'])
                || $existing->reason !== $validated['reason']) {
                throw new DuplicateInventoryPostingException('The Opening Stock idempotency key belongs to a different request.');
            }

            return $this->resultFor($existing->product_id, $existing->warehouse_id, $existing);
        }

        $this->assertOpeningEligible($validated['product_id'], $validated['warehouse_id']);
        $openingReference = $this->references->nextOpeningStockReference();
        $movementReferences = collect();

        if ($validated['available_quantity'] > 0) {
            $movementReferences->push($this->references->nextStockMovementReference());
        }

        if ($validated['damaged_quantity'] > 0) {
            $movementReferences->push($this->references->nextStockMovementReference());
        }

        return DB::transaction(function () use ($validated, $actor, $openingReference, $movementReferences): InventoryMutationResult {
            $product = Product::query()->lockForUpdate()->findOrFail($validated['product_id']);
            $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($validated['warehouse_id']);
            $this->assertActive($product, $warehouse);

            if (OpeningStockEntry::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->exists()
                || StockMovement::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->exists()) {
                throw new DuplicateInventoryPostingException('Opening Stock is prohibited after any inventory history exists.');
            }

            $inventory = $this->balances->lockOrCreate($product->id, $warehouse->id);
            $movementGroup = (string) Str::uuid();
            $entry = OpeningStockEntry::query()->create([
                'reference' => $openingReference,
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'available_quantity' => $validated['available_quantity'],
                'damaged_quantity' => $validated['damaged_quantity'],
                'unit_cost' => $this->costs->normalize($validated['unit_cost']),
                'reason' => $validated['reason'],
                'idempotency_key' => $validated['idempotency_key'],
                'movement_group' => $movementGroup,
                'posted_by_user_id' => $actor->id,
                'posted_at' => now(),
            ]);
            $movements = collect();
            $referenceIndex = 0;

            if ($validated['available_quantity'] > 0) {
                $movements->push($this->postInboundMovement(
                    $inventory,
                    $entry,
                    $actor,
                    $movementReferences[$referenceIndex++],
                    $movementGroup,
                    $validated['available_quantity'],
                    $validated['unit_cost'],
                    available: true,
                ));
                $this->allocationLedger->recordOpeningStock($entry, $inventory, $validated['available_quantity'], $actor, $validated['allocation_account_id']);
            }

            if ($validated['damaged_quantity'] > 0) {
                $movements->push($this->postInboundMovement(
                    $inventory,
                    $entry,
                    $actor,
                    $movementReferences[$referenceIndex],
                    $movementGroup,
                    $validated['damaged_quantity'],
                    $validated['unit_cost'],
                    available: false,
                ));
            }

            $this->activity->log('inventory.opening_stock_posted', $actor, $entry, [
                'opening_stock_reference' => $entry->reference,
                'movement_group' => $movementGroup,
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'available_quantity' => $validated['available_quantity'],
                'damaged_quantity' => $validated['damaged_quantity'],
                'reason_recorded' => true,
            ]);

            return new InventoryMutationResult($inventory->refresh(), $movements, $entry);
        }, 5);
    }

    public function reserve(ReserveInventoryData $data, User $actor, bool $manual = false, bool $company = false): InventoryMutationResult
    {
        $validated = $this->validateQuantityRequest($data->productInventoryId, $data->quantity, $data->reason, $data->idempotencyKey);
        $inventoryForAuthorization = ProductInventory::query()->findOrFail($validated['product_inventory_id']);
        $this->authorization->authorize($actor, InventoryPermission::Reserve, $inventoryForAuthorization);
        $metadata = $manual ? app(ManualReservationMetadata::class)->validate($data, $actor, $inventoryForAuthorization) : [];
        abort_unless($data->allocationSources === null || (($manual || $company) && $this->allocationLedger->canSelectOrderSources($actor)), 403);

        if ($existing = InventoryReservation::query()->where('idempotency_key', $validated['idempotency_key'])->first()) {
            if ((int) $existing->reserved_by_user_id !== (int) $actor->id
                || $existing->product_inventory_id !== $validated['product_inventory_id']
                || $existing->quantity !== $validated['quantity']
                || $existing->reason !== $validated['reason']
                || ($manual && ((int) $existing->marketplace_platform_id !== (int) $data->platformId
                    || ($data->reservationDate !== null && $existing->reservation_date?->toDateString() !== $data->reservationDate)
                    || $existing->selling_price !== ($metadata['selling_price'] ?? null)))
                || ($manual && $existing->external_order_number !== ($metadata['external_order_number'] ?? null))
                || ! $this->matchesReservationSources($existing, $data->allocationSources)
                || ($manual && ((int) $existing->reserved_by_user_id !== (int) $actor->id || ! str_starts_with((string) $existing->reservation_key, ManualStockReservationService::KEY_PREFIX)))) {
                throw new DuplicateInventoryPostingException('The Reservation idempotency key belongs to a different request.');
            }

            return $this->resultFor($existing->product_id, $existing->warehouse_id, $existing);
        }

        $reservationReference = $data->reservationReference ?? $this->references->nextInventoryReservationReference();
        $movementReference = $data->movementReference ?? $this->references->nextStockMovementReference();

        return DB::transaction(function () use ($data, $validated, $actor, $reservationReference, $movementReference, $manual, $company): InventoryMutationResult {
            $inventory = $this->balances->lock($validated['product_inventory_id']);
            $inventory->load(['product', 'warehouse']);
            $this->authorization->authorize($actor, InventoryPermission::Reserve, $inventory);
            $this->assertActive($inventory->product, $inventory->warehouse);
            $metadata = $manual ? app(ManualReservationMetadata::class)->validate($data, $actor, $inventory) : [];
            if ($existing = InventoryReservation::query()->where('idempotency_key', $validated['idempotency_key'])->lockForUpdate()->first()) {
                if ((int) $existing->reserved_by_user_id !== (int) $actor->id
                    || (int) $existing->product_inventory_id !== (int) $inventory->id
                    || $existing->quantity !== $validated['quantity'] || $existing->reason !== $validated['reason']
                    || ($manual && ((int) $existing->marketplace_platform_id !== (int) $data->platformId
                    || ($data->reservationDate !== null && $existing->reservation_date?->toDateString() !== $data->reservationDate)
                    || $existing->selling_price !== ($metadata['selling_price'] ?? null)
                    || $existing->external_order_number !== ($metadata['external_order_number'] ?? null)
                    || ! str_starts_with((string) $existing->reservation_key, ManualStockReservationService::KEY_PREFIX)))
                    || ! $this->matchesReservationSources($existing, $data->allocationSources)) {
                    throw new DuplicateInventoryPostingException('The Reservation idempotency key belongs to a different request.');
                }

                return $this->resultFor($existing->product_id, $existing->warehouse_id, $existing);
            }

            if ($validated['quantity'] > $inventory->sellableQuantity()) {
                throw new InsufficientInventoryException('The reservation exceeds Sellable inventory.');
            }
            $allocation = $this->allocations->lockAndAssert($actor, $inventory, $manual ? $data->platformId : null, $validated['quantity']);

            $reservation = InventoryReservation::query()->create([
                'reference' => $reservationReference,
                ...$metadata,
                ...($manual ? ['reservation_key' => ManualStockReservationService::KEY_PREFIX.$validated['idempotency_key']] : []),
                'product_inventory_id' => $inventory->id,
                'product_id' => $inventory->product_id,
                'warehouse_id' => $inventory->warehouse_id,
                'quantity' => $validated['quantity'],
                'status' => InventoryReservationStatus::Active,
                'reason' => $validated['reason'],
                'idempotency_key' => $validated['idempotency_key'],
                'reserved_by_user_id' => $actor->id,
                'reserved_at' => now(),
            ]);
            if (! $manual && ! $inventory->allocationBalances()->exists() && ! $inventory->movements()->exists()) {
                $this->allocationLedger->ensureShadowCoverage($inventory, $actor);
            }
            if ($data->allocationSources !== null) {
                abort_unless($this->allocationLedger->canSelectOrderSources($actor), 403);
                $this->allocationLedger->reserveExact($reservation, $data->allocationSources, $actor, manualOrderSelection: true);
            } else {
                $this->allocationLedger->reserveManual($reservation, $actor, $company);
            }
            if ($allocation !== null) {
                $this->allocations->recordReservation($allocation['assignment_id'], $reservation);
            }
            $before = $this->snapshot($inventory);
            $inventory->forceFill(['reserved_quantity' => $inventory->reserved_quantity + $validated['quantity']])->save();
            $movement = $this->createMovement(
                $inventory,
                $actor,
                $movementReference,
                (string) Str::uuid(),
                StockMovementType::Reservation,
                $validated['quantity'],
                0,
                $validated['quantity'],
                0,
                $before,
                $reservation,
                $validated['reason'],
                $validated['idempotency_key'],
            );

            $this->activity->log('inventory.reserved', $actor, $reservation, [
                'reservation_reference' => $reservation->reference,
                'movement_reference' => $movement->reference,
                'product_inventory_id' => $inventory->id,
                'quantity' => $validated['quantity'],
                'reason_recorded' => true,
            ]);

            return new InventoryMutationResult($inventory->refresh(), collect([$movement]), $reservation);
        }, 5);
    }

    private function matchesReservationSources(InventoryReservation $reservation, ?array $sources): bool
    {
        if ($sources === null) {
            return true;
        }

        $held = $reservation->allocationLines()->pluck('quantity', 'account_id')->map(fn ($quantity): int => (int) $quantity)->all();
        ksort($held);
        ksort($sources);

        return $held === $sources;
    }

    public function release(InventoryReservation $reservation, ReleaseReservationData $data, User $actor, bool $manual = false): InventoryMutationResult
    {
        $validated = Validator::make([
            'reason' => trim($data->reason),
            'idempotency_key' => $data->idempotencyKey,
        ], [
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
        ])->validate();
        $inventoryForAuthorization = $reservation->inventory()->firstOrFail();
        $this->authorization->authorize($actor, InventoryPermission::ReleaseReservation, $inventoryForAuthorization);
        abort_unless($manual || ($reservation->order_item_id === null && ! str_starts_with((string) $reservation->reservation_key, ManualStockReservationService::KEY_PREFIX)), 403);
        if ($manual) {
            $service = app(ManualStockReservationService::class);
            abort_unless($service->isManual($reservation) && $service->canView($actor, $reservation), 403);
            abort_unless(in_array($reservation->status, [InventoryReservationStatus::Active, InventoryReservationStatus::Released], true), 403);
        }

        if ($reservation->status === InventoryReservationStatus::Released) {
            if ($reservation->release_idempotency_key === $validated['idempotency_key']) {
                return $this->resultFor($reservation->product_id, $reservation->warehouse_id, $reservation);
            }

            throw new DuplicateInventoryPostingException('This reservation has already been released.');
        }

        if (StockMovement::query()->where('idempotency_key', $validated['idempotency_key'])->exists()) {
            throw new DuplicateInventoryPostingException('The release idempotency key belongs to another inventory operation.');
        }

        $movementReference = $data->movementReference ?? $this->references->nextStockMovementReference();

        return DB::transaction(function () use ($reservation, $validated, $actor, $movementReference, $manual): InventoryMutationResult {
            $reservation = InventoryReservation::query()->lockForUpdate()->findOrFail($reservation->id);
            $inventory = $this->balances->lock($reservation->product_inventory_id);
            $this->authorization->authorize($actor, InventoryPermission::ReleaseReservation, $inventory);
            abort_unless($manual || ($reservation->order_item_id === null && ! str_starts_with((string) $reservation->reservation_key, ManualStockReservationService::KEY_PREFIX)), 403);
            if ($manual) {
                $service = app(ManualStockReservationService::class);
                abort_unless($service->isManual($reservation) && $service->canView($actor, $reservation), 403);
                abort_unless(in_array($reservation->status, [InventoryReservationStatus::Active, InventoryReservationStatus::Released], true), 403);
            }

            if ($reservation->status === InventoryReservationStatus::Released) {
                if ($reservation->release_idempotency_key === $validated['idempotency_key']) {
                    return $this->resultFor($reservation->product_id, $reservation->warehouse_id, $reservation);
                }

                throw new DuplicateInventoryPostingException('This reservation has already been released.');
            }

            if ($inventory->reserved_quantity < $reservation->quantity) {
                throw new InventoryInvariantException('Reserved inventory is lower than the reservation being released.');
            }

            if ($manual || $reservation->allocationLines()->exists()) {
                $lines = $reservation->allocationLines()->lockForUpdate()->get();
                $reserved = (int) $lines->where('status', 'reserved')->sum('quantity');
                // New holds require full allocation attribution; legacy audited
                // physical-only holds may have no lines and must not invent them.
                if (($lines->isNotEmpty() || str_starts_with((string) $reservation->reservation_key, ManualStockReservationService::KEY_PREFIX))
                    && $reserved !== $reservation->quantity) {
                    throw new InventoryInvariantException('Manual reservation allocation lines do not reconcile.');
                }
                $this->allocationLedger->release($reservation, $actor, $validated['reason']);
            }

            $before = $this->snapshot($inventory);
            $inventory->forceFill(['reserved_quantity' => $inventory->reserved_quantity - $reservation->quantity])->save();
            $reservation->forceFill([
                'status' => InventoryReservationStatus::Released,
                'release_idempotency_key' => $validated['idempotency_key'],
                'released_by_user_id' => $actor->id,
                'released_at' => now(),
            ])->save();
            $movement = $this->createMovement(
                $inventory,
                $actor,
                $movementReference,
                (string) Str::uuid(),
                StockMovementType::ReservationRelease,
                $reservation->quantity,
                0,
                -$reservation->quantity,
                0,
                $before,
                $reservation,
                $validated['reason'],
                $validated['idempotency_key'],
            );

            $this->activity->log('inventory.reservation_released', $actor, $reservation, [
                'reservation_reference' => $reservation->reference,
                'movement_reference' => $movement->reference,
                'product_inventory_id' => $inventory->id,
                'quantity' => $reservation->quantity,
                'reason_recorded' => true,
            ]);

            return new InventoryMutationResult($inventory->refresh(), collect([$movement]), $reservation);
        }, 5);
    }

    public function markDamaged(MoveToDamagedData $data, User $actor): InventoryMutationResult
    {
        return $this->moveDamaged($data->productInventoryId, $data->quantity, $data->reason, $data->idempotencyKey, $actor, restore: false);
    }

    public function restoreDamaged(RestoreDamagedData $data, User $actor): InventoryMutationResult
    {
        return $this->moveDamaged($data->productInventoryId, $data->quantity, $data->reason, $data->idempotencyKey, $actor, restore: true);
    }

    public function receivePurchaseItem(PurchaseReceiptItem $receiptItem, User $actor, string $movementReference, string $movementGroup): ?StockMovement
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Purchase receipt inventory posting requires an active transaction.');
        }

        $valuationQuantity = $receiptItem->valuationQuantity();

        if ($valuationQuantity === 0) {
            return null;
        }

        $receiptItem->loadMissing('receipt.purchase');
        $purchase = $receiptItem->receipt->purchase;
        $receiptItem->loadMissing('product');
        $isRenewed = $receiptItem->product->condition === ProductCondition::Renewed && $receiptItem->accepted_quantity > 0;
        $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($purchase->warehouse_id);

        if (! $warehouse->status) {
            throw new InactiveInventorySubjectException('The Purchase Warehouse must be active before receiving.');
        }

        $inventory = $this->balances->lockOrCreate($receiptItem->product_id, $purchase->warehouse_id);
        $before = $this->snapshot($inventory);
        // QC Pending has its own carried value and joins weighted-average stock only
        // when QC releases it to Available, matching the existing return-QC custody flow.
        $averageQuantity = $isRenewed
            ? $receiptItem->damaged_quantity
            : $valuationQuantity;
        $newAverage = $averageQuantity > 0
            ? $this->costs->weightedAverage(
                $inventory->totalOnHand(),
                $inventory->average_cost,
                $averageQuantity,
                $receiptItem->inventory_unit_cost,
            )
            : $inventory->average_cost;
        $inventory->forceFill([
            'available_quantity' => $inventory->available_quantity + ($isRenewed ? 0 : $receiptItem->accepted_quantity),
            'damaged_quantity' => $inventory->damaged_quantity + $receiptItem->damaged_quantity,
            'qc_pending_quantity' => $inventory->qc_pending_quantity + ($isRenewed ? $receiptItem->accepted_quantity : 0),
            'qc_pending_value' => $isRenewed
                ? bcadd((string) $inventory->qc_pending_value, bcmul((string) $receiptItem->inventory_unit_cost, (string) $receiptItem->accepted_quantity, 4), 4)
                : $inventory->qc_pending_value,
            'average_cost' => $newAverage,
        ])->save();

        $movement = $this->createMovement(
            $inventory,
            $actor,
            $movementReference,
            $movementGroup,
            $isRenewed ? StockMovementType::RenewedQcIntake : StockMovementType::PurchaseReceipt,
            $valuationQuantity,
            $isRenewed ? 0 : $receiptItem->accepted_quantity,
            0,
            $receiptItem->damaged_quantity,
            $before,
            $receiptItem,
            $isRenewed ? 'Renewed purchase receipt accepted into QC Pending' : 'Purchase receipt',
            $receiptItem->posting_key,
            $receiptItem->inventory_unit_cost,
        );

        if ($isRenewed) {
            $value = bcmul((string) $receiptItem->inventory_unit_cost, (string) $receiptItem->accepted_quantity, 4);
            StockMovementBucketChange::query()->create([
                'stock_movement_id' => $movement->id,
                'bucket' => StockMovementBucket::QcPending,
                'quantity_delta' => $receiptItem->accepted_quantity,
                'quantity_before' => $inventory->qc_pending_quantity - $receiptItem->accepted_quantity,
                'quantity_after' => $inventory->qc_pending_quantity,
                'value_delta' => $value,
                'value_before' => bcsub((string) $inventory->qc_pending_value, $value, 4),
                'value_after' => (string) $inventory->qc_pending_value,
            ]);
        }

        return $movement;
    }

    public function postAdjustmentPhysical(InventoryAdjustment $adjustment, ProductInventory $inventory, User $actor): StockMovement
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Inventory adjustment requires an active transaction.');
        }
        if ($adjustment->available_delta < 0 && $inventory->sellableQuantity() < -$adjustment->available_delta) {
            throw new InventoryInvariantException('Stock already fulfilled or consumed cannot be removed by an inventory adjustment.');
        }
        if ($adjustment->damaged_delta < 0 && $inventory->damaged_quantity < -$adjustment->damaged_delta) {
            throw new InventoryInvariantException('Damaged stock is lower than the requested adjustment.');
        }

        $before = $this->snapshot($inventory);
        $newAvailable = $inventory->available_quantity + $adjustment->available_delta;
        $newDamaged = $inventory->damaged_quantity + $adjustment->damaged_delta;
        $average = $inventory->average_cost;
        if ($newAvailable + $newDamaged + $inventory->marketplace_non_sellable_quantity + $inventory->qc_pending_quantity === 0) {
            $average = null;
        } elseif ($average === null) {
            $average = $adjustment->reference_unit_cost;
            if ($average === null) {
                throw new InventoryInvariantException('A valuation unit cost is required when adding stock to an empty inventory balance.');
            }
        }
        $inventory->forceFill([
            'available_quantity' => $newAvailable,
            'damaged_quantity' => $newDamaged,
            'average_cost' => $average,
        ])->save();

        return $this->createMovement(
            $inventory, $actor, $adjustment->movement_reference, $adjustment->movement_group,
            StockMovementType::InventoryAdjustment,
            max(abs($adjustment->available_delta), abs($adjustment->damaged_delta)),
            $adjustment->available_delta, 0, $adjustment->damaged_delta,
            $before, $adjustment, $adjustment->reason, $adjustment->idempotency_key,
            $before['average'] ?? $adjustment->reference_unit_cost,
        );
    }

    public function reconcileMarketplaceLoss(ProductInventory $inventory, int $quantity, Model $source, User $actor, string $movementReference, string $idempotencyKey): StockMovement
    {
        if (DB::transactionLevel() === 0 || $quantity < 1) {
            throw new InventoryInvariantException('Marketplace loss reconciliation requires an active transaction and positive quantity.');
        }
        $inventory = ProductInventory::query()->lockForUpdate()->findOrFail($inventory->id);
        if ($quantity > $inventory->marketplace_non_sellable_quantity) {
            throw new InventoryInvariantException('Marketplace loss exceeds marketplace non-sellable stock.');
        }
        if (StockMovement::query()->where('idempotency_key', $idempotencyKey)->exists()) {
            return StockMovement::query()->where('idempotency_key', $idempotencyKey)->firstOrFail();
        }
        $before = $this->snapshot($inventory);
        $value = bcmul((string) ($inventory->average_cost ?? '0'), (string) $quantity, 4);
        $inventory->forceFill(['marketplace_non_sellable_quantity' => $inventory->marketplace_non_sellable_quantity - $quantity, 'marketplace_non_sellable_value' => bcsub((string) $inventory->marketplace_non_sellable_value, $value, 4)])->save();
        $movement = $this->createMovement($inventory, $actor, $movementReference, (string) Str::uuid(), StockMovementType::MarketplaceLoss, $quantity, 0, 0, 0, $before, $source, 'Authorized marketplace post-receipt loss', $idempotencyKey, (string) ($inventory->average_cost ?? '0'));
        StockMovementBucketChange::query()->create(['stock_movement_id' => $movement->id, 'bucket' => StockMovementBucket::MarketplaceNonSellable, 'quantity_delta' => -$quantity, 'quantity_before' => $before['marketplace_non_sellable'] ?? 0, 'quantity_after' => $inventory->marketplace_non_sellable_quantity, 'value_delta' => '-'.$value, 'value_before' => $before['marketplace_non_sellable_value'] ?? '0', 'value_after' => $inventory->marketplace_non_sellable_value]);
        $this->allocationLedger->reconcileMarketplaceLoss($inventory, $quantity, $source, $actor);

        return $movement;
    }

    public function receiveQuotationSourcing(QuotationSourcingPosting $posting, User $actor, string $reference, string $group): StockMovement
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Quotation sourcing requires an active transaction.');
        }
        $quotation = $posting->quotationItem->quotation;
        $auth = app(QuotationAuthorization::class);
        $auth->authorize($actor, QuotationPermission::SourceInventory, $quotation);
        $auth->authorize($actor, QuotationPermission::ViewSourceCost, $quotation);
        $item = $posting->orderItem;
        $inventory = $this->balances->lock($posting->product_inventory_id);
        if ($inventory->product_id !== $item->product_id || $inventory->warehouse_id !== $item->order->warehouse_id
            || $item->quotation_item_id !== $posting->quotation_item_id
            || ! app(OrderResponsibilityScopeService::class)->canAccessProduct($actor, $inventory->product_id, null, $inventory->warehouse_id)) {
            throw new InventoryInvariantException('Quotation sourcing linkage or Responsibility scope is invalid.');
        }
        if ($existing = StockMovement::query()->where('idempotency_key', $posting->idempotency_key)->first()) {
            if ($existing->source_type !== $posting->getMorphClass() || $existing->source_id !== $posting->id) {
                throw new DuplicateInventoryPostingException('Sourcing posting key belongs to another inventory operation.');
            }

            return $existing;
        }
        $before = $this->snapshot($inventory);
        $average = $this->costs->weightedAverage($inventory->totalOnHand(), $inventory->average_cost, $posting->quantity, (string) $posting->purchase_unit_cost);
        $inventory->forceFill(['available_quantity' => $inventory->available_quantity + $posting->quantity, 'average_cost' => $average])->save();

        return $this->createMovement($inventory, $actor, $reference, $group, StockMovementType::QuotationSourcingReceipt,
            $posting->quantity, $posting->quantity, 0, 0, $before, $posting,
            'Stock received for accepted quotation', $posting->idempotency_key, (string) $posting->purchase_unit_cost);
    }

    /** @param array<int, int>|null $exactAllocationSources */
    public function reserveOrderItem(OrderItem $item, User $actor, string $reservationReference, string $movementReference, string $idempotencyKey, string $movementGroup, ?int $responsibilityAssignmentId = null, ?array $exactAllocationSources = null, bool $authorizeExactSources = false, string $exactSourceErrorKey = 'items'): InventoryReservation
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Order reservation requires an active transaction.');
        }

        if ($item->reservations()->where('reservation_kind', InventoryReservationKind::BaseProduct)->where('status', InventoryReservationStatus::Active)->exists()) {
            throw new InventoryInvariantException('This order line already has an active base reservation.');
        }

        $inventory = ProductInventory::query()
            ->where('product_id', $item->product_id)
            ->where('warehouse_id', $item->order->warehouse_id)
            ->lockForUpdate()
            ->first();

        if ($inventory === null || $item->ordered_quantity > $inventory->sellableQuantity()) {
            throw new InsufficientInventoryException("Insufficient Sellable inventory for {$item->sku}.");
        }

        $this->allocationLedger->ensureShadowCoverage($inventory, $actor);

        $before = $this->snapshot($inventory);
        $reservation = InventoryReservation::query()->create([
            'order_item_id' => $item->id,
            'order_item_upgrade_selection_id' => null,
            'upgrade_recipe_line_id' => null,
            'reservation_kind' => InventoryReservationKind::BaseProduct,
            'reservation_key' => InventoryReservation::query()->where('order_item_id', $item->id)->where('reservation_kind', InventoryReservationKind::BaseProduct)->exists()
                ? "order-item:{$item->id}:base:{$idempotencyKey}" : "order-item:{$item->id}:base",
            'reference' => $reservationReference,
            'product_inventory_id' => $inventory->id,
            'product_id' => $inventory->product_id,
            'warehouse_id' => $inventory->warehouse_id,
            'quantity' => $item->ordered_quantity,
            'status' => InventoryReservationStatus::Active,
            'reason' => 'Sales Order reservation',
            'idempotency_key' => $idempotencyKey,
            'reserved_by_user_id' => $actor->id,
            'reserved_at' => now(),
        ]);
        if ($responsibilityAssignmentId !== null) {
            $this->allocations->recordReservation($responsibilityAssignmentId, $reservation);
        }
        if ($exactAllocationSources === null) {
            $this->allocationLedger->reserve($reservation, $item, $actor);
        } else {
            if ($authorizeExactSources) {
                $this->allocationLedger->assertOrderSources($inventory, $exactAllocationSources, $item->ordered_quantity, $actor, $exactSourceErrorKey);
            }
            $this->allocationLedger->reserveExact($reservation, $exactAllocationSources, $actor, $authorizeExactSources);
        }
        $this->qcExceptionSales->sync($reservation, $item, $actor);
        $inventory->forceFill(['reserved_quantity' => $inventory->reserved_quantity + $item->ordered_quantity])->save();
        $movement = $this->createMovement(
            $inventory,
            $actor,
            $movementReference,
            $movementGroup,
            StockMovementType::Reservation,
            $item->ordered_quantity,
            0,
            $item->ordered_quantity,
            0,
            $before,
            $reservation,
            'Sales Order reservation',
            $idempotencyKey,
        );
        $this->activity->log('inventory.reserved', $actor, $reservation, [
            'reservation_reference' => $reservation->reference,
            'movement_reference' => $movement->reference,
            'order_item_id' => $item->id,
            'product_inventory_id' => $inventory->id,
            'quantity' => $item->ordered_quantity,
        ]);

        return $reservation;
    }

    public function reserveUpgradeComponent(
        OrderItemUpgradeSelection $selection,
        UpgradeRecipeLine $recipeLine,
        int $quantity,
        User $actor,
        string $reservationReference,
        string $movementReference,
        string $idempotencyKey,
        string $movementGroup,
    ): InventoryReservation {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Upgrade component reservation requires an active transaction.');
        }
        if ($quantity < 1 || $recipeLine->install_component_id === null) {
            throw new InventoryInvariantException('Upgrade component reservation details are invalid.');
        }

        $selection->loadMissing('orderItem.order');
        $component = Component::query()->with('product')->lockForUpdate()->findOrFail($recipeLine->install_component_id);
        $inventory = ProductInventory::query()
            ->where('product_id', $component->product_id)
            ->where('warehouse_id', $selection->orderItem->order->warehouse_id)
            ->lockForUpdate()->first();

        if ($component->product?->status !== ProductStatus::Active || $inventory === null || $quantity > $inventory->sellableQuantity()) {
            $available = $inventory?->sellableQuantity() ?? 0;
            throw new InsufficientInventoryException("{$component->specification} required: {$quantity}; available: {$available}.");
        }

        $this->allocationLedger->ensureShadowCoverage($inventory, $actor);
        $before = $this->snapshot($inventory);
        $reservation = InventoryReservation::query()->create([
            'order_item_id' => $selection->order_item_id,
            'order_item_upgrade_selection_id' => $selection->id,
            'upgrade_recipe_line_id' => $recipeLine->id,
            'reservation_kind' => InventoryReservationKind::UpgradeComponent,
            'reservation_key' => InventoryReservation::query()->where('order_item_upgrade_selection_id', $selection->id)->where('upgrade_recipe_line_id', $recipeLine->id)->exists()
                ? "upgrade-selection:{$selection->id}:recipe-line:{$recipeLine->id}:{$idempotencyKey}" : "upgrade-selection:{$selection->id}:recipe-line:{$recipeLine->id}",
            'reference' => $reservationReference,
            'product_inventory_id' => $inventory->id,
            'product_id' => $inventory->product_id,
            'warehouse_id' => $inventory->warehouse_id,
            'quantity' => $quantity,
            'status' => InventoryReservationStatus::Active,
            'reason' => 'Sales Order upgrade component reservation',
            'idempotency_key' => $idempotencyKey,
            'reserved_by_user_id' => $actor->id,
            'reserved_at' => now(),
        ]);
        $this->allocationLedger->reserve($reservation, $selection->orderItem, $actor);
        $inventory->forceFill(['reserved_quantity' => $inventory->reserved_quantity + $quantity])->save();
        $movement = $this->createMovement(
            $inventory, $actor, $movementReference, $movementGroup,
            StockMovementType::UpgradeComponentReservation, $quantity, 0, $quantity, 0,
            $before, $reservation, 'Sales Order upgrade component reservation', $idempotencyKey,
        );
        $this->activity->log('inventory.upgrade_component_reserved', $actor, $reservation, [
            'reservation_reference' => $reservation->reference,
            'movement_reference' => $movement->reference,
            'order_item_id' => $selection->order_item_id,
            'upgrade_selection_id' => $selection->id,
            'product_inventory_id' => $inventory->id,
            'quantity' => $quantity,
        ]);

        return $reservation;
    }

    public function releaseOrderReservation(InventoryReservation $reservation, User $actor, string $movementReference, string $idempotencyKey, string $movementGroup, string $reason): void
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Order reservation release requires an active transaction.');
        }

        $reservation = InventoryReservation::query()->lockForUpdate()->findOrFail($reservation->id);

        if ($reservation->status === InventoryReservationStatus::Released) {
            return;
        }

        $inventory = ProductInventory::query()->lockForUpdate()->findOrFail($reservation->product_inventory_id);

        if ($inventory->reserved_quantity < $reservation->quantity) {
            throw new InventoryInvariantException('Reserved inventory is lower than the Order reservation being released.');
        }

        $before = $this->snapshot($inventory);
        $this->allocationLedger->release($reservation, $actor, $reason);
        $this->qcExceptionSales->release($reservation, $actor);
        $inventory->forceFill(['reserved_quantity' => $inventory->reserved_quantity - $reservation->quantity])->save();
        $reservation->forceFill([
            'status' => InventoryReservationStatus::Released,
            'release_idempotency_key' => $idempotencyKey,
            'released_by_user_id' => $actor->id,
            'released_at' => now(),
        ])->save();
        $movementType = $reservation->reservation_kind === InventoryReservationKind::UpgradeComponent
            ? StockMovementType::UpgradeComponentReservationRelease
            : StockMovementType::ReservationRelease;
        $movement = $this->createMovement(
            $inventory,
            $actor,
            $movementReference,
            $movementGroup,
            $movementType,
            $reservation->quantity,
            0,
            -$reservation->quantity,
            0,
            $before,
            $reservation,
            $reason,
            $idempotencyKey,
        );
        $this->activity->log('inventory.reservation_released', $actor, $reservation, [
            'reservation_reference' => $reservation->reference,
            'movement_reference' => $movement->reference,
            'order_item_id' => $reservation->order_item_id,
            'product_inventory_id' => $inventory->id,
            'quantity' => $reservation->quantity,
            'reason_recorded' => true,
        ]);
    }

    /** @param array<int, string> $movementReferences */
    public function releaseForAdjustment(ProductInventory $inventory, InventoryAllocationAccount $account, int $quantity, InventoryAdjustment $adjustment, User $actor, array &$movementReferences): void
    {
        if (DB::transactionLevel() === 0 || $quantity < 1) {
            throw new InventoryInvariantException('Adjustment reservation release requires an active transaction and positive quantity.');
        }
        $remaining = $quantity;
        $lines = InventoryAllocationReservationLine::query()
            ->where('account_id', $account->id)
            ->where('status', 'reserved')
            ->whereHas('reservation', fn ($query) => $query->where('product_inventory_id', $inventory->id)
                ->where('status', InventoryReservationStatus::Active->value))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($lines as $line) {
            if ($remaining === 0) {
                break;
            }
            $reservation = InventoryReservation::query()->lockForUpdate()->findOrFail($line->inventory_reservation_id);
            if ($reservation->order_item_id === null) {
                throw new InventoryInvariantException('Release the temporary stock hold through its authorized reservation workflow before adjusting reserved stock.');
            }
            $take = min($remaining, $line->quantity, $reservation->quantity);
            if ($take < 1 || $inventory->reserved_quantity < $take || $movementReferences === []) {
                throw new InventoryInvariantException('Reserved inventory cannot satisfy the adjustment release. Retry the adjustment.');
            }
            $before = $this->snapshot($inventory);
            $this->allocationLedger->releaseReservationAccountQuantity($reservation, $account, $take, $actor, $adjustment);
            $inventory->forceFill(['reserved_quantity' => $inventory->reserved_quantity - $take])->save();
            $newQuantity = $reservation->quantity - $take;
            $attributes = $newQuantity > 0 ? ['quantity' => $newQuantity] : [
                'status' => InventoryReservationStatus::Released,
                'release_idempotency_key' => (string) Str::uuid(),
                'released_by_user_id' => $actor->id,
                'released_at' => now(),
            ];
            $reservation->forceFill($attributes)->save();
            if ($newQuantity > 0 && $reservation->reservation_kind === InventoryReservationKind::BaseProduct) {
                $this->qcExceptionSales->sync($reservation, $reservation->orderItem()->with('order')->firstOrFail(), $actor);
            } elseif ($newQuantity === 0) {
                $this->qcExceptionSales->release($reservation, $actor);
            }
            $movement = $this->createMovement(
                $inventory, $actor, array_shift($movementReferences), $adjustment->movement_group,
                $reservation->reservation_kind === InventoryReservationKind::UpgradeComponent
                    ? StockMovementType::UpgradeComponentReservationRelease : StockMovementType::ReservationRelease,
                $take, 0, -$take, 0, $before, $reservation,
                'Unfulfilled reservation released for inventory adjustment '.$adjustment->reference,
                (string) Str::uuid(),
            );
            $this->activity->log('inventory.reservation_released', $actor, $reservation, [
                'reservation_reference' => $reservation->reference,
                'movement_reference' => $movement->reference,
                'inventory_adjustment_id' => $adjustment->id,
                'quantity' => $take,
                'reason_recorded' => true,
            ]);
            $remaining -= $take;
        }
        if ($remaining > 0) {
            throw new InventoryInvariantException('Unfulfilled reservation attribution cannot satisfy the adjustment release.');
        }
    }

    /**
     * Adjust an existing active reservation without replacing its unique reservation key or
     * responsibility attribution. Every delta gets its own immutable stock movement.
     */
    public function adjustOrderReservation(InventoryReservation $reservation, int $quantity, User $actor, string $movementReference, string $idempotencyKey, string $movementGroup, ?array $additionalAllocationSources = null): void
    {
        if (DB::transactionLevel() === 0 || $quantity < 1) {
            throw new InventoryInvariantException('A positive Order reservation adjustment requires an active transaction.');
        }

        $reservation = InventoryReservation::query()->lockForUpdate()->findOrFail($reservation->id);
        if ($reservation->status !== InventoryReservationStatus::Active) {
            throw new InventoryInvariantException('Only an active Order reservation can be amended.');
        }
        $delta = $quantity - $reservation->quantity;
        if ($delta === 0) {
            return;
        }

        $inventory = ProductInventory::query()->lockForUpdate()->findOrFail($reservation->product_inventory_id);
        if ($delta > 0 && $delta > $inventory->sellableQuantity()) {
            throw new InsufficientInventoryException('Insufficient Sellable inventory for the Order amendment.');
        }
        if ($delta < 0 && $inventory->reserved_quantity < -$delta) {
            throw new InventoryInvariantException('Reserved inventory is lower than the requested release.');
        }

        $before = $this->snapshot($inventory);
        $orderItem = null;
        if ($reservation->reservation_kind === InventoryReservationKind::BaseProduct) {
            $orderItem = $reservation->orderItem()->with('order')->firstOrFail();
            $this->allocationLedger->adjustReservation($reservation, $orderItem, $quantity, $actor, $additionalAllocationSources);
        }
        $inventory->forceFill(['reserved_quantity' => $inventory->reserved_quantity + $delta])->save();
        $reservation->forceFill(['quantity' => $quantity])->save();
        if ($orderItem !== null) {
            $this->qcExceptionSales->sync($reservation, $orderItem, $actor);
        }
        $component = $reservation->reservation_kind === InventoryReservationKind::UpgradeComponent;
        $type = $delta > 0
            ? ($component ? StockMovementType::UpgradeComponentReservation : StockMovementType::Reservation)
            : ($component ? StockMovementType::UpgradeComponentReservationRelease : StockMovementType::ReservationRelease);
        $this->createMovement(
            $inventory, $actor, $movementReference, $movementGroup, $type, abs($delta), 0, $delta, 0,
            $before, $reservation, 'Controlled Order amendment', $idempotencyKey,
        );
    }

    /** @return array{movement:StockMovement,unit_cost:string,total_value:string,inventory:ProductInventory} */
    public function fulfillUpgradeComponentReservation(
        InventoryReservation $reservation,
        OrderUpgradeExecution $execution,
        User $actor,
        string $movementReference,
        string $postingKey,
    ): array {
        return $this->consumeUpgradeComponent($reservation->product_inventory_id, $reservation->quantity, $execution, $actor, $movementReference, $postingKey, $reservation);
    }

    /** @return array{movement:StockMovement,unit_cost:string,total_value:string,inventory:ProductInventory} */
    public function consumeUpgradeComponentDirect(
        int $productId,
        int $warehouseId,
        int $quantity,
        OrderUpgradeExecution $execution,
        User $actor,
        string $movementReference,
        string $postingKey,
    ): array {
        $inventory = ProductInventory::query()->where('product_id', $productId)->where('warehouse_id', $warehouseId)->lockForUpdate()->firstOrFail();

        return $this->consumeUpgradeComponent($inventory->id, $quantity, $execution, $actor, $movementReference, $postingKey);
    }

    /** @return array{movement:StockMovement,inventory:ProductInventory,total_value:string} */
    public function recoverUpgradeComponent(
        Component $component,
        int $warehouseId,
        int $quantity,
        string $unitValue,
        bool $damaged,
        OrderUpgradeExecution $execution,
        User $actor,
        string $movementReference,
        string $postingKey,
    ): array {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Upgrade component recovery requires an active transaction.');
        }
        if ($quantity < 1 || bccomp($unitValue, '0', 4) < 0) {
            throw new InventoryInvariantException('Recovered component quantity or value is invalid.');
        }

        $inventory = $this->balances->lockOrCreate($component->product_id, $warehouseId);
        $before = $this->snapshot($inventory);
        $newAverage = $this->costs->weightedAverage($inventory->totalOnHand(), $inventory->average_cost, $quantity, $unitValue);
        $inventory->forceFill([
            'available_quantity' => $inventory->available_quantity + ($damaged ? 0 : $quantity),
            'damaged_quantity' => $inventory->damaged_quantity + ($damaged ? $quantity : 0),
            'average_cost' => $newAverage,
        ])->save();
        $movement = $this->createMovement(
            $inventory, $actor, $movementReference, $execution->selection->orderItem->order->fulfillment->movement_group,
            $damaged ? StockMovementType::UpgradeComponentRecoveryDamaged : StockMovementType::UpgradeComponentRecovery,
            $quantity, $damaged ? 0 : $quantity, 0, $damaged ? $quantity : 0,
            $before, $execution, $damaged ? 'OEM component recovered as damaged during upgrade' : 'OEM component recovered during upgrade',
            $postingKey, $unitValue,
        );

        return ['movement' => $movement, 'inventory' => $inventory, 'total_value' => bcmul((string) $quantity, $unitValue, 4)];
    }

    /** @return array{movement:StockMovement,unit_cost:string,total_value:string,inventory:ProductInventory} */
    private function consumeUpgradeComponent(
        int $inventoryId,
        int $quantity,
        OrderUpgradeExecution $execution,
        User $actor,
        string $movementReference,
        string $postingKey,
        ?InventoryReservation $reservation = null,
    ): array {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Upgrade component consumption requires an active transaction.');
        }

        $inventory = ProductInventory::query()->lockForUpdate()->findOrFail($inventoryId);
        if ($inventory->average_cost === null) {
            throw new InventoryInvariantException('An installed Component has no Inventory Average Cost.');
        }
        if ($reservation === null) {
            if ($quantity > $inventory->sellableQuantity()) {
                throw new InsufficientInventoryException('Insufficient upgrade Component inventory.');
            }
        } else {
            $reservation = InventoryReservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($reservation->reservation_kind !== InventoryReservationKind::UpgradeComponent
                || $reservation->status !== InventoryReservationStatus::Active
                || $reservation->quantity !== $quantity
                || $reservation->product_inventory_id !== $inventory->id
                || $inventory->available_quantity < $quantity
                || $inventory->reserved_quantity < $quantity) {
                throw new InventoryInvariantException('The upgrade Component reservation is invalid.');
            }
        }

        $unitCost = (string) $inventory->average_cost;
        $totalValue = bcmul((string) $quantity, $unitCost, 4);
        $before = $this->snapshot($inventory);
        $this->allocationLedger->ensureShadowCoverage($inventory, $actor);
        if ($reservation !== null) {
            $this->allocationLedger->fulfill($reservation, $actor);
        } else {
            $this->allocationLedger->consumeDirectQuantity($execution->selection->orderItem, $inventory, $quantity, $actor);
        }
        $reservedDelta = $reservation === null ? 0 : -$quantity;
        $inventory->forceFill([
            'available_quantity' => $inventory->available_quantity - $quantity,
            'reserved_quantity' => $inventory->reserved_quantity + $reservedDelta,
        ])->save();
        if ($reservation !== null) {
            $reservation->forceFill([
                'status' => InventoryReservationStatus::Fulfilled,
                'fulfilled_by_user_id' => $actor->id,
                'fulfilled_at' => now(),
            ])->save();
        }
        $movement = $this->createMovement(
            $inventory, $actor, $movementReference, $execution->selection->orderItem->order->fulfillment->movement_group,
            StockMovementType::UpgradeComponentInstall, $quantity, -$quantity, $reservedDelta, 0,
            $before, $execution, 'Component installed during Order upgrade', $postingKey, $unitCost,
        );

        return ['movement' => $movement, 'unit_cost' => $unitCost, 'total_value' => $totalValue, 'inventory' => $inventory];
    }

    public function fulfillOrderItem(
        OrderItem $orderItem,
        OrderFulfillment $fulfillment,
        User $actor,
        string $movementReference,
        string $postingKey,
        ?InventoryReservation $reservation = null,
        ?int $responsibilityAssignmentId = null,
        ?array $exactAllocationSources = null,
    ): OrderFulfillmentItem {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Order fulfilment requires an active transaction.');
        }

        if (! function_exists('bcmul')) {
            throw new ExactDecimalUnavailableException('BCMath is required for immutable COGS calculation.');
        }

        $inventory = ProductInventory::query()
            ->where('product_id', $orderItem->product_id)
            ->where('warehouse_id', $orderItem->order->warehouse_id)
            ->lockForUpdate()
            ->firstOrFail();
        $quantity = $orderItem->ordered_quantity;
        $this->allocationLedger->ensureShadowCoverage($inventory, $actor);

        if ($inventory->average_cost === null) {
            throw new InventoryInvariantException("{$orderItem->sku} has no Inventory Average Cost and cannot be fulfilled.");
        }

        if ($reservation === null) {
            if ($quantity > $inventory->sellableQuantity()) {
                throw new InsufficientInventoryException("Insufficient Sellable inventory for {$orderItem->sku}.");
            }
        } else {
            $reservation = InventoryReservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if ($reservation->order_item_id !== $orderItem->id
                || $reservation->status !== InventoryReservationStatus::Active
                || $reservation->quantity !== $quantity
                || $reservation->product_inventory_id !== $inventory->id
                || $reservation->product_id !== $orderItem->product_id
                || $reservation->warehouse_id !== $orderItem->order->warehouse_id) {
                throw new InventoryInvariantException('The Order reservation does not match the full fulfilment quantity.');
            }

            if ($inventory->available_quantity < $quantity || $inventory->reserved_quantity < $quantity) {
                throw new InventoryInvariantException('Inventory balances cannot satisfy the linked Order reservation.');
            }
        }

        $unitCost = $inventory->average_cost;
        $cogsTotal = bcmul((string) $quantity, $unitCost, 4);
        $fulfillmentItem = OrderFulfillmentItem::query()->create([
            'order_fulfillment_id' => $fulfillment->id,
            'order_item_id' => $orderItem->id,
            'product_inventory_id' => $inventory->id,
            'product_id' => $inventory->product_id,
            'warehouse_id' => $inventory->warehouse_id,
            'quantity' => $quantity,
            'inventory_unit_cost' => $unitCost,
            'cogs_total' => $cogsTotal,
            'posting_key' => $postingKey,
            'created_at' => now(),
        ]);
        if ($reservation === null && $responsibilityAssignmentId !== null) {
            $this->allocations->recordFulfilment($responsibilityAssignmentId, $fulfillmentItem);
        }
        $before = $this->snapshot($inventory);
        if ($reservation === null) {
            if ($exactAllocationSources === null) {
                $this->allocationLedger->consumeDirect($orderItem, $inventory, $actor);
            } else {
                $this->allocationLedger->consumeDirectExact($orderItem, $inventory, $quantity, $exactAllocationSources, $actor);
            }
        } elseif ($reservation->reservation_kind === InventoryReservationKind::BaseProduct) {
            $this->allocationLedger->fulfill($reservation, $actor);
            $this->qcExceptionSales->fulfill($reservation, $actor);
        }
        $reservedDelta = $reservation === null ? 0 : -$quantity;
        $inventory->forceFill([
            'available_quantity' => $inventory->available_quantity - $quantity,
            'reserved_quantity' => $inventory->reserved_quantity + $reservedDelta,
        ])->save();

        if ($reservation !== null) {
            $reservation->forceFill([
                'status' => InventoryReservationStatus::Fulfilled,
                'fulfilled_by_user_id' => $actor->id,
                'fulfilled_at' => now(),
            ])->save();
        }

        $movement = $this->createMovement(
            $inventory,
            $actor,
            $movementReference,
            $fulfillment->movement_group,
            StockMovementType::OrderFulfillment,
            $quantity,
            -$quantity,
            $reservedDelta,
            0,
            $before,
            $fulfillmentItem,
            'Sales Order fulfilment',
            $postingKey,
            $unitCost,
        );
        $this->activity->log('inventory.order_fulfilled', $actor, $fulfillmentItem, [
            'order_id' => $orderItem->order_id,
            'fulfillment_reference' => $fulfillment->reference,
            'movement_reference' => $movement->reference,
            'product_inventory_id' => $inventory->id,
            'quantity' => $quantity,
            'used_reservation' => $reservation !== null,
        ]);

        return $fulfillmentItem;
    }

    private function moveDamaged(int $inventoryId, int $quantity, string $reason, string $idempotencyKey, User $actor, bool $restore): InventoryMutationResult
    {
        $validated = $this->validateQuantityRequest($inventoryId, $quantity, $reason, $idempotencyKey);
        $permission = $restore ? InventoryPermission::RestoreDamaged : InventoryPermission::MarkDamaged;
        $inventoryForAuthorization = ProductInventory::query()->findOrFail($validated['product_inventory_id']);
        $this->authorization->authorize($actor, $permission, $inventoryForAuthorization);

        if ($existing = StockMovement::query()->where('idempotency_key', $validated['idempotency_key'])->first()) {
            $expectedType = $restore ? StockMovementType::RestoreDamaged : StockMovementType::MarkDamaged;

            if ($existing->product_inventory_id !== $validated['product_inventory_id']
                || $existing->quantity !== $validated['quantity']
                || $existing->movement_type !== $expectedType
                || $existing->reason !== $validated['reason']) {
                throw new DuplicateInventoryPostingException('The idempotency key belongs to a different inventory operation.');
            }

            return new InventoryMutationResult($existing->inventory()->firstOrFail(), collect([$existing]));
        }

        $movementReference = $this->references->nextStockMovementReference();

        return DB::transaction(function () use ($validated, $actor, $restore, $permission, $movementReference): InventoryMutationResult {
            $inventory = $this->balances->lock($validated['product_inventory_id']);
            $this->authorization->authorize($actor, $permission, $inventory);
            $inventory->load(['product', 'warehouse']);

            if (! $restore) {
                $this->assertActive($inventory->product, $inventory->warehouse);
            }

            if ($restore && $validated['quantity'] > $inventory->damaged_quantity) {
                throw new InsufficientInventoryException('The restore quantity exceeds Damaged inventory.');
            }

            if (! $restore && $validated['quantity'] > $inventory->sellableQuantity()) {
                throw new InsufficientInventoryException('Only Sellable inventory can be marked damaged.');
            }

            if (! $restore) {
                $this->allocationLedger->ensureShadowCoverage($inventory, $actor);
            }

            $before = $this->snapshot($inventory);
            $availableDelta = $restore ? $validated['quantity'] : -$validated['quantity'];
            $damagedDelta = $restore ? -$validated['quantity'] : $validated['quantity'];
            $inventory->forceFill([
                'available_quantity' => $inventory->available_quantity + $availableDelta,
                'damaged_quantity' => $inventory->damaged_quantity + $damagedDelta,
            ])->save();
            $movement = $this->createMovement(
                $inventory,
                $actor,
                $movementReference,
                (string) Str::uuid(),
                $restore ? StockMovementType::RestoreDamaged : StockMovementType::MarkDamaged,
                $validated['quantity'],
                $availableDelta,
                0,
                $damagedDelta,
                $before,
                null,
                $validated['reason'],
                $validated['idempotency_key'],
            );
            if ($restore) {
                $this->allocationLedger->restoreDamaged($inventory, $validated['quantity'], $movement, $actor);
            } else {
                $this->allocationLedger->markDamaged($inventory, $validated['quantity'], $movement, $actor);
            }
            $event = $restore ? 'inventory.damaged_restored' : 'inventory.marked_damaged';
            $this->activity->log($event, $actor, $inventory, [
                'movement_reference' => $movement->reference,
                'product_inventory_id' => $inventory->id,
                'quantity' => $validated['quantity'],
                'reason_recorded' => true,
            ]);

            return new InventoryMutationResult($inventory->refresh(), collect([$movement]));
        }, 5);
    }

    public function dispatchTransferItem(StockTransferItem $item, ProductInventory $inventory, User $actor, string $movementReference, string $movementGroup, ?int $quantity = null, ?string $postingKey = null, ?array $sources = null): StockMovement
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Stock Transfer dispatch requires an active transaction.');
        }

        // The caller holds this row; consuming/resizing a transfer reservation
        // updates another model instance before physical dispatch is posted.
        $inventory->refresh();
        $quantity ??= $item->quantity;
        if ($quantity < 1 || $quantity > ($item->quantity - $item->dispatched_quantity) || $inventory->product_id !== $item->product_id || $quantity > $inventory->sellableQuantity()) {
            throw new InsufficientInventoryException("Insufficient Sellable inventory for {$item->sku}.");
        }

        if ($inventory->average_cost === null) {
            throw new InventoryInvariantException("Positive transferable inventory for {$item->sku} requires an average cost.");
        }

        if (! $inventory->allocationBalances()->exists()) {
            $this->allocationLedger->ensureShadowCoverage($inventory, $actor);
        }
        $before = $this->snapshot($inventory);
        $inventory->forceFill(['available_quantity' => $inventory->available_quantity - $quantity])->save();
        $movement = $this->createMovement($inventory, $actor, $movementReference, $movementGroup, StockMovementType::TransferDispatch, $quantity, -$quantity, 0, 0, $before, $item, 'Stock Transfer dispatch', $postingKey ?? $item->posting_key, $inventory->average_cost);
        // Unreserved company transfers may only use unallocated stock.
        $sources ??= [$this->allocationLedger->systemAccount()->id => $quantity];
        $this->allocationLedger->dispatchTransfer($item, $inventory, $quantity, $actor, $sources);
        $this->activity->log('inventory.transfer_out', $actor, $item, ['transfer_id' => $item->stock_transfer_id, 'product_id' => $item->product_id, 'source_warehouse_id' => $inventory->warehouse_id, 'quantity' => $quantity]);

        return $movement;
    }

    public function receiveTransferItem(StockTransferItem $item, int $destinationWarehouseId, User $actor, string $movementReference, string $movementGroup, ?int $quantity = null, ?string $postingKey = null): array
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Stock Transfer receipt requires an active transaction.');
        }

        $quantity ??= $item->inTransitQuantity();
        if ($quantity < 1 || $quantity > $item->inTransitQuantity()) {
            throw new InventoryInvariantException('Received quantity exceeds the remaining in-transit quantity.');
        }
        $inventory = $this->balances->lockOrCreate($item->product_id, $destinationWarehouseId);
        $before = $this->snapshot($inventory);
        $newAverage = $this->costs->weightedAverage($inventory->totalOnHand(), $inventory->average_cost, $quantity, (string) $item->dispatch_unit_cost);
        $inventory->forceFill(['available_quantity' => $inventory->available_quantity + $quantity, 'average_cost' => $newAverage])->save();
        $movement = $this->createMovement($inventory, $actor, $movementReference, $movementGroup, StockMovementType::TransferReceipt, $quantity, $quantity, 0, 0, $before, $item, 'Stock Transfer receipt', $postingKey, (string) $item->dispatch_unit_cost);
        $this->allocationLedger->completeTransfer($item, $inventory, $actor, false, $quantity);
        $this->activity->log('inventory.transfer_in', $actor, $item, ['transfer_id' => $item->stock_transfer_id, 'product_id' => $item->product_id, 'destination_warehouse_id' => $destinationWarehouseId, 'quantity' => $quantity]);

        return [$inventory, $movement];
    }

    public function returnTransferItemToSource(StockTransferItem $item, User $actor, string $movementReference, string $movementGroup): array
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Stock Transfer return requires an active transaction.');
        }

        $quantity = $item->inTransitQuantity();
        if ($quantity < 1) {
            throw new InventoryInvariantException('No transfer units remain in transit to return.');
        }
        $inventory = $this->balances->lockOrCreate($item->product_id, $item->transfer->source_warehouse_id);
        $before = $this->snapshot($inventory);
        $newAverage = $this->costs->weightedAverage($inventory->totalOnHand(), $inventory->average_cost, $quantity, (string) $item->dispatch_unit_cost);
        $inventory->forceFill(['available_quantity' => $inventory->available_quantity + $quantity, 'average_cost' => $newAverage])->save();
        $movement = $this->createMovement($inventory, $actor, $movementReference, $movementGroup, StockMovementType::TransferReturnedToSource, $quantity, $quantity, 0, 0, $before, $item, 'Stock Transfer returned to source', null, (string) $item->dispatch_unit_cost);
        $this->allocationLedger->completeTransfer($item, $inventory, $actor, true, $quantity);
        $this->activity->log('inventory.transfer_in', $actor, $item, ['transfer_id' => $item->stock_transfer_id, 'product_id' => $item->product_id, 'destination_warehouse_id' => $inventory->warehouse_id, 'quantity' => $quantity, 'returned_to_source' => true]);

        return [$inventory, $movement];
    }

    private function postInboundMovement(ProductInventory $inventory, OpeningStockEntry $entry, User $actor, string $reference, string $movementGroup, int $quantity, string $unitCost, bool $available): StockMovement
    {
        $before = $this->snapshot($inventory);
        $newAverage = $this->costs->weightedAverage($inventory->totalOnHand(), $inventory->average_cost, $quantity, $unitCost);
        $availableDelta = $available ? $quantity : 0;
        $damagedDelta = $available ? 0 : $quantity;
        $inventory->forceFill([
            'available_quantity' => $inventory->available_quantity + $availableDelta,
            'damaged_quantity' => $inventory->damaged_quantity + $damagedDelta,
            'average_cost' => $newAverage,
        ])->save();

        return $this->createMovement(
            $inventory,
            $actor,
            $reference,
            $movementGroup,
            StockMovementType::OpeningStock,
            $quantity,
            $availableDelta,
            0,
            $damagedDelta,
            $before,
            $entry,
            $entry->reason,
            null,
            $this->costs->normalize($unitCost),
        );
    }

    /** @param array{available:int,reserved:int,damaged:int,average:?string} $before */
    private function createMovement(ProductInventory $inventory, User $actor, string $reference, string $movementGroup, StockMovementType $type, int $quantity, int $availableDelta, int $reservedDelta, int $damagedDelta, array $before, mixed $source, string $reason, ?string $idempotencyKey, ?string $unitCost = null): StockMovement
    {
        return StockMovement::query()->create([
            'reference' => $reference,
            'movement_group' => $movementGroup,
            'idempotency_key' => $idempotencyKey,
            'product_inventory_id' => $inventory->id,
            'product_id' => $inventory->product_id,
            'warehouse_id' => $inventory->warehouse_id,
            'movement_type' => $type,
            'quantity' => $quantity,
            'available_delta' => $availableDelta,
            'reserved_delta' => $reservedDelta,
            'damaged_delta' => $damagedDelta,
            'available_before' => $before['available'],
            'available_after' => $inventory->available_quantity,
            'reserved_before' => $before['reserved'],
            'reserved_after' => $inventory->reserved_quantity,
            'damaged_before' => $before['damaged'],
            'damaged_after' => $inventory->damaged_quantity,
            'unit_cost' => $unitCost,
            'average_cost_before' => $before['average'],
            'average_cost_after' => $inventory->average_cost,
            'source_type' => $source?->getMorphClass(),
            'source_id' => $source?->getKey(),
            'reason' => $reason,
            'actor_user_id' => $actor->id,
            'occurred_at' => now(),
        ]);
    }

    /** @return array{available:int,reserved:int,damaged:int,average:?string} */
    private function snapshot(ProductInventory $inventory): array
    {
        return [
            'available' => $inventory->available_quantity,
            'reserved' => $inventory->reserved_quantity,
            'damaged' => $inventory->damaged_quantity,
            'marketplace_non_sellable' => $inventory->marketplace_non_sellable_quantity,
            'marketplace_non_sellable_value' => $inventory->marketplace_non_sellable_value,
            'average' => $inventory->average_cost,
        ];
    }

    /** @return array<string, mixed> */
    private function validateQuantityRequest(int $inventoryId, int $quantity, string $reason, string $idempotencyKey): array
    {
        return Validator::make([
            'product_inventory_id' => $inventoryId,
            'quantity' => $quantity,
            'reason' => trim($reason),
            'idempotency_key' => $idempotencyKey,
        ], [
            'product_inventory_id' => ['required', 'integer', 'exists:product_inventories,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
        ])->validate();
    }

    private function assertOpeningEligible(int $productId, int $warehouseId): void
    {
        $product = Product::query()->findOrFail($productId);
        $warehouse = Warehouse::query()->findOrFail($warehouseId);
        $this->assertActive($product, $warehouse);

        if (OpeningStockEntry::query()->where('product_id', $productId)->where('warehouse_id', $warehouseId)->exists()
            || StockMovement::query()->where('product_id', $productId)->where('warehouse_id', $warehouseId)->exists()) {
            throw new DuplicateInventoryPostingException('Opening Stock is prohibited after any inventory history exists.');
        }
    }

    private function assertActive(Product $product, Warehouse $warehouse): void
    {
        if ($product->status !== ProductStatus::Active || ! $warehouse->status) {
            throw new InactiveInventorySubjectException('This inventory operation requires an active Product and Warehouse.');
        }
    }

    private function resultFor(int $productId, int $warehouseId, mixed $source): InventoryMutationResult
    {
        $inventory = ProductInventory::query()->where('product_id', $productId)->where('warehouse_id', $warehouseId)->firstOrFail();
        $movements = StockMovement::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->get();

        return new InventoryMutationResult($inventory, $movements, $source);
    }
}
