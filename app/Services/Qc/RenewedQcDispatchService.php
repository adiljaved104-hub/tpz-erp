<?php

namespace App\Services\Qc;

use App\Enums\InventoryLocationType;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\ProductCondition;
use App\Enums\QcInspectionStatus;
use App\Enums\QcPermission;
use App\Enums\WebSalesPermission;
use App\Exceptions\InvalidOrderTransitionException;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\QcDevice;
use App\Models\QcInspection;
use App\Models\QcRecordedStockBypassReservationAllocation;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\QcAuthorization;
use App\Services\Authorization\QcOrderDispatchAuthorization;
use App\Services\Authorization\WebSalesAuthorization;
use App\Services\BusinessTimezone;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Orders\OrderService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RenewedQcDispatchService
{
    /** UI history only; never used to authorize dispatch or satisfy operational readiness. */
    public function presentation(Order $order, User $actor): array
    {
        $readiness = $this->readiness($order);
        $outcome = $this->shipmentOutcome($order, $actor);
        $status = $readiness['status'];
        if ($readiness['required'] === 0) {
            $status = 'not_required';
        } elseif ($outcome !== null) {
            $status = 'shipped_qc_override';
        } elseif (($order->status === OrderStatus::Fulfilled || $order->delivered_at !== null || $order->fulfillment()->exists()) && $status !== 'ready') {
            $status = 'qc_not_recorded';
        }

        return ['status' => $status, 'label' => self::presentationLabels()[$status] ?? 'QC Needs Attention',
            'assigned' => $readiness['assigned'], 'required' => $readiness['required'], 'outcome' => $outcome];
    }

    public static function presentationLabels(): array
    {
        return ['not_required' => 'Not Required', 'pending_qc' => 'Pending QC', 'partially_assigned' => 'Partially Assigned',
            'ready' => 'QC Ready', 'attention_required' => 'QC Needs Attention', 'shipped_qc_override' => 'Shipped (QC Override)', 'qc_not_recorded' => 'QC Not Recorded'];
    }

    /** Historical presentation only. Never used by readiness() or assertCanShip(). */
    public function shipmentOutcome(Order $order, User $actor): ?array
    {
        $view = $order->web_sales_channel !== null
            ? app(WebSalesAuthorization::class)->allows($actor, WebSalesPermission::View, $order)
            : app(OrderAuthorization::class)->allows($actor, OrderPermission::View, $order);
        if (! $view || $order->status !== OrderStatus::Fulfilled || ! $order->fulfillment) {
            return null;
        }
        $event = $order->web_sales_channel !== null ? 'web_sales.renewed_direct_shipped_qc_override' : 'order.platform_renewed_direct_shipped_qc_override';
        $audit = ActivityLog::query()->where('subject_type', $order->getMorphClass())->where('subject_id', $order->id)
            ->where('event', $event)->where('properties->fulfillment_id', $order->fulfillment->id)->latest('id')->first();
        if ($audit === null) {
            return null;
        }
        $details = app(QcOrderAssignmentService::class)->allows($actor, QcPermission::ViewOrderAssignments, $order)
            || ($order->web_sales_channel !== null
                ? app(WebSalesAuthorization::class)->allows($actor, WebSalesPermission::RenewedDirectShip, $order)
                : app(OrderAuthorization::class)->allows($actor, OrderPermission::RenewedDirectShip, $order));

        return ['label' => 'Shipped (QC Override)', 'employee' => $details ? User::find($audit->properties['user_id'] ?? null)?->name : null,
            'reason' => $details ? ($audit->properties['reason'] ?? null) : null,
            'timestamp' => $details ? ($audit->properties['shipped_at'] ?? $audit->created_at->toIso8601String()) : null];
    }

    public function requiresQc(OrderItem $item): bool
    {
        return app(RenewedQcRequirement::class)->requires($item);
    }

    public function authorizeQueue(User $actor): void
    {
        app(QcOrderDispatchAuthorization::class)->authorizeQueue($actor);
    }

    public function queueQuery(User $actor): Builder
    {
        $this->authorizeQueue($actor);
        $query = Order::query()->where('status', OrderStatus::Reserved->value)
            ->whereHas('items.product', fn ($q) => $q->where('condition', ProductCondition::Renewed->value))
            // Keep SQL pagination consistent with the per-order QC authorization:
            // already-held marketplace sales do not belong in the repeat-QC queue.
            ->where(fn (Builder $query) => $query->whereNotNull('web_sales_channel')
                ->orWhereNull('marketplace_platform_id')
                ->orWhereDoesntHave('warehouse', fn (Builder $warehouse) => $warehouse
                    ->where('status', true)
                    ->where('location_type', InventoryLocationType::MarketplaceFulfilment->value)
                    ->whereColumn('warehouses.marketplace_platform_id', 'orders.marketplace_platform_id')))
            ->with(['warehouse', 'platform'])->orderBy('order_date')->orderBy('id');
        app(OrderResponsibilityScopeService::class)->applyOrders($query, $actor);

        return $query;
    }

    private function items(Order $order): Collection
    {
        return $order->items()->with(['product', 'upgradeSelection', 'qcBypassReservationAllocations', 'qcAssignments.device', 'qcAssignments.certificate.inspection'])->get();
    }

    public function readiness(Order $order, ?Collection $items = null, bool $locked = false): array
    {
        $items ??= $this->items($order);
        $items->each(fn (OrderItem $item) => $item->setRelation('order', $order));
        $lines = [];
        $seen = [];
        foreach ($items as $item) {
            $required = app(RenewedQcRequirement::class)->requiredQuantity($item);
            $assignments = $required ? $item->qcAssignments->whereNull('released_at')->whereNotNull('active_device_id') : collect();
            $valid = 0;
            $errors = [];
            foreach ($assignments as $assignment) {
                try {
                    if ($assignment->order_id !== $order->id || $assignment->order_item_id !== $item->id
                        || $assignment->qc_device_id !== $assignment->active_device_id
                        || $assignment->certificate->device_id !== $assignment->qc_device_id
                        || $assignment->certificate->version !== $assignment->certificate_version
                        || isset($seen[$assignment->qc_device_id])) {
                        throw ValidationException::withMessages(['qc' => 'The recorded device/certificate linkage is invalid.']);
                    }
                    $seen[$assignment->qc_device_id] = true;
                    app(QcOrderAssignmentService::class)->validateCertificate($item, $order, $assignment->certificate, locked: $locked);
                    $valid++;
                } catch (ValidationException $e) {
                    $errors[] = $assignment->device->reference.' is not fulfilment-ready. '.collect($e->errors())->flatten()->first();
                }
            }
            $count = $assignments->count();
            if ($assignments->pluck('qc_device_id')->unique()->count() !== $count || $count > $required) {
                $errors[] = 'Assigned devices must be unique and cannot exceed the ordered quantity.';
            }
            $status = ! $required ? 'not_required' : ($errors ? 'attention_required' : ($valid === $required ? 'ready' : ($count ? 'partially_assigned' : 'pending_qc')));
            $lines[] = ['order_item_id' => $item->id, 'product_id' => $item->product_id, 'sku' => $item->sku, 'product' => $item->product_name,
                'condition' => $item->product?->condition?->value, 'quantity' => $item->ordered_quantity, 'required' => $required, 'assigned' => $count,
                'valid' => $valid, 'remaining' => max(0, $required - $valid), 'status' => $status, 'errors' => $errors];
        }
        $required = array_sum(array_column($lines, 'required'));
        $valid = array_sum(array_column($lines, 'valid'));
        $status = ! $required ? 'not_required' : (collect($lines)->contains('status', 'attention_required') ? 'attention_required' : ($valid === $required ? 'ready' : ($valid ? 'partially_assigned' : 'pending_qc')));

        return ['status' => $status, 'required' => $required, 'assigned' => array_sum(array_column($lines, 'assigned')), 'valid' => $valid, 'remaining' => max(0, $required - $valid), 'lines' => $lines];
    }

    public function assertCanShip(Order $order, User $actor, bool $directOverride = false): ?array
    {
        if ($directOverride) {
            app(OrderAuthorization::class)->authorizeRenewedDirectShip($actor, $order);
            if (DB::transactionLevel() === 0) {
                throw new \LogicException('Direct QC dispatch authorization requires the locked fulfillment transaction.');
            }
        }
        // Called inside OrderService's transaction with Order locked. Hold device
        // locks through stock posting so Re-QC cannot slip between validation/shipment.
        $items = $order->items()->with('upgradeSelection')->orderBy('id')->lockForUpdate()->get();
        $products = Product::query()->whereKey($items->pluck('product_id')->unique()->sort())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $bypassAllocations = QcRecordedStockBypassReservationAllocation::query()
            ->whereIn('order_item_id', $items->modelKeys())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('order_item_id');
        foreach ($items as $item) {
            $item->setRelation('order', $order);
            $item->setRelation('product', $products[$item->product_id]);
            $item->setRelation('qcBypassReservationAllocations', $bypassAllocations->get($item->id, collect()));
        }
        if (app(RenewedQcRequirement::class)->isMarketplaceHeldOrder($order)) {
            app(RenewedQcRequirement::class)->assertMarketplaceSourceSafe($order->warehouse, $products);
        }
        if ($directOverride && ! $items->contains(fn (OrderItem $item): bool => $this->requiresQc($item))) {
            throw ValidationException::withMessages(['qc' => 'Direct Ship — QC Override is only available for Renewed Sales Orders.']);
        }
        if (! $directOverride && $items->sum(fn (OrderItem $item): int => app(RenewedQcRequirement::class)->requiredQuantity($item)) === 0) {
            return null;
        }
        if (! $directOverride) {
            app(QcAuthorization::class)->authorize($actor, QcPermission::ShipDispatch);
        }
        $items->load(['qcAssignments.device', 'qcAssignments.certificate.inspection']);
        $deviceIds = $items->filter(fn ($i) => $this->requiresQc($i))->flatMap->qcAssignments->whereNull('released_at')->pluck('qc_device_id')->unique()->sort();
        if ($directOverride) {
            $deviceIds = $deviceIds->merge(QcInspection::query()->where(function ($query) use ($order, $items): void {
                $query->where('order_id', $order->id)->orWhereIn('order_item_id', $items->modelKeys());
            })->pluck('device_id'))->unique()->sort()->values();
        }
        $devices = QcDevice::query()->whereKey($deviceIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $inspections = QcInspection::query()->whereIn('device_id', $deviceIds)->orderBy('device_id')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($directOverride) {
            // Incomplete QC may be explicitly waived; a known failed/rework unit
            // cannot. Device and inspection locks remain held through stock posting.
            foreach ($inspections->groupBy('device_id') as $history) {
                $latest = $history->sortByDesc('version')->first();
                if ($latest->status === QcInspectionStatus::Rework || $latest->checks()->where('result', 'fail')->exists()) {
                    throw ValidationException::withMessages(['qc' => 'Resolve failed or rework QC before direct shipment. This override cannot dispatch known unsafe units.']);
                }
            }
        }
        foreach ($items as $item) {
            if (! $this->requiresQc($item)) {
                continue;
            }
            foreach ($item->qcAssignments as $assignment) {
                if ($assignment->released_at !== null) {
                    continue;
                }
                if ($directOverride && ($assignment->order_id !== $order->id || $assignment->order_item_id !== $item->id
                    || $assignment->qc_device_id !== $assignment->active_device_id
                    || $devices[$assignment->qc_device_id]->product_id !== $item->product_id
                    || $assignment->certificate->device_id !== $assignment->qc_device_id
                    || $assignment->certificate_version !== $assignment->certificate->version
                    || ! isset($inspections[$assignment->certificate->inspection_id])
                    || $inspections[$assignment->certificate->inspection_id]->device_id !== $assignment->qc_device_id
                    || $inspections[$assignment->certificate->inspection_id]->version !== $assignment->certificate->version
                    || $inspections[$assignment->certificate->inspection_id]->warehouse_id !== $order->warehouse_id)) {
                    throw ValidationException::withMessages(['qc' => 'Resolve invalid QC assignment links before direct shipment.']);
                }
                $assignment->setRelation('device', $devices[$assignment->qc_device_id]);
                $assignment->certificate->setRelation('device', $devices[$assignment->qc_device_id]);
                $assignment->certificate->setRelation('inspection', $inspections[$assignment->certificate->inspection_id]);
            }
        }
        $readiness = $this->readiness($order, $items, locked: true);
        if ($directOverride) {
            return $readiness;
        }
        if ($readiness['status'] !== 'ready') {
            $messages = collect($readiness['lines'])->filter(fn ($l) => $l['required'] && $l['status'] !== 'ready')
                ->map(fn ($l) => $l['product'].' — '.$l['valid'].' / '.$l['required'].' QC units valid/assigned. '.implode(' ', $l['errors']))->join(' ');
            throw ValidationException::withMessages(['qc' => 'Cannot ship '.$order->reference.'. Renewed QC incomplete: '.$messages]);
        }

        return null;
    }

    public function scan(Order $order, int $itemId, string $code, User $actor): array
    {
        $this->authorizeQueue($actor);
        app(QcOrderDispatchAuthorization::class)->authorizeOrder($actor, $order);
        app(QcAuthorization::class)->authorize($actor, QcPermission::ScanDispatch);

        return DB::transaction(function () use ($order, $itemId, $code, $actor): array {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            app(QcOrderDispatchAuthorization::class)->authorizeOrder($actor, $order);
            app(QcAuthorization::class)->authorize($actor, QcPermission::ScanDispatch);
            $item = $order->items()->lockForUpdate()->find($itemId);
            if ($order->status !== OrderStatus::Reserved || ! $item
                || app(RenewedQcRequirement::class)->requiredQuantity($item) < 1) {
                throw ValidationException::withMessages(['order_item_id' => 'Select a Renewed item on this Reserved Order.']);
            }
            $service = app(QcOrderAssignmentService::class);
            $certificate = $service->resolveScan($item, $code, $actor, dispatch: true);
            $already = $item->qcAssignments()->active()->where('qc_certificate_id', $certificate->id)->exists();
            $assignment = $service->assign($item, $certificate->id, $actor);
            if (! $already) {
                app(ActivityLogger::class)->log('qc.dispatch_scanned', $actor, $assignment, ['order_reference' => $order->reference, 'qc_reference' => $certificate->snapshot['reference'], 'certificate_version' => $certificate->version]);
            }

            return ['device' => $this->certificateData($assignment->certificate, $assignment), 'readiness' => $this->readiness($order)];
        }, 5);
    }

    public function verifiedScan(Order $order, string $code, ?string $physicalSerial, ?int $itemId, User $actor): array
    {
        $this->authorizeQueue($actor);
        app(QcOrderDispatchAuthorization::class)->authorizeOrder($actor, $order);
        app(QcAuthorization::class)->authorize($actor, QcPermission::ScanDispatch);

        return DB::transaction(function () use ($order, $code, $physicalSerial, $itemId, $actor): array {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            app(QcOrderDispatchAuthorization::class)->authorizeOrder($actor, $order);
            app(QcAuthorization::class)->authorize($actor, QcPermission::ScanDispatch);
            if ($order->status !== OrderStatus::Reserved) {
                throw ValidationException::withMessages(['order' => 'QC units can only be scanned while this Order is Reserved.']);
            }

            $assignmentService = app(QcOrderAssignmentService::class);
            $certificate = $assignmentService->resolveDispatchCertificate($code, $actor, $order);
            $hasPhysicalSerial = $physicalSerial !== null && trim($physicalSerial) !== '';
            if ($hasPhysicalSerial && ! hash_equals(QcInspectionService::serialKey($certificate->device->serial), QcInspectionService::serialKey($physicalSerial))) {
                throw ValidationException::withMessages(['physical_serial' => 'Physical device serial does not match the scanned QC label. DO NOT SHIP.']);
            }
            $verificationMode = $hasPhysicalSerial ? 'qc_label_and_physical_serial' : 'qc_label_only';

            $items = $order->items()->with(['product', 'upgradeSelection'])->orderBy('line_number')->orderBy('id')->get();
            if ($itemId !== null) {
                $item = $items->firstWhere('id', $itemId);
                $candidates = $item ? collect([$item]) : collect();
                $matchMode = 'manual';
            } else {
                $candidates = $items;
                $matchMode = 'auto';
            }

            $matched = null;
            $requirement = app(RenewedQcRequirement::class);
            foreach ($candidates as $candidate) {
                $alreadyAssigned = $candidate->qcAssignments()->active()->where('qc_certificate_id', $certificate->id)->exists();
                if ($requirement->requiredQuantity($candidate) < 1
                    || (! $alreadyAssigned && $candidate->qcAssignments()->active()->count() >= $requirement->requiredQuantity($candidate))) {
                    continue;
                }
                try {
                    $assignmentService->validateCertificate($candidate, $order, $certificate);
                    $matched = $candidate;
                    break;
                } catch (ValidationException) {
                    // Auto-match checks each remaining line against the same authoritative policy.
                }
            }
            if (! $matched) {
                throw ValidationException::withMessages(['order_item_id' => 'Scanned QC unit does not match any remaining Renewed item on this Order. DO NOT SHIP.']);
            }

            $already = $matched->qcAssignments()->active()->where('qc_certificate_id', $certificate->id)->exists();
            $assignment = $assignmentService->assign($matched, $certificate->id, $actor);
            if (! $already) {
                app(ActivityLogger::class)->log('qc.dispatch_scanned', $actor, $assignment, ['order_reference' => $order->reference, 'qc_reference' => $certificate->snapshot['reference'], 'certificate_version' => $certificate->version, 'match_mode' => $matchMode, 'verification_mode' => $verificationMode]);
            }

            return ['matched' => ['order_item_id' => $matched->id, 'sku' => $matched->sku, 'product' => $matched->product_name, 'match_mode' => $matchMode],
                'device' => $this->certificateData($assignment->certificate, $assignment), 'readiness' => $this->readiness($order), 'verification_mode' => $verificationMode];
        }, 5);
    }

    public function certificateData($certificate, $assignment = null): array
    {
        $s = $certificate->snapshot;
        $clock = app(BusinessTimezone::class);

        return ['qc_id' => $s['reference'], 'serial' => $s['serial'], 'version' => $certificate->version, 'product' => $s['product']['title'],
            'final_configuration' => array_intersect_key($s['final'], array_flip(['cpu', 'ram_mb', 'storage_gb', 'os'])), 'grade' => $s['grade'],
            'warehouse_id' => $certificate->inspection->warehouse_id, 'certified_at' => $clock->iso($certificate->certified_at),
            'created_at' => $clock->iso($certificate->inspection->created_at), 'completed_at' => $clock->iso($certificate->inspection->completed_at),
            'assigned_at' => $clock->iso($assignment?->assigned_at), 'released_at' => $clock->iso($assignment?->released_at), 'current' => $certificate->isCurrent()];
    }

    public function detail(Order $order, User $actor): array
    {
        $this->authorizeQueue($actor);
        app(QcOrderDispatchAuthorization::class)->authorizeOrder($actor, $order);
        $data = ['order_id' => $order->id, 'reference' => $order->reference, 'external_order_number' => $order->external_order_number,
            'warehouse_id' => $order->warehouse_id, 'warehouse' => $order->warehouse->name, 'order_date' => $order->order_date->toDateString(), 'order_status' => $order->status->value,
            'fulfillment_reference' => $order->fulfillment?->reference,
            'fulfilled_at' => app(BusinessTimezone::class)->iso($order->fulfillment?->fulfilled_at),
            'created_at' => app(BusinessTimezone::class)->iso($order->created_at),
            'readiness' => $this->readinessForViewer($order, $actor), 'timezone' => app(BusinessTimezone::class)->name()];
        $data['devices'] = app(QcAuthorization::class)->allows($actor, QcPermission::ViewOrderAssignments)
            ? $this->items($order)->flatMap->qcAssignments->map(fn ($a) => ['order_item_id' => $a->order_item_id, 'released' => $a->released_at !== null] + $this->certificateData($a->certificate, $a))->values()->all() : [];

        return $data;
    }

    private function readinessForViewer(Order $order, User $actor): array
    {
        $readiness = $this->readiness($order);
        if (! app(QcAuthorization::class)->allows($actor, QcPermission::ViewOrderAssignments)) {
            foreach ($readiness['lines'] as &$line) {
                $line['errors'] = [];
            }
            unset($line);
        }

        return $readiness;
    }

    public function ship(Order $order, string $key, User $actor): Order
    {
        // No outer transaction: OrderService must reserve reference sequences first.
        $this->authorizeQueue($actor);
        app(QcOrderDispatchAuthorization::class)->authorizeShip($actor, $order);

        return app(OrderService::class)->fulfillFromQcDispatch($order, $key, $actor);
    }

    public function bulkShip(array $requests, User $actor): array
    {
        $this->authorizeQueue($actor);
        $input = Validator::make(['orders' => $requests], ['orders' => ['required', 'array', 'min:1', 'max:50'], 'orders.*.order_id' => ['required', 'integer', 'distinct'], 'orders.*.idempotency_key' => ['required', 'uuid', 'distinct']])->validate();
        $results = [];
        foreach ($input['orders'] as $row) {
            $order = Order::query()->find($row['order_id']);
            $visible = $order && app(QcOrderDispatchAuthorization::class)->allowsOrder($actor, $order);
            $result = ['order_id' => $row['order_id'], 'reference' => $visible ? $order->reference : null];
            try {
                if (! $visible) {
                    throw new AuthorizationException;
                }
                $this->ship($order, $row['idempotency_key'], $actor);
                $result += ['status' => 'shipped', 'message' => 'Order shipped.'];
            } catch (ValidationException $e) {
                $result += ['status' => isset($e->errors()['qc']) ? 'not_ready' : 'failed', 'message' => collect($e->errors())->flatten()->first()];
            } catch (AuthorizationException) {
                $result += ['status' => 'failed', 'message' => 'You do not have permission to ship this Order.'];
            } catch (InvalidOrderTransitionException $e) {
                $result += ['status' => 'failed', 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                report($e);
                $result += ['status' => 'failed', 'message' => 'Order shipment was not completed. Review stock/reservations and retry.'];
            }
            $results[] = $result;
        }

        return $results;
    }
}
