<?php

namespace App\Services\Returns;

use App\Enums\CustomerReturnPermission;
use App\Enums\CustomerReturnReason;
use App\Enums\CustomerReturnSource;
use App\Enums\CustomerReturnStatus;
use App\Enums\OrderStatus;
use App\Enums\ReturnRefundStatus;
use App\Enums\ReturnRefundType;
use App\Exceptions\ReturnRefundException;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnItem;
use App\Models\CustomerReturnRefund;
use App\Models\CustomerReturnStatusEvent;
use App\Models\Order;
use App\Models\OrderFulfillmentItem;
use App\Models\User;
use App\Models\WarrantyRepair;
use App\Services\ActivityLogger;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Orders\OrderShipmentStockCorrectionService;
use App\Services\ReferenceSequenceService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ReturnRefundService
{
    public function __construct(
        private readonly CustomerReturnAuthorization $authorization,
        private readonly OrderResponsibilityScopeService $responsibilities,
        private readonly ReferenceSequenceService $references,
        private readonly ActivityLogger $activity,
    ) {}

    public function recordForReturn(CustomerReturn $return, string $amount, mixed $refundDate, ?string $externalReference, ?string $note, string $idempotencyKey, User $actor): CustomerReturnRefund
    {
        $this->authorization->authorize($actor, CustomerReturnPermission::RecordRefund, $return);
        $values = $this->validate($amount, $refundDate, $externalReference, $note, $idempotencyKey);

        // Compatibility for a single, explicitly approved full recording.
        $this->postEntry($return, $actor, ['kind' => 'payment', 'amount' => $amount, 'date' => $values['refundDate']->toDateString(), 'reference' => $externalReference, 'note' => $note, 'key' => $idempotencyKey, 'method' => 'Other', 'ceiling' => $amount, 'basis' => 'Single authorized recording'], true);

        return $return->refund()->firstOrFail();
    }

    public function post(CustomerReturn $return, User $actor, array $input): void
    {
        $this->postEntry($return, $actor, $input, false);
    }

    private function postEntry(CustomerReturn $return, User $actor, array $input, bool $single): void
    {
        foreach ([CustomerReturnPermission::ViewRefundAmount, CustomerReturnPermission::RecordRefund] as $permission) {
            $this->authorization->authorize($actor, $permission, $return);
        }
        $v = validator($input, [
            'key' => 'required|uuid', 'kind' => 'required|in:approve,payment,external,report,reverse',
            'amount' => 'required_unless:kind,approve,reverse|nullable|decimal:0,2|gt:0|max:9999999999999.99',
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'reference' => 'nullable|string|max:255', 'verified' => 'required_if:kind,external|accepted_if:kind,external',
            'method' => 'required_if:kind,payment|nullable|in:Bank,Card,Cash,Other',
            'note' => 'required_if:kind,reverse,report|nullable|string|max:2000',
            'ceiling' => 'required_if:kind,approve|nullable|decimal:0,2|min:0|max:9999999999999.99',
            'basis' => 'required_if:kind,approve|nullable|string|max:2000',
            'reverses' => 'required_if:kind,reverse|nullable|integer',
            'resolves' => 'nullable|integer',
        ])->validate();
        $kind = $v['kind'];
        $ref = trim($v['reference'] ?? '');
        if (! $single && $kind === 'payment' && $ref === '') {
            throw new ReturnRefundException('Transaction reference required.');
        }
        if (in_array($kind, ['reverse', 'report'], true) && trim($v['note'] ?? '') === '') {
            throw new ReturnRefundException('A reason is required.');
        }
        if ($kind === 'approve' && trim($v['basis'] ?? '') === '') {
            throw new ReturnRefundException('Approval basis required.');
        }
        if ($kind === 'external' && ! preg_match('/^[a-z0-9][a-z0-9._\/:-]{2,199}$/iD', $ref)) {
            throw new ReturnRefundException('Verify a unique transaction reference or report for review.');
        }
        $hash = hash('sha256', json_encode([$return->id, $actor->id, $v], JSON_THROW_ON_ERROR));
        try {
            DB::transaction(function () use ($v, $kind, $actor, $return, $hash, $ref, $single) {
                $order = Order::query()->lockForUpdate()->findOrFail($return->order_id);
                $r = CustomerReturn::query()->where('order_id', $order->id)->lockForUpdate()->findOrFail($return->id);
                foreach ([CustomerReturnPermission::ViewRefundAmount, CustomerReturnPermission::RecordRefund] as $permission) {
                    $this->authorization->authorize($actor, $permission, $r);
                }
                $entries = DB::table('return_refund_entries');
                if ($prior = (clone $entries)->where('request_key', $v['key'])->lockForUpdate()->first()) {
                    if ($prior->fingerprint !== $hash) {
                        throw new ReturnRefundException('Request already used with different details.');
                    }

                    return;
                }
                $account = DB::table('return_refund_assessments')->where('customer_return_id', $r->id)->lockForUpdate()->first();
                $projection = $r->refund()->lockForUpdate()->first();
                if (! $account || $projection?->warranty_repair_id || ($projection && ! (clone $entries)->where('customer_return_id', $r->id)->whereIn('kind', ['payment', 'external'])->exists())) {
                    throw new ReturnRefundException('Historical or warranty return requires separate reconciliation.');
                }
                if ($kind !== 'reverse' && $r->cancelled_at) {
                    throw new ReturnRefundException('Cancelled return.');
                }
                $amount = bcadd((string) ($v['amount'] ?? 0), '0', 2);
                $cap = $account->ceiling;
                $paid = (string) ($projection?->refund_amount ?? 0);
                if ($single || $kind === 'approve') {
                    if ($cap !== null || $projection) {
                        throw new ReturnRefundException('Already assessed. Use the existing balance.');
                    }
                    $cap = bcadd((string) $v['ceiling'], '0', 2);
                    if (bccomp($cap, $this->suggestedAmountForReturn($r) ?? '0', 2) > 0) {
                        throw new ReturnRefundException('Above the returned item value.');
                    }
                    DB::table('return_refund_assessments')->where('id', $account->id)->update(['ceiling' => $cap, 'approved_by' => $actor->id, 'approved_at' => now(), 'basis' => $v['basis'], 'updated_at' => now()]);
                }
                $reverses = $resolves = $referenceKey = null;
                if ($kind === 'reverse') {
                    $original = (clone $entries)->where('customer_return_id', $r->id)->whereIn('kind', ['external', 'payment'])->where('id', $v['reverses'])->lockForUpdate()->first();
                    if (! $original || $v['date'] < $original->effective_date || ! $projection) {
                        throw new ReturnRefundException('Invalid reversal.');
                    }
                    $reverses = $original->id;
                    $amount = bcsub('0', (string) $original->amount, 2);
                }
                if ($kind === 'external' && isset($v['resolves'])) {
                    $report = (clone $entries)->where('customer_return_id', $r->id)->where('kind', 'report')->where('id', $v['resolves'])->lockForUpdate()->first();
                    if (! $report || bccomp((string) $report->amount, $amount, 2) !== 0) {
                        throw new ReturnRefundException('Report and verified amount must match.');
                    }
                    $resolves = $report->id;
                }
                if (in_array($kind, ['payment', 'external', 'reverse'], true)) {
                    $balance = bcadd($paid, $amount, 2);
                    if ($cap === null || bccomp($balance, (string) $cap, 2) > 0 || bccomp($balance, '0', 2) < 0) {
                        throw new ReturnRefundException('Check the approved balance.');
                    }
                    if ($kind !== 'reverse') {
                        $others = CustomerReturnRefund::query()->whereIn('customer_return_id', CustomerReturn::query()->select('id')->where('order_id', $order->id)->whereKeyNot($r->id))->lockForUpdate()->get(['refund_amount']);
                        $total = $others->reduce(fn ($total, $row) => bcadd($total, (string) ($row->refund_amount ?? 0), 2), $balance);
                        if (bccomp($total, (string) $order->grand_total, 2) > 0) {
                            throw new ReturnRefundException('Order refund limit exceeded.');
                        }
                        if ($ref !== '') {
                            $referenceKey = hash('sha256', mb_strtoupper($ref));
                            if (CustomerReturnRefund::query()->whereRaw('UPPER(TRIM(external_refund_reference)) = ?', [mb_strtoupper($ref)])->exists()) {
                                throw new ReturnRefundException('Reference already recorded.');
                            }
                        }
                    }
                }
                $entries->insert(['customer_return_id' => $r->id, 'actor_id' => $actor->id, 'kind' => $kind, 'amount' => $kind === 'approve' ? $cap : $amount, 'effective_date' => $v['date'], 'method' => $kind === 'payment' ? $v['method'] : null, 'reference' => $referenceKey ? $ref : null, 'reference_key' => $referenceKey, 'request_key' => $v['key'], 'fingerprint' => $hash, 'reverses' => $reverses, 'resolves' => $resolves, 'note' => $v['note'] ?? null, 'created_at' => now()]);
                // Only new journal-backed summaries are projected. Never update historical postings.
                if (isset($balance)) {
                    DB::table('return_refund_assessments')->where('id', $account->id)->update(['partial_recording' => bccomp($balance, '0', 2) > 0 && bccomp($balance, (string) $cap, 2) < 0, 'updated_at' => now()]);
                    $summary = $projection ?? new CustomerReturnRefund(['customer_return_id' => $r->id, 'return_type' => $this->typeFor($r), 'currency' => 'AED', 'idempotency_key' => $v['key'], 'recorded_by_user_id' => $actor->id]);
                    $latest = DB::table('return_refund_entries')->where('customer_return_id', $r->id)->whereIn('kind', ['payment', 'external'])->whereNotIn('id', DB::table('return_refund_entries')->select('reverses')->whereNotNull('reverses'))->orderByDesc('effective_date')->orderByDesc('id')->first();
                    $summary->fill(['status' => $latest ? ReturnRefundStatus::Refunded : ReturnRefundStatus::Pending, 'refund_amount' => $latest ? $balance : null, 'refund_date' => $latest?->effective_date, 'external_refund_reference' => $latest?->reference, 'note' => $latest?->note])->save();
                }
                $this->activity->log(isset($balance) && ! $reverses ? 'return.refund_recorded' : 'return.refund_'.$kind, $actor, $r, ['return_reference' => $r->reference, 'request_key' => $v['key'], 'reverses' => $reverses]);
            }, 5);
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                throw new ReturnRefundException('Duplicate or conflicting refund entry.');
            }
            throw $e;
        }
    }

    public function recordForWarranty(WarrantyRepair $warranty, string $amount, mixed $refundDate, ?string $externalReference, ?string $note, string $idempotencyKey, User $actor): CustomerReturnRefund
    {
        $this->authorization->authorize($actor, CustomerReturnPermission::RecordRefund);
        if ($warranty->isInternalCompanyOwnedRepair() || $warranty->order_id === null || $warranty->product_id === null) {
            throw new ReturnRefundException('Only an external Warranty case with an Order can record a customer refund.');
        }
        if (! $this->responsibilities->canAccessOrder($actor, $warranty->order)) {
            throw new AuthorizationException;
        }
        $values = $this->validate($amount, $refundDate, $externalReference, $note, $idempotencyKey);
        $reservedReturnReference = $warranty->customer_return_id === null
            ? $this->references->nextCustomerReturnReference()
            : null;

        return $this->transaction(function () use ($warranty, $values, $actor, $reservedReturnReference): CustomerReturnRefund {
            $lockedWarranty = WarrantyRepair::query()->with('order')->lockForUpdate()->findOrFail($warranty->id);
            if ($lockedWarranty->isInternalCompanyOwnedRepair() || $lockedWarranty->order_id === null) {
                throw new ReturnRefundException('Only an external Warranty case with an Order can record a customer refund.');
            }
            if (! $this->responsibilities->canAccessOrder($actor, $lockedWarranty->order)) {
                throw new AuthorizationException;
            }

            $order = Order::query()->lockForUpdate()->findOrFail($lockedWarranty->order_id);
            $return = $lockedWarranty->customer_return_id === null
                            ? $this->createFinancialReturn($lockedWarranty, $reservedReturnReference, $values['refundDate'], $values['note'], $actor)
                            : CustomerReturn::query()->lockForUpdate()->findOrFail($lockedWarranty->customer_return_id);

            $this->authorization->authorize($actor, CustomerReturnPermission::RecordRefund, $return);
            if (! CustomerReturnRefund::query()->where('idempotency_key', $values['idempotencyKey'])->exists()) {
                if (DB::table('return_refund_entries')->where('customer_return_id', $return->id)->exists()) {
                    throw new ReturnRefundException('Resolve the existing assessment in Accounts first.');
                }
                $sum = CustomerReturnRefund::query()->whereIn('customer_return_id', CustomerReturn::query()->select('id')->where('order_id', $order->id))->lockForUpdate()->get(['refund_amount'])->reduce(fn ($sum, $row) => bcadd($sum, (string) ($row->refund_amount ?? 0), 2), $values['amount']);
                if (bccomp($sum, (string) $order->grand_total, 2) > 0) {
                    throw new ReturnRefundException('Order refund limit exceeded.');
                }
                if ($values['externalReference'] && DB::table('return_refund_entries')->where('reference_key', hash('sha256', mb_strtoupper(trim($values['externalReference']))))->exists()) {
                    throw new ReturnRefundException('Reference already recorded.');
                }
            }
            $refund = $this->createRefund($return, $lockedWarranty, ReturnRefundType::WarrantyRefund, $values, $actor);

            if ($lockedWarranty->customer_return_id === null) {
                $lockedWarranty->forceFill(['customer_return_id' => $return->id])->save();
                $this->activity->log('warranty.refund_linked', $actor, $lockedWarranty, [
                    'warranty_reference' => $lockedWarranty->reference,
                    'return_reference' => $return->reference,
                ]);
            }

            return $refund;
        });
    }

    public function suggestedAmountForReturn(CustomerReturn $return): ?string
    {
        $items = $return->items()->with('orderItem:id,ordered_quantity,line_total')->get();
        if ($items->isEmpty()) {
            return null;
        }

        $total = '0.0000';
        foreach ($items as $item) {
            if ($item->orderItem === null || $item->orderItem->ordered_quantity < 1) {
                return null;
            }
            $portion = bcdiv(
                bcmul((string) $item->orderItem->line_total, (string) $item->return_quantity, 4),
                (string) $item->orderItem->ordered_quantity,
                4,
            );
            $total = bcadd($total, $portion, 4);
        }

        return $this->roundMoney($total);
    }

    public function suggestedAmountForWarranty(WarrantyRepair $warranty): ?string
    {
        if ($warranty->order_id === null || $warranty->product_id === null) {
            return null;
        }
        $item = $warranty->order?->items()->where('product_id', $warranty->product_id)->first(['ordered_quantity', 'line_total']);
        if ($item === null || $item->ordered_quantity < 1) {
            return null;
        }

        return $this->roundMoney(bcdiv(
            bcmul((string) $item->line_total, (string) $warranty->quantity, 4),
            (string) $item->ordered_quantity,
            4,
        ));
    }

    /** @return array{amount:string,refundDate:CarbonImmutable,externalReference:?string,note:?string,idempotencyKey:string} */
    private function validate(string $amount, mixed $refundDate, ?string $externalReference, ?string $note, string $idempotencyKey): array
    {
        $validated = Validator::make([
            'amount' => $amount,
            'refundDate' => $refundDate,
            'externalReference' => $externalReference,
            'note' => $note,
            'idempotencyKey' => $idempotencyKey,
        ], [
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
            'refundDate' => ['required', 'date', 'before_or_equal:today'],
            'externalReference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:5000'],
            'idempotencyKey' => ['required', 'uuid'],
        ], ['refundDate.before_or_equal' => 'Refund date cannot be in the future.'])->validate();

        return [
            'amount' => bcadd((string) $validated['amount'], '0', 2),
            'refundDate' => CarbonImmutable::parse($validated['refundDate'])->startOfDay(),
            'externalReference' => filled($validated['externalReference'] ?? null) ? trim($validated['externalReference']) : null,
            'note' => filled($validated['note'] ?? null) ? trim($validated['note']) : null,
            'idempotencyKey' => $validated['idempotencyKey'],
        ];
    }

    private function createRefund(CustomerReturn $return, ?WarrantyRepair $warranty, ReturnRefundType $type, array $values, User $actor): CustomerReturnRefund
    {
        if ($existing = CustomerReturnRefund::query()->where('idempotency_key', $values['idempotencyKey'])->first()) {
            if ($existing->customer_return_id !== $return->id || $existing->warranty_repair_id !== $warranty?->id) {
                throw new ReturnRefundException('This refund request conflicts with an existing transaction.');
            }

            return $existing;
        }
        if (CustomerReturnRefund::query()->where('customer_return_id', $return->id)->exists()) {
            throw new ReturnRefundException('A customer refund has already been recorded for this Return.');
        }
        if ($warranty !== null && CustomerReturnRefund::query()->where('warranty_repair_id', $warranty->id)->exists()) {
            throw new ReturnRefundException('A customer refund has already been recorded for this Warranty case.');
        }

        $refund = CustomerReturnRefund::query()->create([
            'customer_return_id' => $return->id,
            'warranty_repair_id' => $warranty?->id,
            'return_type' => $type,
            'status' => ReturnRefundStatus::Refunded,
            'refund_amount' => $values['amount'],
            'currency' => 'AED',
            'refund_date' => $values['refundDate'],
            'external_refund_reference' => $values['externalReference'],
            'note' => $values['note'],
            'idempotency_key' => $values['idempotencyKey'],
            'recorded_by_user_id' => $actor->id,
        ]);
        $this->activity->log('return.refund_recorded', $actor, $return, [
            'return_reference' => $return->reference,
            'warranty_reference' => $warranty?->reference,
            'changed_fields' => ['refund_amount', 'refund_date', 'external_refund_reference', 'note'],
        ]);

        return $refund;
    }

    private function createFinancialReturn(WarrantyRepair $warranty, ?string $reference, CarbonImmutable $refundDate, ?string $note, User $actor): CustomerReturn
    {
        if ($reference === null) {
            throw new ReturnRefundException('A Return reference must be reserved before recording this refund.');
        }
        $order = Order::query()->with('fulfillment')->lockForUpdate()->findOrFail($warranty->order_id);
        if ($order->status !== OrderStatus::Fulfilled || $order->fulfillment === null) {
            throw new ReturnRefundException('Only a fulfilled Order can be linked to a customer refund.');
        }
        $fulfillmentItem = OrderFulfillmentItem::query()
            ->with('orderItem:id,sku,product_name')
            ->where('order_fulfillment_id', $order->fulfillment->id)
            ->whereHas('orderItem', fn ($query) => $query->where('product_id', $warranty->product_id))
            ->first();
        if ($fulfillmentItem === null || $warranty->quantity > $fulfillmentItem->quantity) {
            throw new ReturnRefundException('The Warranty item cannot be matched safely to the fulfilled Order.');
        }

        $return = CustomerReturn::query()->create([
            'reference' => $reference,
            'order_id' => $order->id,
            'marketplace_platform_id' => $order->marketplace_platform_id,
            'fulfillment_warehouse_id' => app(OrderShipmentStockCorrectionService::class)->correctedWarehouseId($order) ?? $order->warehouse_id,
            'status' => CustomerReturnStatus::Completed,
            'return_source' => CustomerReturnSource::Manual,
            'receiving_warehouse_id' => null,
            'reported_at' => $refundDate,
            'completed_at' => $refundDate,
            'created_by_user_id' => $actor->id,
            'notes' => $note,
            'idempotency_key' => $warranty->idempotency_key,
        ]);
        CustomerReturnItem::query()->create([
            'customer_return_id' => $return->id,
            'order_item_id' => $fulfillmentItem->order_item_id,
            'order_fulfillment_item_id' => $fulfillmentItem->id,
            'product_id' => $warranty->product_id,
            'sku_snapshot' => $fulfillmentItem->orderItem->sku,
            'product_name_snapshot' => $fulfillmentItem->orderItem->product_name,
            'fulfilled_quantity_snapshot' => $fulfillmentItem->quantity,
            'return_quantity' => $warranty->quantity,
            'inventory_unit_cost' => $fulfillmentItem->inventory_unit_cost,
            'return_reason' => CustomerReturnReason::Other,
            'reason_notes' => 'Financial Warranty refund; no inventory receipt was recorded.',
        ]);
        CustomerReturnStatusEvent::query()->create([
            'customer_return_id' => $return->id,
            'from_status' => null,
            'to_status' => CustomerReturnStatus::Completed,
            'actor_user_id' => $actor->id,
            'reason' => 'Warranty customer refund recorded without inventory movement.',
            'created_at' => now(),
        ]);
        $this->activity->log('customer_return.financial_created', $actor, $return, [
            'return_reference' => $return->reference,
            'order_id' => $order->id,
            'warranty_reference' => $warranty->reference,
        ]);

        return $return;
    }

    private function transaction(callable $operation): CustomerReturnRefund
    {
        try {
            return DB::transaction($operation, 5);
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw new ReturnRefundException('This refund has already been recorded.');
            }

            throw $exception;
        }
    }

    private function typeFor(CustomerReturn $return): ReturnRefundType
    {
        return $return->return_source === CustomerReturnSource::Marketplace
            ? ReturnRefundType::MarketplaceRefund
            : ReturnRefundType::CustomerReturn;
    }

    private function roundMoney(string $amount): string
    {
        return bcadd($amount, '0.005', 2);
    }
}
