<?php

namespace App\Services\Qc;

use App\Enums\InventoryLocationType;
use App\Enums\ProductCondition;
use App\Enums\QcInspectionStatus;
use App\Exceptions\InvalidStockTransferTransitionException;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\QcDevice;
use App\Models\QcDeviceClaim;
use App\Models\QcInspection;
use App\Models\QcStockTransferAssignment;
use App\Models\QcStockTransferException;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActivityLogger;

class QcStockTransferReadinessService
{
    public function forTransfer(StockTransfer $transfer): array
    {
        return $this->readiness($transfer, lock: false);
    }

    /** Must be called with the transfer row locked, inside its transaction. */
    public function forExceptionApproval(StockTransfer $transfer): array
    {
        return $this->readiness($transfer, lock: true, exceptionApproval: true);
    }

    /** @param array<int,int>|null $quantitiesByItemId Null means dispatch every outstanding line. */
    public function assertReadyForDispatch(StockTransfer $transfer, ?array $quantitiesByItemId = null, ?User $actor = null): void
    {
        $readiness = $this->readiness($transfer, lock: true);
        $blocked = collect($readiness['lines'])->contains(function (array $line) use ($quantitiesByItemId): bool {
            $requested = $quantitiesByItemId === null ? $line['quantity'] : $line['dispatched'] + (int) ($quantitiesByItemId[$line['stock_transfer_item_id']] ?? 0);
            if ($line['required'] === 0 || ($quantitiesByItemId !== null && (int) ($quantitiesByItemId[$line['stock_transfer_item_id']] ?? 0) < 1)) {
                return false;
            }

            return $line['status'] === 'attention_required' || $requested > $line['valid'] + $line['exempt'];
        });
        if (! $blocked) {
            if ($actor !== null) {
                $usedExempt = $readiness['exempt'] > 0 ? ActivityLog::query()
                    ->where('event', 'qc.stock_transfer_exception_dispatched')
                    ->where('subject_type', $transfer->getMorphClass())->where('subject_id', $transfer->id)
                    ->get(['properties'])->groupBy(fn (ActivityLog $log): int => (int) $log->properties['stock_transfer_item_id'])
                    ->map(fn ($logs): int => (int) $logs->sum(fn (ActivityLog $log): int => (int) $log->properties['quantity'])) : collect();
                foreach ($readiness['lines'] as $line) {
                    $requested = $quantitiesByItemId === null ? $line['quantity'] : $line['dispatched'] + (int) ($quantitiesByItemId[$line['stock_transfer_item_id']] ?? 0);
                    // New physical assignments after an earlier exempt shipment
                    // must not relabel/re-audit the exemption already used. This
                    // read affects audit attribution only, never stock eligibility.
                    $exemptShipped = max(0, $requested - $line['valid'] - (int) $usedExempt->get($line['stock_transfer_item_id'], 0));
                    if ($line['required'] > 0 && $line['exempt'] > 0 && $exemptShipped > 0) {
                        app(ActivityLogger::class)->log('qc.stock_transfer_exception_dispatched', $actor, $transfer, [
                            'stock_transfer_item_id' => $line['stock_transfer_item_id'], 'quantity' => $exemptShipped,
                            'exception_ids' => $line['exception_ids'],
                        ], 'QC-exempt transfer units dispatched through normal stock controls; not physically inspected.');
                    }
                }
            }

            return;
        }

        throw new InvalidStockTransferTransitionException(sprintf(
            'Cannot dispatch %s. Renewed QC incomplete or needs attention: %d physically inspected units and %d QC-exempt units / %d required.',
            $transfer->reference,
            $readiness['valid'],
            $readiness['exempt'],
            $readiness['required'],
        ));
    }

    public function isRequired(StockTransfer $transfer): bool
    {
        $destination = $transfer->relationLoaded('destinationWarehouse')
            ? $transfer->destinationWarehouse
            : Warehouse::query()->find($transfer->destination_warehouse_id);

        if ($destination?->location_type !== InventoryLocationType::MarketplaceFulfilment) {
            return false;
        }

        return $transfer->items()->whereHas('product', fn ($query) => $query->where('condition', ProductCondition::Renewed->value))->exists();
    }

    private function readiness(StockTransfer $transfer, bool $lock, bool $exceptionApproval = false): array
    {
        $destination = $transfer->relationLoaded('destinationWarehouse')
            ? $transfer->destinationWarehouse
            : Warehouse::query()->find($transfer->destination_warehouse_id);
        $source = $transfer->relationLoaded('sourceWarehouse')
            ? $transfer->sourceWarehouse
            : Warehouse::query()->find($transfer->source_warehouse_id);
        $items = $transfer->items()->with('product')->orderBy('id')->get();
        $requires = $destination?->location_type === InventoryLocationType::MarketplaceFulfilment;

        $exceptionQuery = QcStockTransferException::query()->active()->where('stock_transfer_id', $transfer->id)->orderBy('id');
        $exceptions = ($lock ? $exceptionQuery->lockForUpdate() : $exceptionQuery)->get();
        $checkExceptionSafety = $requires && ($exceptionApproval || $exceptions->isNotEmpty());
        $productIds = $checkExceptionSafety ? $items->filter(fn ($item): bool => $item->product?->condition === ProductCondition::Renewed)->pluck('product_id')->unique()->sort()->values() : collect();
        // QC start holds Product; reinspection holds Device. Use the same order so
        // a new/failed inspection cannot race an exception approval or shipment.
        if ($lock && $productIds->isNotEmpty()) {
            $products = Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($items as $item) {
                if ($products->has($item->product_id)) {
                    $item->setRelation('product', $products->get($item->product_id));
                }
            }
        }

        $candidateAssignments = $requires
            ? QcStockTransferAssignment::query()->active()->where('stock_transfer_id', $transfer->id)->orderBy('qc_device_id')->get()
            : collect();

        if ($lock && ($candidateAssignments->isNotEmpty() || $productIds->isNotEmpty())) {
            $devices = QcDevice::query()->where(fn ($query) => $query->whereIn('id', $candidateAssignments->pluck('qc_device_id'))->orWhereIn('product_id', $productIds))
                ->orderBy('id')->lockForUpdate()->get();
            $candidateAssignments = QcStockTransferAssignment::query()->active()
                ->where('stock_transfer_id', $transfer->id)->orderBy('qc_device_id')->lockForUpdate()->get();
            $claimDeviceIds = $candidateAssignments->pluck('qc_device_id')->unique()->sort()->values();
            QcDeviceClaim::query()->active()->whereIn('active_device_id', $claimDeviceIds)->orderBy('active_device_id')->lockForUpdate()->get();
        }

        // Stock is held by SKU, not by serial. Conservatively block a waiver for
        // a source SKU with any current unresolved inspection. A later completed
        // reinspection clears old failures; historical failed jobs alone do not.
        $unsafeProducts = collect();
        if ($productIds->isNotEmpty()) {
            $devices ??= QcDevice::query()->whereIn('product_id', $productIds)->get();
            $inspectionQuery = QcInspection::query()->whereIn('device_id', $devices->pluck('id'))->orderBy('device_id')->orderByDesc('version');
            // A locking/current read is required after waiting for Product/Device:
            // a pre-lock repeatable-read snapshot must not hide a new QC job.
            $inspections = ($lock ? $inspectionQuery->lockForUpdate() : $inspectionQuery)->get()->unique('device_id');
            $unsafeProducts = $inspections->filter(fn (QcInspection $inspection): bool => $inspection->warehouse_id === (int) $transfer->source_warehouse_id && $inspection->status !== QcInspectionStatus::Completed)
                ->map(fn (QcInspection $inspection): int => (int) $devices->firstWhere('id', $inspection->device_id)->product_id)->unique();
        }

        $assignmentsByItem = $candidateAssignments->groupBy('stock_transfer_item_id');
        $exceptionsByItem = $exceptions->groupBy('stock_transfer_item_id');
        $eligibility = app(QcCertificateEligibilityService::class);
        $lines = $items->map(function ($item) use ($transfer, $requires, $source, $assignmentsByItem, $exceptionsByItem, $unsafeProducts, $checkExceptionSafety, $eligibility, $lock): array {
            $required = $requires && $item->product?->condition === ProductCondition::Renewed ? max(0, (int) $item->quantity) : 0;
            $assignments = $assignmentsByItem->get($item->id, collect());
            $valid = $required === 0 ? 0 : $assignments->filter(function (QcStockTransferAssignment $assignment) use ($eligibility, $item, $source, $lock): bool {
                $assignment->loadMissing(['device', 'certificate.inspection']);
                $claimExists = QcDeviceClaim::query()->active()
                    ->where('active_device_id', $assignment->qc_device_id)
                    ->where('qc_stock_transfer_assignment_id', $assignment->id)
                    ->exists();

                return $claimExists && $assignment->active_device_id === $assignment->qc_device_id
                    && $assignment->certificate_version === $assignment->certificate?->version
                    && $source !== null
                    && $eligibility->isValidForTransfer($assignment->certificate, $item->product_id, $source->id, $lock);
            })->count();
            $assigned = $required === 0 ? 0 : $assignments->count();
            $lineExceptions = $exceptionsByItem->get($item->id, collect());
            $matchingExceptions = $lineExceptions->filter(fn (QcStockTransferException $exception): bool => $required > 0 && $exception->matchesItem($transfer, $item));
            $exempt = (int) $matchingExceptions->sum('quantity');
            $unsafe = $unsafeProducts->contains($item->product_id);
            $remaining = max(0, $required - $valid - $exempt);
            $status = match (true) {
                $lineExceptions->count() !== $matchingExceptions->count() => 'attention_required',
                $required === 0 => 'not_required',
                $assigned > $valid || $exempt + $assigned > $required || ($exempt > 0 && $unsafe) => 'attention_required',
                $valid + $exempt >= $required => 'ready',
                $assigned + $exempt > 0 => 'partially_assigned',
                default => 'pending_qc',
            };

            return [
                'stock_transfer_item_id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'product' => $item->product_name,
                'condition' => $item->product?->condition?->value ?? $item->product?->condition,
                'quantity' => (int) $item->quantity,
                'dispatched' => (int) $item->dispatched_quantity,
                'required' => $required,
                'assigned' => $assigned,
                'valid' => $valid,
                'exempt' => $exempt,
                'exception_ids' => $matchingExceptions->pluck('id')->all(),
                'exception_blocked' => $unsafe,
                'exception_safety' => ! $checkExceptionSafety ? 'Checked on approval' : ($unsafe ? 'Unresolved QC — exception blocked' : 'No exception safety block'),
                'remaining' => $remaining,
                'status' => $status,
            ];
        });

        $required = $lines->sum('required');
        $assigned = $lines->sum('assigned');
        $valid = $lines->sum('valid');
        $exempt = $lines->sum('exempt');
        $status = match (true) {
            $required === 0 => 'not_required',
            $lines->contains(fn (array $line): bool => $line['status'] === 'attention_required') => 'attention_required',
            $valid + $exempt >= $required => 'ready',
            $assigned + $exempt > 0 => 'partially_assigned',
            default => 'pending_qc',
        };

        return [
            'status' => $status,
            'required' => $required,
            'assigned' => $assigned,
            'valid' => $valid,
            'exempt' => $exempt,
            'remaining' => max(0, $required - $valid - $exempt),
            'lines' => $lines->all(),
        ];
    }
}
