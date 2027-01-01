<?php

namespace App\Services\Qc;

use App\Enums\EmployeeRole;
use App\Enums\InventoryLocationType;
use App\Enums\ProductCondition;
use App\Enums\QcPermission;
use App\Enums\StockTransferPermission;
use App\Enums\StockTransferStatus;
use App\Models\QcCertificate;
use App\Models\QcDevice;
use App\Models\QcDeviceClaim;
use App\Models\QcStockTransferAssignment;
use App\Models\QcStockTransferException;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActivityLogger;
use App\Services\Authorization\QcAuthorization;
use App\Services\Authorization\StockTransferAuthorization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class QcStockTransferAssignmentService
{
    public function canApproveException(User $actor, StockTransfer $transfer): bool
    {
        return in_array($transfer->status, [StockTransferStatus::Draft, StockTransferStatus::Dispatched], true)
            && app(StockTransferAuthorization::class)->allows($actor, StockTransferPermission::Dispatch, $transfer)
            && app(RenewedStockQcExceptionService::class)->canRelease($actor)
            && app(QcStockTransferReadinessService::class)->isRequired($transfer);
    }

    public function canRevokeException(User $actor, StockTransfer $transfer): bool
    {
        return $transfer->status === StockTransferStatus::Draft
            && app(StockTransferAuthorization::class)->allows($actor, StockTransferPermission::Dispatch, $transfer)
            && app(QcAuthorization::class)->allows($actor, QcPermission::ReleaseWithoutQc);
    }

    public function approveException(StockTransfer $transfer, int $itemId, int $quantity, string $reason, string $idempotencyKey, User $actor): QcStockTransferException
    {
        $data = Validator::make(['quantity' => $quantity, 'reason' => trim($reason), 'idempotency_key' => $idempotencyKey], [
            'quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
        ])->validate();

        return DB::transaction(function () use ($transfer, $itemId, $data, $actor): QcStockTransferException {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            throw_unless($this->canApproveException($actor, $transfer), AuthorizationException::class);
            $existing = QcStockTransferException::query()->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                if ($existing->stock_transfer_id !== (int) $transfer->id || $existing->stock_transfer_item_id !== $itemId
                    || $existing->quantity !== $data['quantity'] || $existing->reason !== $data['reason'] || $existing->approved_by_user_id !== (int) $actor->id) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This approval reference belongs to a different request.']);
                }

                return $existing;
            }

            $locations = Warehouse::query()->whereIn('id', [$transfer->source_warehouse_id, $transfer->destination_warehouse_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $locations->get($transfer->source_warehouse_id);
            $destination = $locations->get($transfer->destination_warehouse_id);
            if (! $source?->status || ! $destination?->status || $source->id === $destination->id
                || $source->location_type === InventoryLocationType::Transit || $destination->location_type !== InventoryLocationType::MarketplaceFulfilment) {
                throw ValidationException::withMessages(['stock_transfer_item_id' => 'Select an active source and Marketplace Fulfilment destination.']);
            }
            $items = StockTransferItem::query()->where('stock_transfer_id', $transfer->id)->with('product')->orderBy('id')->lockForUpdate()->get();
            $item = $items->firstWhere('id', $itemId);
            if (! $item || $item->product?->condition !== ProductCondition::Renewed) {
                throw ValidationException::withMessages(['stock_transfer_item_id' => 'Select a Renewed item on this transfer.']);
            }
            $line = collect(app(QcStockTransferReadinessService::class)->forExceptionApproval($transfer)['lines'])->firstWhere('stock_transfer_item_id', $itemId);
            if ($line['exception_blocked'] || $line['status'] === 'attention_required') {
                throw ValidationException::withMessages(['stock_transfer_item_id' => 'Resolve current pending, failed or rework QC and invalid assignments before approving an exception for this source SKU.']);
            }
            if ($data['quantity'] > $line['remaining']) {
                throw ValidationException::withMessages(['quantity' => 'The exception exceeds the remaining quantity without QC coverage.']);
            }
            throw_unless($this->canApproveException($actor, $transfer), AuthorizationException::class);

            $exception = QcStockTransferException::query()->create([
                'stock_transfer_id' => $transfer->id, 'stock_transfer_item_id' => $item->id, 'product_id' => $item->product_id,
                'source_warehouse_id' => $transfer->source_warehouse_id, 'destination_warehouse_id' => $transfer->destination_warehouse_id,
                'requested_quantity' => $item->quantity, 'quantity' => $data['quantity'], 'reason' => $data['reason'],
                'approved_by_user_id' => $actor->id, 'approved_at' => now(), 'idempotency_key' => $data['idempotency_key'],
            ]);
            app(ActivityLogger::class)->log('qc.stock_transfer_exception_approved', $actor, $item, [
                'exception_id' => $exception->id, 'transfer_reference' => $transfer->reference,
                'quantity' => $exception->quantity, 'reason_recorded' => true,
            ], 'QC-exempt quantity approved; no physical inspection or stock posting.');

            return $exception;
        }, 5);
    }

    public function revokeException(StockTransfer $transfer, QcStockTransferException $exception, string $reason, User $actor): QcStockTransferException
    {
        $reason = Validator::make(['reason' => trim($reason)], ['reason' => ['required', 'string', 'min:10', 'max:2000']])->validate()['reason'];

        return DB::transaction(function () use ($transfer, $exception, $reason, $actor): QcStockTransferException {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            throw_unless($this->canRevokeException($actor, $transfer), AuthorizationException::class);
            $item = $transfer->items()->orderBy('id')->lockForUpdate()->findOrFail($exception->stock_transfer_item_id);
            $exception = QcStockTransferException::query()->where('stock_transfer_id', $transfer->id)->lockForUpdate()->findOrFail($exception->id);
            $this->revokeExceptionLocked($exception, $item, $reason, $actor);

            return $exception;
        }, 5);
    }

    private function revokeExceptionLocked(QcStockTransferException $exception, StockTransferItem $item, string $reason, User $actor): void
    {
        if ($exception->revoked_at !== null) {
            return;
        }
        $exception->fill(['revoked_at' => now(), 'revoked_by_user_id' => $actor->id, 'revocation_reason' => trim($reason)])->save();
        app(ActivityLogger::class)->log('qc.stock_transfer_exception_revoked', $actor, $item, ['exception_id' => $exception->id, 'quantity' => $exception->quantity, 'reason_recorded' => true]);
    }

    public function assignScan(
        StockTransfer $transfer,
        string $code,
        User $actor,
        ?string $physicalSerial = null,
        ?int $stockTransferItemId = null,
    ): QcStockTransferAssignment {
        $this->authorizeAssignment($actor, $transfer);
        Validator::make([
            'code' => $code,
            'physical_serial' => $physicalSerial,
            'stock_transfer_item_id' => $stockTransferItemId,
        ], [
            'code' => ['required', 'string', 'max:2048'],
            'physical_serial' => ['nullable', 'string', 'max:100'],
            'stock_transfer_item_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();

        $scanned = app(QcCertificateScanResolver::class)->resolve($code, 'code');

        return DB::transaction(function () use ($transfer, $scanned, $physicalSerial, $stockTransferItemId, $actor): QcStockTransferAssignment {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            $this->authorizeAssignment($actor, $transfer);
            if (! in_array($transfer->status, [StockTransferStatus::Draft, StockTransferStatus::Dispatched], true)) {
                throw ValidationException::withMessages(['stock_transfer_id' => 'QC units may only be assigned to Draft transfers or outstanding items of an In Transit transfer.']);
            }

            $locations = Warehouse::query()->whereIn('id', [$transfer->source_warehouse_id, $transfer->destination_warehouse_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $locations->get($transfer->source_warehouse_id);
            $destination = $locations->get($transfer->destination_warehouse_id);
            if (! $source || ! $destination || $destination->location_type !== InventoryLocationType::MarketplaceFulfilment) {
                throw ValidationException::withMessages(['stock_transfer_id' => 'QC transfer assignment is only available for a Marketplace Fulfilment destination.']);
            }

            $items = StockTransferItem::query()->where('stock_transfer_id', $transfer->id)->with('product')->orderBy('id')->lockForUpdate()->get();
            $device = QcDevice::query()->lockForUpdate()->findOrFail($scanned->device_id);
            $certificate = QcCertificate::query()->lockForUpdate()->findOrFail($scanned->id);
            $inspection = $certificate->inspection()->lockForUpdate()->firstOrFail();
            $certificate->setRelation('device', $device)->setRelation('inspection', $inspection);

            if (filled($physicalSerial) && QcInspectionService::serialKey($physicalSerial) !== QcInspectionService::serialKey($device->serial)) {
                throw ValidationException::withMessages(['physical_serial' => 'The physical Serial / IMEI does not match the scanned QC device. Do not move this unit.']);
            }

            app(QcCertificateEligibilityService::class)->assertValidForTransfer($certificate, $device->product_id, $source->id, locked: true);

            $activeAssignments = QcStockTransferAssignment::query()->active()->where('stock_transfer_id', $transfer->id)->get()->groupBy('stock_transfer_item_id');
            $exemptByItem = QcStockTransferException::query()->active()->where('stock_transfer_id', $transfer->id)->get()->groupBy('stock_transfer_item_id')->map->sum('quantity');
            $existing = QcStockTransferAssignment::query()->where('active_device_id', $device->id)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->stock_transfer_id === (int) $transfer->id
                    && ($stockTransferItemId === null || $existing->stock_transfer_item_id === $stockTransferItemId)
                    && $existing->qc_certificate_id === $certificate->id) {
                    $existingItem = $items->first(fn (StockTransferItem $candidate): bool => (int) $candidate->id === (int) $existing->stock_transfer_item_id
                        && (int) $candidate->product_id === (int) $device->product_id
                        && app(RenewedQcRequirement::class)->conditionRequires($candidate->product?->condition));
                    if (! $existingItem || $existing->certificate_version !== $certificate->version) {
                        throw ValidationException::withMessages(['code' => 'This QC device assignment no longer matches an eligible Transfer Item and current certificate.']);
                    }
                    app(QcDeviceClaimService::class)->assertAvailable($device->id, transferAssignment: $existing);

                    return $existing->load(['transferItem', 'device', 'certificate.inspection']);
                }
                throw ValidationException::withMessages(['code' => 'This QC device is already assigned to another Stock Transfer or Transfer Item. Release the Draft assignment before reusing it.']);
            }

            $item = $this->matchItem($items, $activeAssignments, (int) $device->product_id, $stockTransferItemId, $exemptByItem);
            app(QcDeviceClaimService::class)->assertAvailable($device->id);
            $lineAssignments = $activeAssignments->get($item->id, collect());
            if ($lineAssignments->count() + (int) $exemptByItem->get($item->id, 0) >= (int) $item->quantity) {
                throw ValidationException::withMessages(['stock_transfer_item_id' => 'All required QC units are already assigned to this Transfer Item.']);
            }

            $assignment = QcStockTransferAssignment::query()->create([
                'stock_transfer_id' => $transfer->id,
                'stock_transfer_item_id' => $item->id,
                'qc_device_id' => $device->id,
                'qc_certificate_id' => $certificate->id,
                'active_device_id' => $device->id,
                'certificate_version' => $certificate->version,
                'assigned_by_user_id' => $actor->id,
                'assigned_at' => now(),
            ]);
            app(QcDeviceClaimService::class)->claimStockTransferAssignment($assignment, $actor);
            app(ActivityLogger::class)->log('qc.stock_transfer_device_assigned', $actor, $assignment, [
                'transfer_reference' => $transfer->reference,
                'stock_transfer_item_id' => $item->id,
                'qc_reference' => $device->reference,
                'certificate_version' => $certificate->version,
            ]);

            return $assignment->load(['transferItem', 'device', 'certificate.inspection']);
        }, 5);
    }

    public function release(StockTransfer $transfer, QcStockTransferAssignment $assignment, string $reason, User $actor): QcStockTransferAssignment
    {
        $this->authorizeRelease($actor, $transfer);
        $reason = Validator::make(['release_reason' => trim($reason)], ['release_reason' => ['required', 'string', 'max:2000']])->validate()['release_reason'];

        return DB::transaction(function () use ($transfer, $assignment, $reason, $actor): QcStockTransferAssignment {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            $this->authorizeRelease($actor, $transfer);
            if ($transfer->status !== StockTransferStatus::Draft) {
                throw ValidationException::withMessages(['assignment_id' => 'QC device assignments cannot be released after Stock Transfer dispatch.']);
            }

            $item = StockTransferItem::query()->where('stock_transfer_id', $transfer->id)->lockForUpdate()->findOrFail($assignment->stock_transfer_item_id);
            QcDevice::query()->whereKey($assignment->qc_device_id)->lockForUpdate()->firstOrFail();
            $assignment = QcStockTransferAssignment::query()->where('stock_transfer_id', $transfer->id)->lockForUpdate()->findOrFail($assignment->id);
            if ($assignment->released_at !== null) {
                return $assignment;
            }

            $this->releaseLocked($assignment, $reason, $actor);

            return $assignment->refresh()->load(['transferItem', 'device', 'certificate.inspection']);
        }, 5);
    }

    /** Called inside StockTransferService::cancel's already-open transaction. */
    public function releaseForDraftCancellation(StockTransfer $transfer, string $reason, User $actor): void
    {
        $items = StockTransferItem::query()->where('stock_transfer_id', $transfer->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach (QcStockTransferException::query()->active()->where('stock_transfer_id', $transfer->id)->orderBy('id')->lockForUpdate()->get() as $exception) {
            $this->revokeExceptionLocked($exception, $items->get($exception->stock_transfer_item_id), $reason, $actor);
        }
        $assignments = QcStockTransferAssignment::query()->active()->where('stock_transfer_id', $transfer->id)->orderBy('qc_device_id')->get();
        $this->lockDevices($assignments);
        $assignments = QcStockTransferAssignment::query()->active()->where('stock_transfer_id', $transfer->id)->orderBy('qc_device_id')->lockForUpdate()->get();

        foreach ($assignments as $assignment) {
            $this->releaseLocked($assignment, $reason, $actor);
        }
    }

    /** Called only after the existing inventory return-to-source posting has succeeded in its transaction. */
    public function releaseAfterReturnToSource(StockTransfer $transfer, string $reason, User $actor): void
    {
        $assignments = QcStockTransferAssignment::query()->active()->where('stock_transfer_id', $transfer->id)->orderBy('qc_device_id')->get();
        $this->lockDevices($assignments);
        $assignments = QcStockTransferAssignment::query()->active()->where('stock_transfer_id', $transfer->id)->orderBy('qc_device_id')->lockForUpdate()->get();

        foreach ($assignments as $assignment) {
            $this->releaseLocked($assignment, $reason, $actor);
        }
    }

    private function matchItem(Collection $items, Collection $activeAssignments, int $productId, ?int $selectedId, Collection $exemptByItem): StockTransferItem
    {
        $eligible = $items->filter(fn (StockTransferItem $item): bool => (int) $item->product_id === $productId
            && app(RenewedQcRequirement::class)->conditionRequires($item->product?->condition)
            && (int) $item->dispatched_quantity < (int) $item->quantity
            && ($activeAssignments->get((int) $item->id, collect())->count() + (int) $exemptByItem->get($item->id, 0) < (int) $item->quantity));

        if ($selectedId !== null) {
            $item = $items->firstWhere('id', $selectedId);
            if (! $item || ! $eligible->contains(fn (StockTransferItem $candidate): bool => (int) $candidate->id === (int) $item->id)) {
                throw ValidationException::withMessages(['stock_transfer_item_id' => 'Select a remaining Renewed Transfer Item that matches this QC device Product.']);
            }

            return $item;
        }

        $item = $eligible->first();
        if (! $item) {
            throw ValidationException::withMessages(['code' => 'No remaining Renewed Transfer Item matches this QC device Product.']);
        }

        return $item;
    }

    private function authorizeAssignment(User $actor, StockTransfer $transfer): void
    {
        $viewPermission = $actor->employee?->role === EmployeeRole::Technician
            ? QcPermission::ViewMarketplaceTransferAssignments
            : QcPermission::ViewOrderAssignments;
        app(QcAuthorization::class)->authorize($actor, $viewPermission);
        app(QcAuthorization::class)->authorize($actor, QcPermission::AssignMarketplaceTransferDevice);
        throw_unless(app(QcTransferDemandService::class)->canViewTransfer($actor, $transfer), AuthorizationException::class);
    }

    private function authorizeRelease(User $actor, StockTransfer $transfer): void
    {
        app(StockTransferAuthorization::class)->authorize($actor, StockTransferPermission::Dispatch, $transfer);
        app(QcAuthorization::class)->authorize($actor, QcPermission::ViewOrderAssignments);
        app(QcAuthorization::class)->authorize($actor, QcPermission::ReleaseMarketplaceTransferDevice);
    }

    private function lockDevices($assignments): void
    {
        $deviceIds = $assignments->pluck('qc_device_id')->unique()->sort()->values();
        if ($deviceIds->isNotEmpty()) {
            QcDevice::query()->whereIn('id', $deviceIds)->orderBy('id')->lockForUpdate()->get();
            QcDeviceClaim::query()->active()->whereIn('active_device_id', $deviceIds)->orderBy('active_device_id')->lockForUpdate()->get();
        }
    }

    private function releaseLocked(QcStockTransferAssignment $assignment, string $reason, User $actor): void
    {
        if ($assignment->released_at !== null) {
            return;
        }

        $assignment->fill(['active_device_id' => null, 'released_at' => now(), 'released_by_user_id' => $actor->id, 'release_reason' => trim($reason)])->save();
        app(QcDeviceClaimService::class)->releaseStockTransferAssignment($assignment, $reason, $actor);
        app(ActivityLogger::class)->log('qc.stock_transfer_device_released', $actor, $assignment, [
            'transfer_reference' => $assignment->transfer()->value('reference'),
            'stock_transfer_item_id' => $assignment->stock_transfer_item_id,
            'qc_reference' => $assignment->device()->value('reference'),
            'release_reason_recorded' => true,
        ]);
    }
}
