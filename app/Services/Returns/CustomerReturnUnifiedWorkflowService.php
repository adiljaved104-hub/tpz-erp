<?php

namespace App\Services\Returns;

use App\DTOs\Returns\CreateCustomerReturnData;
use App\DTOs\Returns\InspectCustomerReturnItemData;
use App\Enums\CustomerReturnPermission;
use App\Enums\CustomerReturnReason;
use App\Exceptions\CustomerReturnException;
use App\Models\CustomerReturn;
use App\Models\Order;
use App\Models\User;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Orders\AfterSalesOrderReferenceService;
use App\Services\Orders\OrderShipmentStockCorrectionService;
use App\Services\ReferenceSequenceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CustomerReturnUnifiedWorkflowService
{
    public function __construct(
        private readonly CustomerReturnService $returns,
        private readonly CustomerReturnQuarantineService $quarantine,
        private readonly CustomerReturnAuthorization $authorization,
        private readonly ReferenceSequenceService $references,
    ) {}

    /** @param array<string, mixed> $input */
    public function submit(array $input, User $actor, bool $complete, string $submissionKey): CustomerReturn
    {
        $data = Validator::make($input, [
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'receiving_warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'physical_received' => ['sometimes', 'boolean'],
            'return_date' => ['nullable', 'date_format:Y-m-d'],
            'received_date' => ['nullable', 'date_format:Y-m-d', 'prohibited_unless:physical_received,true'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'disposition_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.condition' => ['nullable', 'in:sellable,non_sellable,mixed'],
            'items.*.initial_sellable' => ['nullable', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_fulfillment_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.return_reason' => ['required', 'string'],
            'items.*.reason_notes' => ['nullable', 'string', 'max:2000'],
            'items.*.qc_outcome' => ['nullable', 'in:pass,fail,mixed,pending,quarantine'],
            'items.*.sellable_quantity' => ['nullable', 'integer', 'min:0'],
            'items.*.damaged_quantity' => ['nullable', 'integer', 'min:0'],
            'items.*.problem_type' => ['nullable', 'in:damaged,defective,missing_accessories,other,wrong_item,serial_mismatch,empty_package'],
            'items.*.actual_custody_quantity' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'items.*.actual_product_name' => ['nullable', 'string', 'max:255'],
            'items.*.actual_serial_number' => ['nullable', 'string', 'max:255'],
            'items.*.qc_remarks' => ['nullable', 'string', 'max:5000'],
        ])->validate();
        $data['physical_received'] = (bool) ($data['physical_received'] ?? false);
        if (! Str::isUuid($submissionKey)) {
            throw new CustomerReturnException('Invalid submission. Refresh the form and try again.');
        }
        $this->authorization->authorize($actor, CustomerReturnPermission::Create);
        if ($complete && ! $data['physical_received']) {
            throw new CustomerReturnException('Confirm physical receipt before completing QC.');
        }
        if ($data['physical_received']) {
            $this->authorization->authorize($actor, CustomerReturnPermission::Receive);
        }
        $hasQcDecision = collect($data['items'])->contains(fn (array $line): bool => ($line['qc_outcome'] ?? 'pending') !== 'pending');
        if (! $data['physical_received'] && $hasQcDecision) {
            throw new CustomerReturnException('Save the package as pending; QC decisions can be recorded after physical receipt.');
        }
        if ($hasQcDecision) {
            $this->authorization->authorize($actor, CustomerReturnPermission::Inspect);
        }
        foreach ($data['items'] as $line) {
            if ($complete && ($line['qc_outcome'] ?? 'pending') === 'pending') {
                throw new CustomerReturnException('Use Save Pending while any item still needs QC.');
            }
            if (($line['qc_outcome'] ?? 'pending') !== 'pending') {
                if (in_array($line['qc_outcome'], ['fail', 'mixed'], true) && ! in_array($line['problem_type'] ?? null, ['damaged', 'defective', 'missing_accessories', 'other'], true)) {
                    throw new CustomerReturnException('Choose the actual problem for each failed item.');
                }
                if ($line['qc_outcome'] === 'mixed' && ((int) ($line['sellable_quantity'] ?? 0) < 1
                    || (int) ($line['damaged_quantity'] ?? 0) < 1
                    || (int) $line['sellable_quantity'] + (int) $line['damaged_quantity'] !== (int) $line['quantity'])) {
                    throw new CustomerReturnException('Mixed QC quantities must include PASS and FAIL units and add up to the returned quantity.');
                }
                if ($line['qc_outcome'] === 'quarantine' && ! in_array($line['problem_type'] ?? null, ['wrong_item', 'serial_mismatch', 'empty_package'], true)) {
                    throw new CustomerReturnException('Choose the identity or empty-package problem for quarantine.');
                }
            }
        }
        $groups = [];
        foreach ($data['items'] as $line) {
            $n = (int) $line['quantity'];
            $s = match ($line['condition'] ?? null) {
                'sellable' => $n,'non_sellable' => 0,'mixed' => (int) ($line['initial_sellable'] ?? 0),default => null
            };
            if (($line['condition'] ?? null) === 'mixed' && ($s < 1 || $s >= $n)) {
                throw new CustomerReturnException('Mixed condition requires at least one unit in each group.');
            }
            if ($s !== null) {
                $groups[$line['order_fulfillment_item_id']] = ['sellable' => $s, 'non_sellable' => $n - $s];
            }
        }
        if (! empty($data['disposition_date'])) {
            $this->authorization->authorize($actor, CustomerReturnPermission::RecordMarketplaceDisposition);
            if (count($groups) !== count($data['items']) || $data['physical_received'] || $complete) {
                throw new CustomerReturnException('Confirm marketplace quantities separately from company receipt.');
            }
        }
        $payloadHash = hash('sha256', json_encode([$data, $complete], JSON_THROW_ON_ERROR));
        $authorizedOrder = app(AfterSalesOrderReferenceService::class)->findAuthorized($actor, (int) $data['order_id']);
        if ($authorizedOrder === null) {
            throw new AuthorizationException;
        }
        $authorizedOrder->loadMissing('warehouse');
        // AfterSalesOrderReferenceService loads a display-only platform projection.
        // Eligibility needs the actual claims flag before references are reserved.
        $authorizedOrder->load('platform:id,customer_return_claims_enabled');
        if (app(CustomerReturnReadService::class)->usesMarketplaceDisposition(app(OrderShipmentStockCorrectionService::class)->effectiveWarehouse($authorizedOrder))
            && ($complete || $data['physical_received'])) {
            throw new CustomerReturnException('Use the Marketplace Return disposition and removal workflow for this Order.');
        }
        if ($existing = CustomerReturn::query()->where('idempotency_key', $submissionKey)->first()) {
            if ($existing->created_by_user_id !== $actor->id || $existing->workflow_payload_hash !== $payloadHash) {
                throw new CustomerReturnException('This submission ID was already used for a different Return.');
            }

            return $existing;
        }

        // Reserve all references on their own committed sequence transactions.
        // The create/receive/inspect services must not allocate one after the
        // atomic business transaction begins, even if a later step rolls back.
        $reserved = $this->reserveReferences($data, $authorizedOrder);
        if (! empty($data['disposition_date'])) {
            foreach ($groups as $id => $group) {
                foreach ($group as $kind => $quantity) {
                    if ($quantity > 0) {
                        $reserved['marketplace'][$id][$kind] = $this->references->nextStockMovementReference();
                    }
                }
            }
        }

        return DB::transaction(function () use ($data, $actor, $complete, $submissionKey, $payloadHash, $reserved, $groups): CustomerReturn {
            $order = Order::query()->with('warehouse')->lockForUpdate()->findOrFail($data['order_id']);
            if (app(AfterSalesOrderReferenceService::class)->findAuthorized($actor, $order->id) === null) {
                throw new AuthorizationException;
            }
            // Marketplace fulfilment has separate disposition/removal/physical
            // receipt rules. The shortcut must not create company inventory there.
            if (app(CustomerReturnReadService::class)->usesMarketplaceDisposition(app(OrderShipmentStockCorrectionService::class)->effectiveWarehouse($order))
                && ($complete || $data['physical_received'])) {
                throw new CustomerReturnException('Use the Marketplace Return disposition and removal workflow for this Order.');
            }
            if ($existing = CustomerReturn::query()->where('idempotency_key', $submissionKey)->first()) {
                if ($existing->created_by_user_id !== $actor->id || $existing->workflow_payload_hash !== $payloadHash) {
                    throw new CustomerReturnException('This submission ID was already used for a different Return.');
                }

                return $existing;
            }
            $items = array_map(fn (array $line): array => [
                'order_fulfillment_item_id' => (int) $line['order_fulfillment_item_id'],
                'quantity' => (int) $line['quantity'],
                'return_reason' => $line['return_reason'],
                'reason_notes' => $line['reason_notes'] ?? null,
            ], $data['items']);
            $return = $this->returns->create(new CreateCustomerReturnData(
                (int) $order->id, isset($data['receiving_warehouse_id']) ? (int) $data['receiving_warehouse_id'] : null, $items,
                $submissionKey, $data['notes'] ?? null, $data['return_date'] ?? null,
            ), $actor, $reserved['return']);
            $return->forceFill(['workflow_payload_hash' => $payloadHash])->save();
            if ($groups) {
                DB::table('return_refund_assessments')->where('customer_return_id', $return->id)->update(['intake' => json_encode($groups, JSON_THROW_ON_ERROR)]);
            }
            if (! empty($data['disposition_date'])) {
                if (! app(CustomerReturnReadService::class)->usesMarketplaceDisposition(app(OrderShipmentStockCorrectionService::class)->effectiveWarehouse($order))) {
                    throw new CustomerReturnException('This order requires company receipt.');
                }
                foreach ($return->items as $item) {
                    $id = $item->order_fulfillment_item_id;
                    app(MarketplaceReturnService::class)->disposition($item, $groups[$id]['sellable'], $groups[$id]['non_sellable'], (string) Str::uuid(), $actor, null, $reserved['marketplace'][$id], $data['disposition_date']);
                }

                return $return->refresh();
            }
            if (! $data['physical_received']) {
                return $return;
            }
            foreach ($data['items'] as $line) {
                if (($line['qc_outcome'] ?? 'pending') !== 'quarantine') {
                    continue;
                }
                $item = $return->items->firstWhere('order_fulfillment_item_id', (int) $line['order_fulfillment_item_id']);
                $this->quarantine->flagBeforeReceipt($item, [
                    'problem_type' => $line['problem_type'],
                    'actual_custody_quantity' => (int) ($line['actual_custody_quantity'] ?? ($line['problem_type'] === 'empty_package' ? 0 : 1)),
                    'actual_product_name' => $line['actual_product_name'] ?? null,
                    'actual_serial_number' => $line['actual_serial_number'] ?? null,
                    'remarks' => $line['qc_remarks'] ?? null,
                ], $actor, $reserved['quarantine_claim'][(int) $line['order_fulfillment_item_id']] ?? null);
            }
            $this->returns->receive($return, $actor, $reserved['receipt'], $data['received_date'] ?? null);
            foreach ($data['items'] as $line) {
                if (in_array($line['qc_outcome'] ?? 'pending', ['quarantine', 'pending'], true)) {
                    continue;
                }
                $item = $return->items->firstWhere('order_fulfillment_item_id', (int) $line['order_fulfillment_item_id']);
                $this->returns->inspect($item, new InspectCustomerReturnItemData(
                    $line['qc_outcome'] === 'pass' ? (int) $line['quantity'] : ($line['qc_outcome'] === 'mixed' ? (int) $line['sellable_quantity'] : 0),
                    $line['qc_outcome'] === 'fail' ? (int) $line['quantity'] : ($line['qc_outcome'] === 'mixed' ? (int) $line['damaged_quantity'] : 0),
                    (string) Str::uuid(),
                    $line['qc_remarks'] ?? null,
                    $line['problem_type'] ?? null,
                ), $actor, $reserved['inspection'][(int) $line['order_fulfillment_item_id']]);
            }

            return $return->refresh();
        }, 5);
    }

    /** @param array<string, mixed> $data
     * @return array{return:string,receipt:array<int,string>,inspection:array<int,array<string,string>>,quarantine_claim:array<int,string>}
     */
    private function reserveReferences(array $data, Order $order): array
    {
        $reserved = [
            'return' => $this->references->nextCustomerReturnReference(),
            'receipt' => [],
            'inspection' => [],
            'quarantine_claim' => [],
        ];
        if (! $data['physical_received']) {
            return $reserved;
        }

        foreach ($data['items'] as $line) {
            $itemId = (int) $line['order_fulfillment_item_id'];
            $outcome = $line['qc_outcome'] ?? 'pending';
            if ($outcome === 'quarantine') {
                if ($order->marketplace_platform_id !== null
                    && $order->platform?->customer_return_claims_enabled === true) {
                    $reserved['quarantine_claim'][$itemId] = $this->references->nextReturnExceptionCaseReference();
                }

                continue;
            }
            $reserved['receipt'][$itemId] = $this->references->nextStockMovementReference();
            if ($outcome === 'pending') {
                continue;
            }
            $inspection = [];
            if (in_array($outcome, ['pass', 'mixed'], true)) {
                $inspection['sellable'] = $this->references->nextStockMovementReference();
            }
            if (in_array($outcome, ['fail', 'mixed'], true)) {
                $inspection['damaged'] = $this->references->nextStockMovementReference();
                $inspection['damage'] = $this->references->nextDamagedStockReference();
                if (($line['return_reason'] === CustomerReturnReason::DamagedByCustomer->value
                    || in_array($line['problem_type'] ?? null, ['damaged', 'defective', 'missing_accessories'], true))
                    && $order->marketplace_platform_id !== null
                    && $order->platform?->customer_return_claims_enabled === true) {
                    $inspection['claim'] = $this->references->nextSafetClaimReference();
                }
            }
            $reserved['inspection'][$itemId] = $inspection;
        }

        return $reserved;
    }
}
