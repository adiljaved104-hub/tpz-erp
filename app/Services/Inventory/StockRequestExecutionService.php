<?php

namespace App\Services\Inventory;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\StockRequestPurpose;
use App\Enums\StockRequestSourceStatus;
use App\Enums\StockRequestStatus;
use App\Models\Employee;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\StockRequest;
use App\Models\StockRequestExecution;
use App\Models\StockRequestExecutionLine;
use App\Models\StockRequestItem;
use App\Models\StockRequestSourceApprovalEvent;
use App\Models\StockRequestSourceLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStockVisibilityGrant;
use App\Services\ActivityLogger;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Notifications\StockRequestNotificationDispatcher;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Orders\OrderService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StockRequestExecutionService
{
    public function __construct(
        private readonly InventoryAuthorization $authorization,
        private readonly InventoryAllocationService $allocations,
        private readonly OrderResponsibilityScopeService $orderScope,
        private readonly OrderService $orders,
        private readonly ActivityLogger $activity,
        private readonly StockRequestNotificationDispatcher $notifications,
        private readonly StockRequestService $requests,
        private readonly StockRequestApprovalService $approvals,
    ) {}

    public function canExecute(User $actor, StockRequest $request): bool
    {
        return $request->status === StockRequestStatus::Approved
            && $this->requests->hasCompleteOperationalScope($actor, $request) && ! $this->requests->isClosed($request)
            && $this->requests->requesterStillEligibleForExecution($request)
            && $this->authorization->allows($actor, InventoryPermission::ExecuteStockRequests);
    }

    public function execute(StockRequest $request, string $idempotencyKey, User $actor): StockRequestExecution
    {
        $request = StockRequest::query()->findOrFail($request->id);
        $this->authorization->authorize($actor, InventoryPermission::ExecuteStockRequests);
        if (! $this->requests->hasCompleteOperationalScope($actor, $request)) {
            throw new AuthorizationException('You are not authorized to execute this Stock Request.');
        }
        if ($this->requests->isClosed($request)) {
            throw ValidationException::withMessages(['request' => 'Outstanding work is closed. Submit a new scoped request with fresh approvals.']);
        }
        Validator::make(['idempotency_key' => $idempotencyKey], ['idempotency_key' => ['required', 'uuid']])->validate();

        $execution = $request->purpose === StockRequestPurpose::ForOrder && $request->marketplace_identity_hash === null
            ? $this->executeForOrder($request, $idempotencyKey, $actor)
            : $this->executePermanentTransfer($request, $idempotencyKey, $actor);
        // The transfer is committed. A notification transport failure must not
        // report that inventory execution failed or invite another transfer.
        try {
            $this->notifications->completed($request->refresh());
        } catch (\Throwable $exception) {
            try {
                report($exception);
            } catch (\Throwable) {
                // Reporting is also outside the inventory transaction.
            }
        }

        return $execution;
    }

    public function canApproveAndTransfer(User $actor, StockRequest $request): bool
    {
        return $actor->employee?->role === EmployeeRole::Owner
            && ! $this->requests->isClosed($request)
            && $this->requests->requesterStillEligibleForExecution($request)
            && $this->authorization->allows($actor, InventoryPermission::ExecuteStockRequests)
            && $this->authorization->allows($actor, InventoryPermission::DecideAllStockRequestSources)
            && $request->purpose === StockRequestPurpose::PermanentTransfer
            && ! in_array($request->status, [StockRequestStatus::Completed, StockRequestStatus::Rejected], true);
    }

    /** @param array<int, int>|null $approvedQuantities */
    public function approveAndTransfer(StockRequest $request, string $idempotencyKey, User $actor, ?array $approvedQuantities = null): StockRequestExecution
    {
        if ($actor->employee?->role !== EmployeeRole::Owner
            || ! $this->authorization->allows($actor, InventoryPermission::ExecuteStockRequests)
            || ! $this->authorization->allows($actor, InventoryPermission::DecideAllStockRequestSources)
            || $request->purpose !== StockRequestPurpose::PermanentTransfer) {
            throw new AuthorizationException('Only an authorized Owner can approve and transfer this Stock Request.');
        }
        Validator::make(['idempotency_key' => $idempotencyKey], ['idempotency_key' => ['required', 'uuid']])->validate();

        return DB::transaction(function () use ($request, $idempotencyKey, $actor, $approvedQuantities): StockRequestExecution {
            $locked = $this->lockContext($request, $actor);
            $actor = User::with('employee')->findOrFail($actor->id);
            $this->authorizeWholeRequest($actor, $locked);
            abort_unless($actor->employee?->role === EmployeeRole::Owner
                && $this->authorization->allows($actor, InventoryPermission::DecideAllStockRequestSources), 403);
            if ($existing = $this->existingExecution($locked, $idempotencyKey, $actor, exactOnly: $locked->status !== StockRequestStatus::Completed)) {
                return $existing;
            }
            $this->requests->assertRequesterStillEligible($locked);
            if ($locked->status === StockRequestStatus::Rejected || $locked->status === StockRequestStatus::Completed) {
                throw ValidationException::withMessages(['request' => 'This Stock Request is no longer available for transfer.']);
            }

            // An approval made earlier must not silently approve other pending sources.
            // When no new quantities are selected, transfer only the already approved units.
            if ($approvedQuantities === null && $locked->sourceLines()->where('approved_quantity', '>', 0)->exists()) {
                $approvedQuantities = [];
            }

            foreach ($locked->sourceLines()->with('item')->where('status', StockRequestSourceStatus::Pending->value)->lockForUpdate()->get() as $line) {
                if ((int) $line->approved_quantity > 0) {
                    if (! is_array($approvedQuantities) || ! array_key_exists($line->id, $approvedQuantities)) {
                        continue;
                    }
                }
                $remaining = max(0, (int) $line->proposed_quantity - (int) $line->approved_quantity);
                $quantity = is_array($approvedQuantities)
                    ? (int) ($approvedQuantities[$line->id] ?? 0)
                    : min($remaining, $this->approvals->availableQuantity($line));
                if ($quantity > $remaining) {
                    throw ValidationException::withMessages(['approved_quantities' => 'An approval quantity exceeds the remaining requested quantity.']);
                }
                if ($quantity > 0) {
                    $this->approvals->decide($line, StockRequestSourceStatus::Approved, 'Owner approved and transferred in one operation.', (string) str()->uuid(), $actor, $quantity);
                }
            }

            $locked->refresh();
            if (! in_array($locked->status, [StockRequestStatus::Approved, StockRequestStatus::PartiallyApproved], true)) {
                throw ValidationException::withMessages(['request' => 'At least one approved stock source is required before transfer.']);
            }

            return $this->executePermanentTransfer($locked, $idempotencyKey, $actor, ownerOverride: true);
        }, 5);
    }

    /** @return array<int, string> */
    public function summary(StockRequest $request): array
    {
        $actor = auth()->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException;
        }
        $this->authorizeWholeRequest($actor, $request);

        return $request->sourceLines()->with(['item', 'account'])->orderBy('id')->get()
            ->map(fn (StockRequestSourceLine $line): string => $request->marketplace_identity_hash !== null
                ? "Transfer {$line->proposed_quantity} × {$line->item->sku} from {$line->source_label} to {$request->requester?->name} for marketplace order {$request->marketplace_order_number}. Linking the Sales Order will not move stock."
                : ($request->purpose === StockRequestPurpose::ForOrder
                ? "Reserve {$line->proposed_quantity} × {$line->item->sku} from {$line->source_label} for Order {$request->order?->reference}"
                : "Transfer {$line->approved_quantity}/{$line->proposed_quantity} approved, {$line->transferred_quantity} transferred, ".max(0, (int) $line->approved_quantity - (int) $line->transferred_quantity)." remaining × {$line->item->sku} from {$line->source_label} to {$request->requester?->name}"))
            ->all();
    }

    private function executeForOrder(StockRequest $request, string $idempotencyKey, User $actor): StockRequestExecution
    {
        $order = $request->order()->first();
        if (! $order instanceof Order) {
            throw ValidationException::withMessages(['execution' => 'The linked Order or active requester is no longer available.']);
        }
        // Keep durable reference allocation outside every business transaction.
        $refs = $this->orders->preallocateReservationReferences($order);

        return DB::transaction(function () use ($request, $order, $actor, $idempotencyKey, $refs): StockRequestExecution {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $request = $this->lockContext($request, $actor);
            abort_unless($request->purpose === StockRequestPurpose::ForOrder, 403);
            $actor = User::with('employee')->findOrFail($actor->id);
            $this->authorizeWholeRequest($actor, $request);
            if ($existing = $this->existingExecution($request, $idempotencyKey, $actor)) {
                return $existing;
            }
            $this->requests->assertRequesterStillEligible($request);
            $this->assertApproved($request);
            $this->assertOutstandingApprovals($request, $actor, false, $idempotencyKey);
            $request->load(['requester.user.employee', 'items.sourceLines.account']);
            [$sourcesByItemId, $sourceDistribution] = $this->orderSourceMaps($request, $order);
            $execution = null;
            $this->orders->reserveDraft(
                $order,
                $actor,
                $sourcesByItemId,
                $request->requester->user,
                function (Order $lockedOrder, Collection $items) use ($request, $actor, $idempotencyKey, $sourceDistribution, &$execution): void {
                    $lockedRequest = StockRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                    $this->assertApproved($lockedRequest);
                    if ($lockedRequest->execution()->exists()) {
                        throw ValidationException::withMessages(['execution' => 'This Stock Request has already been executed.']);
                    }
                    $execution = StockRequestExecution::query()->create([
                        'stock_request_id' => $lockedRequest->id,
                        'executed_by_user_id' => $actor->id,
                        'order_id' => $lockedOrder->id,
                        'execution_type' => 'order_reservation',
                        'idempotency_key' => $idempotencyKey,
                        'executed_at' => now(),
                    ]);
                    foreach ($items as $item) {
                        $reservation = $item->reservation()->firstOrFail();
                        foreach ($sourceDistribution[$item->id] ?? [] as $part) {
                            $this->createExecutionLine($execution, $part['item'], $part['source'], $part['quantity'], $reservation, null, 'order_reservation');
                        }
                    }
                    $lockedRequest->forceFill(['status' => StockRequestStatus::Completed])->save();
                    $this->activity->log('stock_request.completed', $actor, $lockedRequest, ['execution_id' => $execution->id, 'execution_type' => 'order_reservation', 'order_id' => $lockedOrder->id]);
                },
                $refs,
            );

            return $this->executionDetails($execution, $request, $actor);
        }, 5);
    }

    private function executePermanentTransfer(StockRequest $request, string $idempotencyKey, User $actor, bool $ownerOverride = false): StockRequestExecution
    {
        return DB::transaction(function () use ($request, $idempotencyKey, $actor, $ownerOverride): StockRequestExecution {
            $locked = $this->lockContext($request, $actor);
            abort_unless($locked->purpose === StockRequestPurpose::PermanentTransfer || $locked->marketplace_identity_hash !== null, 403);
            $actor = User::with('employee')->findOrFail($actor->id);
            $this->authorizeWholeRequest($actor, $locked);
            if ($existing = $this->existingExecution($locked, $idempotencyKey, $actor, exactOnly: $ownerOverride)) {
                return $existing;
            }
            if ($locked->marketplace_identity_hash !== null) {
                app(StockRequestOrderService::class)->assertPreOrderCanTransfer($locked);
            }
            $this->requests->assertRequesterStillEligible($locked);
            if ($locked->status !== StockRequestStatus::Approved && $locked->status !== StockRequestStatus::PartiallyApproved) {
                throw ValidationException::withMessages(['execution' => 'This Stock Request has no approved stock available for transfer.']);
            }
            $execution = $locked->execution()->first();
            $locked->load(['requester.user', 'items.inventory', 'items.sourceLines.account']);
            $this->assertOutstandingApprovals($locked, $actor, $ownerOverride, $idempotencyKey);
            if (! $locked->requester?->status || ! $locked->requester->user instanceof User) {
                throw ValidationException::withMessages(['execution' => 'The requester is no longer an active employee with a login account.']);
            }
            $destination = $this->allocations->employeeAccount($locked->requested_by_employee_id);
            $executionType = $locked->marketplace_identity_hash === null ? 'permanent_transfer' : 'marketplace_order_transfer';
            $execution ??= StockRequestExecution::query()->create([
                'stock_request_id' => $locked->id, 'executed_by_user_id' => $actor->id,
                'order_id' => null, 'execution_type' => $executionType,
                'idempotency_key' => $idempotencyKey, 'executed_at' => now(),
            ]);
            $operationKeyUsed = false;
            foreach ($locked->items as $item) {
                $transferable = $item->sourceLines->sum(fn (StockRequestSourceLine $source): int => max(0, (int) $source->approved_quantity - (int) $source->transferred_quantity));
                if ($transferable < 1) {
                    continue;
                }
                foreach ($item->sourceLines as $source) {
                    $quantity = max(0, (int) $source->approved_quantity - (int) $source->transferred_quantity);
                    if ($quantity < 1) {
                        continue;
                    }
                    if ($locked->marketplace_identity_hash !== null) {
                        $this->allocations->transferExact($item->inventory, $source->account, $destination, $quantity, $actor, $locked,
                            'stock_request_marketplace_transfer', 'Fully approved stock transfer for a new marketplace order');
                    } else {
                        $this->allocations->transferExact($item->inventory, $source->account, $destination, $quantity, $actor, $locked);
                    }
                    $source->forceFill(['transferred_quantity' => (int) $source->transferred_quantity + $quantity])->save();
                    $this->createExecutionLine($execution, $item, $source, $quantity, null, $destination->id, $executionType, $operationKeyUsed ? null : $idempotencyKey);
                    $operationKeyUsed = true;
                }
            }
            $allTransferred = $locked->items()->with('sourceLines')->get()->every(fn (StockRequestItem $item): bool => (int) $item->sourceLines->sum('transferred_quantity') >= $item->quantity);
            $locked->forceFill(['status' => $allTransferred ? StockRequestStatus::Completed : StockRequestStatus::PartiallyApproved])->save();
            $this->activity->log('stock_request.completed', $actor, $locked, ['execution_id' => $execution->id, 'execution_type' => $executionType]);

            return $this->executionDetails($execution, $locked, $actor);
        }, 5);
    }

    private function authorizeWholeRequest(User $actor, StockRequest $request): void
    {
        $this->authorization->authorize($actor, InventoryPermission::ExecuteStockRequests);
        if (! $this->requests->hasCompleteOperationalScope($actor, $request)) {
            throw new AuthorizationException('Current responsibility for every request item is required. Partial visibility does not authorize execution.');
        }
        if ($this->requests->isClosed($request)) {
            throw ValidationException::withMessages(['request' => 'Outstanding work is closed. Submit a new scoped request with fresh approvals.']);
        }
    }

    /** Lock current authorization and approval inputs before any consistent reads/mutations. */
    private function lockContext(StockRequest $request, User $actor): StockRequest
    {
        $request = StockRequest::query()->lockForUpdate()->findOrFail($request->id);
        $items = $request->items()->orderBy('id')->lockForUpdate()->get();
        $lines = $request->sourceLines()->orderBy('id')->lockForUpdate()->get();
        $accounts = InventoryAllocationAccount::query()->whereKey($lines->pluck('inventory_allocation_account_id'))->orderBy('id')->lockForUpdate()->get();
        $events = StockRequestSourceApprovalEvent::query()->whereIn('stock_request_source_line_id', $lines->modelKeys())->orderBy('id')->lockForUpdate()->get();
        $userIds = $events->pluck('actor_user_id')->merge($lines->pluck('decided_by_user_id'))->push($actor->id)->filter()->unique();
        $employees = Employee::query()->where(fn ($q) => $q->whereIn('user_id', $userIds)
            ->orWhereIn('id', $accounts->pluck('employee_id')->push($request->requested_by_employee_id)->filter()))->orderBy('id')->lockForUpdate()->get();
        $userIds = $userIds->merge($employees->pluck('user_id'))->filter()->unique();
        User::query()->whereKey($userIds)->orderBy('id')->lockForUpdate()->get();
        ResponsibilityAssignment::query()->whereIn('employee_id', $employees->modelKeys())->orderBy('id')->lockForUpdate()->get();
        WarehouseStockVisibilityGrant::query()->whereIn('employee_id', $employees->modelKeys())->orderBy('id')->lockForUpdate()->get();
        DB::table('employee_permission_overrides')->whereIn('employee_id', $employees->modelKeys())->orderBy('id')->lockForUpdate()->get();
        DB::table('teams')->whereIn('id', $accounts->pluck('team_id')->filter())->orderBy('id')->lockForUpdate()->get();
        $inventories = ProductInventory::query()->whereKey($items->pluck('product_inventory_id'))->orderBy('id')->lockForUpdate()->get();
        Product::query()->whereKey($inventories->pluck('product_id'))->orderBy('id')->lockForUpdate()->get();
        Warehouse::query()->whereKey($inventories->pluck('warehouse_id'))->orderBy('id')->lockForUpdate()->get();
        foreach ($employees as $employee) {
            app(EmployeePermissionOverrideResolver::class)->forgetEmployee($employee->id);
        }
        $request->setRelation('items', $items);
        $request->setRelation('sourceLines', $lines);

        return $request;
    }

    private function existingExecution(StockRequest $request, string $key, User $actor, bool $exactOnly = false): ?StockRequestExecution
    {
        $execution = StockRequestExecution::query()->where('idempotency_key', $key)->first();
        $line = StockRequestExecutionLine::query()->where('idempotency_key', $key)->first();
        if (($execution !== null && $execution->stock_request_id !== $request->id)
            || ($line !== null && ! $request->execution()->whereKey($line->stock_request_execution_id)->exists())) {
            throw ValidationException::withMessages(['execution' => 'This execution key belongs to another Stock Request.']);
        }
        if ($execution === null && $line !== null) {
            $execution = StockRequestExecution::query()->findOrFail($line->stock_request_execution_id);
        }
        if (! $exactOnly) {
            $execution ??= $request->execution()->first();
        }

        return $execution === null ? null : $this->executionDetails($execution, $request, $actor);
    }

    private function executionDetails(StockRequestExecution $execution, StockRequest $request, User $actor): StockRequestExecution
    {
        $this->authorizeWholeRequest($actor, $request);
        if ($execution->stock_request_id !== $request->id
            || $execution->lines()->whereNotIn('stock_request_item_id', $request->items()->select('id'))->exists()
            || $execution->lines()->whereNotIn('product_inventory_id', $request->items()->select('product_inventory_id'))->exists()) {
            throw ValidationException::withMessages(['execution' => 'Execution details do not match this request. Owner review is required.']);
        }

        return $execution->load('lines');
    }

    /** Validate only untransferred approvals; completed history is never reclassified. */
    private function assertOutstandingApprovals(StockRequest $request, User $actor, bool $ownerOverride, string $operationKey): void
    {
        $overridden = [];
        foreach ($request->sourceLines()->with(['account.employee', 'account.team', 'approvalEvents.actor.employee', 'decidedBy.employee'])->orderBy('id')->get() as $line) {
            $outstanding = max(0, (int) $line->approved_quantity - (int) $line->transferred_quantity);
            if ($outstanding === 0) {
                continue;
            }
            if (! $line->account?->status || ($line->account->team_id !== null && ! $line->account->team?->status)
                || $line->status === StockRequestSourceStatus::Rejected) {
                throw ValidationException::withMessages(['execution' => 'An outstanding source is no longer eligible. Owner review and fresh authorization are required.']);
            }
            $events = $line->approvalEvents->where('decision', StockRequestSourceStatus::Approved->value)->sortBy('id');
            if ($events->isNotEmpty() && (int) $events->sum('quantity') !== (int) $line->approved_quantity) {
                throw ValidationException::withMessages(['execution' => 'Approval quantities do not reconcile. Owner review is required.']);
            }
            $skip = (int) $line->transferred_quantity;
            $authorities = [];
            if ($events->isEmpty()) {
                $authorities[] = $line->decidedBy;
            } else {
                foreach ($events as $event) {
                    $consumed = min($skip, $event->quantity);
                    $skip -= $consumed;
                    if ($event->quantity > $consumed) {
                        $authorities[] = $event->actor;
                    }
                }
            }
            foreach ($authorities as $approver) {
                // canDecide revalidates active source-holder scope/permission,
                // or a still-authorized explicit Decide All approval.
                if (! $approver instanceof User || ! $this->approvals->canDecide($approver, $line)) {
                    if (! $ownerOverride || $actor->employee?->role !== EmployeeRole::Owner
                        || ! $this->authorization->allows($actor, InventoryPermission::DecideAllStockRequestSources)) {
                        throw ValidationException::withMessages(['execution' => 'Outstanding approval authority is no longer current. Owner must review and explicitly approve the transfer; stock was not moved.']);
                    }
                    $overridden[] = $line->id;
                }
            }
        }
        if ($overridden !== []) {
            $this->activity->log('stock_request.execution_owner_override', $actor, $request, [
                'operation_key' => $operationKey, 'source_line_ids' => array_values(array_unique($overridden)),
                'reason' => 'Owner explicitly confirmed Approve & Transfer after reviewing stale outstanding approval authority. Historical approvals unchanged.',
            ]);
        }
    }

    /** @return array{0: array<int, array<int, int>>, 1: array<int, array<int, array{item: StockRequestItem, source: StockRequestSourceLine, quantity: int}>>} */
    private function orderSourceMaps(StockRequest $request, Order $order): array
    {
        $requestItems = $request->items->keyBy('product_inventory_id');
        $orderItems = $order->items()->orderBy('line_number')->orderBy('id')->get();
        $inventories = $request->items->keyBy(fn (StockRequestItem $item): string => "{$item->inventory->product_id}:{$item->inventory->warehouse_id}");
        $required = $orderItems->groupBy('product_id')->map->sum('ordered_quantity');

        foreach ($required as $productId => $quantity) {
            $requestItem = $inventories->get("{$productId}:{$order->warehouse_id}");
            if (! $requestItem instanceof StockRequestItem || $requestItem->quantity !== (int) $quantity) {
                throw ValidationException::withMessages(['execution' => 'The approved request quantities no longer match the linked Order.']);
            }
        }
        if ($required->count() !== $requestItems->count()) {
            throw ValidationException::withMessages(['execution' => 'The approved request products no longer match the linked Order.']);
        }

        $maps = [];
        $distribution = [];
        foreach ($required as $productId => $quantity) {
            $requestItem = $inventories->get("{$productId}:{$order->warehouse_id}");
            $this->assertItemFullyApproved($requestItem);
            $pool = $requestItem->sourceLines->map(fn (StockRequestSourceLine $line): array => ['line' => $line, 'remaining' => $line->proposed_quantity])->values()->all();
            foreach ($orderItems->where('product_id', (int) $productId) as $orderItem) {
                $needed = $orderItem->ordered_quantity;
                foreach ($pool as $index => $entry) {
                    if ($needed === 0 || $entry['remaining'] === 0) {
                        continue;
                    }
                    $take = min($needed, $entry['remaining']);
                    $maps[$orderItem->id][$entry['line']->inventory_allocation_account_id] = ($maps[$orderItem->id][$entry['line']->inventory_allocation_account_id] ?? 0) + $take;
                    $distribution[$orderItem->id][] = ['item' => $requestItem, 'source' => $entry['line'], 'quantity' => $take];
                    $pool[$index]['remaining'] -= $take;
                    $needed -= $take;
                }
                if ($needed > 0) {
                    throw ValidationException::withMessages(['execution' => 'Approved stock sources no longer cover the linked Order quantity.']);
                }
            }
        }

        return [$maps, $distribution];
    }

    private function assertApproved(StockRequest $request): void
    {
        if ($request->status === StockRequestStatus::Completed) {
            throw ValidationException::withMessages(['execution' => 'This Stock Request has already been executed.']);
        }
        if ($request->status === StockRequestStatus::Rejected) {
            throw ValidationException::withMessages(['execution' => 'This Stock Request was rejected and cannot be executed.']);
        }
        if ($request->status !== StockRequestStatus::Approved) {
            throw ValidationException::withMessages(['execution' => 'This Stock Request still has pending approvals.']);
        }
    }

    private function assertItemFullyApproved(StockRequestItem $item): void
    {
        if ($item->sourceLines->isEmpty()
            || $item->sourceLines->contains(fn (StockRequestSourceLine $line): bool => $line->status !== StockRequestSourceStatus::Approved)
            || (int) $item->sourceLines->sum('proposed_quantity') !== $item->quantity) {
            throw ValidationException::withMessages(['execution' => "{$item->sku} does not have complete approved source quantities."]);
        }
    }

    private function createExecutionLine(StockRequestExecution $execution, StockRequestItem $item, StockRequestSourceLine $source, int $quantity, ?InventoryReservation $reservation, ?int $destinationAccountId, string $type, ?string $idempotencyKey = null): void
    {
        StockRequestExecutionLine::query()->create([
            'stock_request_execution_id' => $execution->id,
            'stock_request_item_id' => $item->id,
            'stock_request_source_line_id' => $source->id,
            'product_inventory_id' => $item->product_inventory_id,
            'source_account_id' => $source->inventory_allocation_account_id,
            'destination_account_id' => $destinationAccountId,
            'inventory_reservation_id' => $reservation?->id,
            'quantity' => $quantity,
            'execution_type' => $type,
            'idempotency_key' => $idempotencyKey,
        ]);
    }
}
