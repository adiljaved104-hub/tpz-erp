<?php

namespace App\Services\Inventory;

use App\DTOs\StockRequests\CreateStockRequestData;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\StockRequestPurpose;
use App\Enums\StockRequestStatus;
use App\Models\ActivityLog;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationBalance;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\ProductInventory;
use App\Models\StockRequest;
use App\Models\StockRequestItem;
use App\Models\StockRequestSourceLine;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Notifications\StockRequestNotificationDispatcher;
use App\Services\Orders\OrderReadService;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\ReferenceSequenceService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use App\Services\Search\SearchQuery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockRequestService
{
    public function __construct(
        private readonly InventoryAuthorization $inventoryAuthorization,
        private readonly OrderAuthorization $orderAuthorization,
        private readonly OrderReadService $orders,
        private readonly ResponsibilityProductScopeService $responsibilities,
        private readonly ReferenceSequenceService $references,
        private readonly ActivityLogger $activity,
        private readonly StockRequestNotificationDispatcher $notifications,
    ) {}

    public function create(CreateStockRequestData $data, User $actor): StockRequest
    {
        $this->inventoryAuthorization->authorize($actor, InventoryPermission::CreateStockRequests);
        $validated = Validator::make([
            'purpose' => $data->purpose->value,
            'order_id' => $data->orderId,
            'marketplace_platform_id' => $data->marketplacePlatformId,
            'marketplace_order_number' => $data->marketplaceOrderNumber === null ? null : trim($data->marketplaceOrderNumber),
            'reason' => trim($data->reason),
            'idempotency_key' => $data->idempotencyKey,
            'items' => collect($data->items)->map(fn ($item): array => [
                'product_inventory_id' => $item->productInventoryId,
                'quantity' => $item->quantity,
                'sources' => $item->sources,
            ])->all(),
        ], [
            'purpose' => ['required', Rule::enum(StockRequestPurpose::class)],
            'order_id' => [
                Rule::requiredIf($data->purpose === StockRequestPurpose::ForOrder && $data->marketplacePlatformId === null),
                Rule::prohibitedIf($data->purpose !== StockRequestPurpose::ForOrder),
                'nullable', 'integer', 'exists:orders,id',
            ],
            'marketplace_platform_id' => [Rule::requiredIf($data->marketplaceOrderNumber !== null), Rule::prohibitedIf($data->purpose !== StockRequestPurpose::ForOrder || $data->orderId !== null), 'nullable', 'integer', 'exists:marketplace_platforms,id'],
            'marketplace_order_number' => [Rule::requiredIf($data->marketplacePlatformId !== null), Rule::prohibitedIf($data->purpose !== StockRequestPurpose::ForOrder || $data->orderId !== null), 'nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_inventory_id' => ['required', 'integer', 'distinct', 'exists:product_inventories,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.sources' => ['nullable', 'array', 'min:1', 'max:100'],
            'items.*.sources.*.account_id' => ['required', 'integer'],
            'items.*.sources.*.quantity' => ['required', 'integer', 'min:1'],
        ], [
            'order_id.required' => 'Please select the Order this stock is required for.',
            'order_id.prohibited' => 'An Order can only be selected when the purpose is For Order.',
            'reason.required' => 'Please provide a reason before continuing.',
            'reason.min' => 'Please provide a reason of at least 5 characters.',
            'items.required' => 'Please select at least one product.',
            'items.min' => 'Please select at least one product.',
            'items.max' => 'Select no more than 100 products in one request.',
            'items.*.product_inventory_id.required' => 'Please select a product for this row.',
            'items.*.product_inventory_id.distinct' => 'Each product and warehouse may appear only once.',
            'items.*.quantity.required' => 'Enter a quantity for this product.',
            'items.*.quantity.min' => 'Quantity must be at least 1.',
        ])->validate();

        if ($existing = StockRequest::query()->where('idempotency_key', $validated['idempotency_key'])->first()) {
            abort_unless($existing->created_by_user_id === $actor->id && $this->canView($actor, $existing), 403);

            return $existing;
        }

        $employee = $actor->employee;
        if ($employee === null || ! $employee->status) {
            throw ValidationException::withMessages(['requester' => 'An active Employee login is required to create a Stock Request.']);
        }

        $order = $validated['order_id'] === null ? null : Order::query()->findOrFail($validated['order_id']);
        if ($order !== null) {
            $this->orderAuthorization->authorize($actor, OrderPermission::View, $order);
        }

        $inventoryIds = collect($validated['items'])->pluck('product_inventory_id')->map(fn ($id): int => (int) $id)->sort()->values();
        $inventories = ProductInventory::query()->with(['product', 'warehouse'])->whereKey($inventoryIds)->get()->keyBy('id');
        foreach ($validated['items'] as $index => $item) {
            $inventory = $inventories->get($item['product_inventory_id']);
            if (! $inventory instanceof ProductInventory) {
                throw ValidationException::withMessages(["items.{$index}.product_inventory_id" => 'The selected inventory is no longer available.']);
            }
            $this->authorizeRequestInventory($actor, $inventory);
        }

        $reference = $this->references->nextStockRequestReference();

        try {
            $request = DB::transaction(function () use ($validated, $actor, $employee, $reference, $inventoryIds): StockRequest {
                $orderService = app(StockRequestOrderService::class);
                $order = $validated['order_id'] === null ? null : Order::query()->lockForUpdate()->findOrFail($validated['order_id']);
                $identity = null;
                $key = null;
                if ($validated['marketplace_platform_id'] !== null) {
                    $platform = MarketplacePlatform::query()->lockForUpdate()->findOrFail($validated['marketplace_platform_id']);
                    if (! $platform->status) {
                        throw ValidationException::withMessages(['marketplace_platform_id' => 'Select an active marketplace.']);
                    }
                    $identity = $orderService->identity($platform->id, $validated['marketplace_order_number']);
                    $key = $identity;
                    if (Order::query()->where('marketplace_platform_id', $platform->id)->whereRaw('LOWER(TRIM(external_order_number)) = ?', [mb_strtolower($validated['marketplace_order_number'])])->lockForUpdate()->first(['id']) !== null) {
                        throw ValidationException::withMessages(['marketplace_order_number' => 'This reference already has a Sales Order. Select the authorized existing order or ask the Owner to review it.']);
                    }
                } elseif ($order !== null) {
                    $this->orderAuthorization->authorize($actor, OrderPermission::View, $order);
                    $orderService->assertOpen($order);
                    $key = $order->marketplace_platform_id !== null && filled($order->external_order_number)
                        ? $orderService->identity($order->marketplace_platform_id, $order->external_order_number) : 'order:'.$order->id;
                }
                if ($key !== null && (StockRequest::query()->where('order_request_key', $key)->exists()
                    || ($order !== null && StockRequest::query()->where('order_id', $order->id)->whereNotIn('status', [StockRequestStatus::Rejected->value])->exists()))) {
                    throw ValidationException::withMessages(['order_id' => 'A stock request already covers this order. Review or close its outstanding work before requesting again.']);
                }
                $inventories = ProductInventory::query()
                    ->with(['product', 'warehouse'])
                    ->whereKey($inventoryIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($validated['marketplace_platform_id'] !== null) {
                    if ($inventories->pluck('warehouse_id')->unique()->count() !== 1) {
                        throw ValidationException::withMessages(['items' => 'All products for one marketplace order must use the same fulfillment warehouse.']);
                    }
                    foreach ($inventories as $inventory) {
                        if (! app(OrderResponsibilityScopeService::class)->canAccessProduct($actor, $inventory->product_id, $validated['marketplace_platform_id'], $inventory->warehouse_id)) {
                            throw new AuthorizationException('Current product and marketplace responsibility is required.');
                        }
                    }
                }
                if ($order !== null) {
                    $expected = collect($orderService->outstandingItems($actor, $order))->keyBy('product_inventory_id')->map(fn ($item) => $item['quantity'])->sortKeys()->all();
                    $submitted = collect($validated['items'])->keyBy('product_inventory_id')->map(fn ($item) => (int) $item['quantity'])->sortKeys()->all();
                    if ($expected !== $submitted) {
                        throw ValidationException::withMessages(['items' => 'Products and quantities must match the outstanding unreserved Sales Order. Select the order again to refresh them.']);
                    }
                }

                $request = StockRequest::query()->create([
                    'reference' => $reference,
                    'purpose' => $validated['purpose'],
                    'status' => StockRequestStatus::Pending,
                    'order_id' => $validated['order_id'],
                    'marketplace_platform_id' => $validated['marketplace_platform_id'],
                    'marketplace_order_number' => $validated['marketplace_order_number'],
                    'marketplace_identity_hash' => $identity,
                    'order_request_key' => $key,
                    'requested_by_employee_id' => $employee->id,
                    'created_by_user_id' => $actor->id,
                    'reason' => $validated['reason'],
                    'idempotency_key' => $validated['idempotency_key'],
                ]);

                foreach ($validated['items'] as $index => $item) {
                    $inventory = $inventories->get($item['product_inventory_id']);
                    $availability = $this->sourceAvailability($actor, (int) $inventory->id, true);
                    if ($identity !== null) {
                        $ownAccountId = InventoryAllocationAccount::query()->where('employee_id', $employee->id)->value('id');
                        $availability['holders'] = $availability['holders']->reject(fn ($holder) => $holder['account_id'] === $ownAccountId)->values();
                        $availability['requestable_available'] = (int) $availability['holders']->sum('available_quantity') + $availability['system_unassigned'];
                    }
                    $requested = (int) $item['quantity'];
                    if ($requested > $availability['requestable_available']) {
                        $available = $availability['requestable_available'];
                        $units = $available === 1 ? 'unit is' : 'units are';
                        throw ValidationException::withMessages([
                            "items.{$index}.quantity" => "{$inventory->product->sku} — Only {$available} {$units} currently available across Employee/Team and System / Unassigned sources.",
                        ]);
                    }

                    $remaining = $requested;
                    $proposed = $availability['holders']->map(function (array $holder) use (&$remaining): array {
                        $quantity = min($remaining, $holder['available_quantity']);
                        $remaining -= $quantity;

                        return $holder + ['proposed_quantity' => $quantity];
                    })->filter(fn (array $holder): bool => $holder['proposed_quantity'] > 0)->values()->all();

                    if ($item['sources'] !== null) {
                        $availableSources = $availability['holders']->keyBy('account_id');
                        if ($availability['system_account_id'] !== null) {
                            $availableSources->put($availability['system_account_id'], ['account_id' => $availability['system_account_id'], 'type' => 'system', 'label' => 'System / Unassigned Stock', 'available_quantity' => $availability['system_unassigned']]);
                        }
                        $selected = collect($item['sources']);
                        if ($selected->pluck('account_id')->unique()->count() !== $selected->count() || (int) $selected->sum('quantity') !== $requested) {
                            throw ValidationException::withMessages(["items.{$index}.sources" => 'Choose each stock source once, with quantities totaling the requested quantity.']);
                        }
                        $proposed = $selected->map(function (array $source) use ($availableSources, $index): array {
                            $available = $availableSources->get($source['account_id']);
                            if ($available === null || $source['quantity'] > $available['available_quantity']) {
                                throw ValidationException::withMessages(["items.{$index}.sources" => 'A selected source is unavailable or does not have the requested quantity.']);
                            }

                            return $available + ['proposed_quantity' => (int) $source['quantity']];
                        })->all();
                        $remaining = 0;
                    }

                    $requestItem = $request->items()->create([
                        'product_inventory_id' => $inventory->id,
                        'sku' => $inventory->product->sku,
                        'product_name' => $inventory->product->name,
                        'warehouse_name' => $inventory->warehouse->name,
                        'quantity' => $requested,
                        'proposed_sources' => $proposed,
                        'system_unassigned_quantity' => $availability['system_unassigned'],
                    ]);

                    foreach ($proposed as $source) {
                        $requestItem->sourceLines()->create([
                            'stock_request_id' => $request->id,
                            'inventory_allocation_account_id' => $source['account_id'],
                            'source_type' => $source['type'],
                            'source_label' => $source['label'],
                            'proposed_quantity' => $source['proposed_quantity'],
                        ]);
                    }

                    if ($remaining > 0) {
                        $requestItem->sourceLines()->create([
                            'stock_request_id' => $request->id,
                            'inventory_allocation_account_id' => $availability['system_account_id'],
                            'source_type' => 'system',
                            'source_label' => 'System / Unassigned Stock',
                            'proposed_quantity' => $remaining,
                        ]);
                    }
                }

                $this->activity->log('stock_request.created', $actor, $request, [
                    'request_reference' => $request->reference,
                    'purpose' => $request->purpose->value,
                    'order_id' => $request->order_id,
                    'marketplace_reference_recorded' => $identity !== null,
                    'requested_by_employee_id' => $employee->id,
                    'product_inventory_ids' => $inventoryIds->all(),
                    'reason_recorded' => true,
                ]);

                return $request->load(['items.sourceLines', 'requester', 'order']);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = StockRequest::query()->where('idempotency_key', $validated['idempotency_key'])->first();
            if ($existing !== null && $existing->created_by_user_id === $actor->id && $this->canView($actor, $existing)) {
                return $existing;
            }
            throw ValidationException::withMessages(['order_id' => 'This order or submission already has a Stock Request. Review the existing request.']);
        }
        if ($request->marketplace_identity_hash !== null) {
            DB::afterCommit(fn () => app(StockRequestOrderService::class)->reconcileRequest($request->id));
        }
        $this->notifications->created($request);

        return $request;
    }

    public function visibleQuery(User $actor): Builder
    {
        $this->inventoryAuthorization->authorize($actor, InventoryPermission::ViewStockRequests);
        $query = StockRequest::query()->with(['requester', 'order'])->withCount('items');
        if (! $this->responsibilities->requiresScope($actor)) {
            return $query;
        }

        $ids = $this->responsibilities->stockRequestInventoryIds($actor);

        return $query->whereHas('items')->where(function (Builder $scope) use ($actor, $ids): void {
            $scope->whereDoesntHave('items', fn (Builder $items) => $items->whereNotIn('product_inventory_id', $ids))
                ->orWhereHas('sourceLines', fn (Builder $lines) => $lines
                    ->whereHas('account', fn (Builder $accounts) => $accounts->where('employee_id', $actor->employee?->id))
                    ->whereHas('item', fn (Builder $items) => $items->whereIn('product_inventory_id', $ids)));
        })->where(fn (Builder $context) => $context->whereNull('order_id')->orWhereIn('order_id',
            app(OrderResponsibilityScopeService::class)->applyOrders(Order::query(), $actor)->select('orders.id')));
    }

    public function canView(User $actor, StockRequest $request): bool
    {
        if (! $this->inventoryAuthorization->allows($actor, InventoryPermission::ViewStockRequests)) {
            return false;
        }

        return $this->visibleQuery($actor)->whereKey($request->id)->exists();
    }

    /** Partial source-holder/read-grant visibility is never whole-request mutation authority. */
    public function hasCompleteOperationalScope(User $actor, StockRequest $request): bool
    {
        if ($actor->employee?->status !== true || ! $this->canView($actor, $request)) {
            return false;
        }

        return $request->items()->exists()
            && ! $request->items()->whereNotIn('product_inventory_id', $this->responsibilities->inventoryIds($actor))->exists()
            && ($request->order_id === null || app(OrderResponsibilityScopeService::class)->canAccessOrder($actor, $request->order));
    }

    /**
     * Scope item/source details inside a request that involves several staff
     * members. A source holder may see only their proposed source lines, not
     * another employee's products or stock-routing quantities.
     *
     * @return Collection<int, StockRequestItem>
     */
    public function visibleItems(User $actor, StockRequest $request): Collection
    {
        if (! $this->canView($actor, $request)) {
            return collect();
        }

        $request->loadMissing('items.sourceLines.account');
        if (! $this->responsibilities->requiresScope($actor)) {
            return $request->items;
        }

        $employeeId = $actor->employee?->id;
        $allowed = $this->responsibilities->stockRequestInventoryIds($actor)->pluck('product_inventories.id');
        if ($request->requested_by_employee_id === $employeeId && $request->items->every(fn ($item) => $allowed->contains($item->product_inventory_id))) {
            return $request->items;
        }
        $ownsSource = $request->sourceLines()->whereHas('account', fn (Builder $accounts) => $accounts->where('employee_id', $employeeId))->exists();

        return $request->items->filter(fn ($item) => $allowed->contains($item->product_inventory_id))->map(function ($item) use ($employeeId, $ownsSource) {
            $allowedLines = $item->sourceLines->filter(
                fn (StockRequestSourceLine $line): bool => $line->account?->employee_id === $employeeId
            )->values();
            if ($allowedLines->isEmpty() && $ownsSource) {
                return null;
            }

            $scoped = clone $item;
            $scoped->setAttribute('visible_approved_quantity', (int) ($ownsSource ? $allowedLines : $item->sourceLines)->sum('approved_quantity'));
            $scoped->setAttribute('visible_transferred_quantity', (int) ($ownsSource ? $allowedLines : $item->sourceLines)->sum('transferred_quantity'));
            $scoped->setAttribute('proposed_sources', []);
            // The displayed requested quantity is this employee's source
            // quantity, not the combined amount sought from other holders.
            if ($ownsSource) {
                $scoped->setAttribute('quantity', (int) $allowedLines->sum('proposed_quantity'));
            }
            $scoped->setRelation('sourceLines', $allowedLines);

            return $scoped;
        })->filter()->values();
    }

    /** @return Collection<int, ProductInventory> */
    public function searchInventories(User $actor, string $search): Collection
    {
        $this->inventoryAuthorization->authorize($actor, InventoryPermission::CreateStockRequests);
        $search = SearchQuery::normalize($search);
        if (mb_strlen($search) < 2) {
            return collect();
        }

        $query = ProductInventory::query()->with(['product.brandRelation', 'warehouse']);
        foreach (SearchQuery::tokens($search) as $token) {
            $query->whereHas('product', fn (Builder $product): Builder => SearchQuery::matchModel($product, ['products.sku', 'products.name', 'products.model', 'products.brand'], $token)
                ->orWhereHas('brandRelation', fn (Builder $brand): Builder => SearchQuery::matchModel($brand, ['product_brands.name'], $token)));
        }
        if ($this->responsibilities->requiresScope($actor)) {
            $query->whereIn('id', $this->responsibilities->stockRequestInventoryIds($actor));
        }

        return $query->orderBy('id')->limit(20)->get();
    }

    public function isClosed(StockRequest $request): bool
    {
        return ActivityLog::query()->where('subject_type', $request->getMorphClass())
            ->where('subject_id', $request->id)->where('event', 'stock_request.outstanding_closed')->exists();
    }

    public function canCloseOutstanding(User $actor, StockRequest $request): bool
    {
        return $actor->employee?->status === true && $actor->employee?->role === EmployeeRole::Owner
            && $this->inventoryAuthorization->allows($actor, InventoryPermission::ExecuteStockRequests)
            && $request->status !== StockRequestStatus::Completed && ! $this->isClosed($request);
    }

    /** Close only outstanding work; approvals, executions and stock remain immutable. */
    public function closeOutstanding(StockRequest $request, string $reason, string $operationKey, User $actor): StockRequest
    {
        abort_unless($actor->employee?->status === true && $actor->employee?->role === EmployeeRole::Owner, 403);
        $this->inventoryAuthorization->authorize($actor, InventoryPermission::ExecuteStockRequests);
        Validator::make(['reason' => trim($reason), 'operation_key' => $operationKey], [
            'reason' => ['required', 'string', 'min:5', 'max:2000'], 'operation_key' => ['required', 'uuid'],
        ])->validate();

        return DB::transaction(function () use ($request, $reason, $operationKey, $actor): StockRequest {
            $locked = StockRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($this->isClosed($locked)) {
                return $locked;
            }
            abort_unless($this->canCloseOutstanding($actor, $locked), 403);
            $lines = $locked->sourceLines()->orderBy('id')->lockForUpdate()->get();
            $locked->forceFill(['status' => StockRequestStatus::Rejected, 'order_request_key' => null])->save();
            $this->activity->log('stock_request.outstanding_closed', $actor, $locked, [
                'operation_key' => $operationKey, 'reason' => trim($reason),
                'transferred_quantity_preserved' => (int) $lines->sum('transferred_quantity'),
                'approved_quantity_preserved' => (int) $lines->sum('approved_quantity'),
                'resolution' => 'Successor must submit a new scoped request with fresh source-holder approvals.',
            ]);

            return $locked;
        }, 5);
    }

    public function requesterStillEligible(StockRequest $request): bool
    {
        $request->load('requester.user.employee');
        $user = $request->requester?->user;
        if (! $user instanceof User || $user->employee?->status !== true || $this->isClosed($request)) {
            return false;
        }
        if ($request->order_id !== null && in_array($request->order?->status, [OrderStatus::Cancelled, OrderStatus::Fulfilled], true)) {
            return false;
        }
        if ($request->marketplace_platform_id !== null) {
            if ($request->order_id !== null && ! app(StockRequestOrderService::class)->matches($request, $request->order)) {
                return false;
            }
            if (! $request->marketplace?->status || $request->items()->with('inventory')->get()->contains(fn ($item) => ! app(OrderResponsibilityScopeService::class)->canAccessProduct($user, $item->inventory->product_id, $request->marketplace_platform_id, $item->inventory->warehouse_id))) {
                return false;
            }
            if ($request->order_id === null && Order::query()->where('marketplace_platform_id', $request->marketplace_platform_id)->whereRaw('LOWER(TRIM(external_order_number)) = ?', [mb_strtolower(trim($request->marketplace_order_number))])->exists()) {
                return false;
            }
        }
        $ids = $this->responsibilities->stockRequestInventoryIds($user);

        return $request->items()->exists() && ! $request->items()->whereNotIn('product_inventory_id', $ids)->exists()
            && ($request->order_id === null || app(OrderResponsibilityScopeService::class)->canAccessOrder($user, $request->order));
    }

    public function requesterStillEligibleForExecution(StockRequest $request): bool
    {
        return $this->requesterStillEligible($request)
            && $this->hasCompleteOperationalScope($request->requester->user, $request);
    }

    public function assertRequesterStillEligible(StockRequest $request): void
    {
        if (! $this->requesterStillEligibleForExecution($request)) {
            throw ValidationException::withMessages(['request' => 'The requester no longer has current scope for every requested item. Owner must close/reissue; stock was not moved.']);
        }
    }

    public function requestableInventory(User $actor, int $inventoryId): ?ProductInventory
    {
        $this->inventoryAuthorization->authorize($actor, InventoryPermission::CreateStockRequests);
        $query = ProductInventory::query()->with(['product', 'warehouse'])->whereKey($inventoryId);
        if ($this->responsibilities->requiresScope($actor)) {
            $query->whereIn('id', $this->responsibilities->stockRequestInventoryIds($actor));
        }

        return $query->first();
    }

    /** @return Collection<int, Order> */
    public function searchOrders(User $actor, string $search): Collection
    {
        $search = trim($search);
        if (mb_strlen($search) < 2 || ! $this->orderAuthorization->allows($actor, OrderPermission::View)) {
            return collect();
        }

        return $this->orders->orders($actor)
            ->where('status', OrderStatus::Draft->value)->whereDoesntHave('items.reservations')
            ->where(fn (Builder $query): Builder => $query->where('reference', 'like', "%{$search}%")->orWhere('external_order_number', 'like', "%{$search}%"))
            ->orderByDesc('id')->limit(20)->get();
    }

    public function requestableOrder(User $actor, int $orderId): ?Order
    {
        if (! $this->orderAuthorization->allows($actor, OrderPermission::View)) {
            return null;
        }

        return $this->orders->orders($actor)->find($orderId);
    }

    /** @return array{holders: Collection<int, array{account_id:int,type:string,label:string,available_quantity:int}>, transferable_available:int, system_unassigned:int, system_account_id:?int, requestable_available:int} */
    public function sourceAvailability(User $actor, int $inventoryId, bool $lock = false): array
    {
        $inventory = ProductInventory::query()->findOrFail($inventoryId);
        $this->authorizeRequestInventory($actor, $inventory);

        $query = InventoryAllocationBalance::query()
            ->with(['account.employee', 'account.team'])
            ->where('product_inventory_id', $inventoryId)
            ->whereColumn('allocated_quantity', '>', 'reserved_quantity')
            ->orderBy('account_id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $balances = $query->get();
        $systemBalances = $balances->filter(fn (InventoryAllocationBalance $balance): bool => $balance->account->is_system);
        $system = (int) $systemBalances->sum(fn (InventoryAllocationBalance $balance): int => $balance->availableQuantity());
        $holders = $balances->filter(fn (InventoryAllocationBalance $balance): bool => ! $balance->account->is_system && $balance->account->status)
            ->map(fn (InventoryAllocationBalance $balance): array => [
                'account_id' => $balance->account_id,
                'type' => $balance->account->type,
                'label' => $this->accountLabel($balance->account),
                'available_quantity' => $balance->availableQuantity(),
            ])->values();

        return [
            'holders' => $holders,
            'transferable_available' => (int) $holders->sum('available_quantity'),
            'system_unassigned' => $system,
            'system_account_id' => $systemBalances->first()?->account_id,
            'requestable_available' => (int) $holders->sum('available_quantity') + $system,
        ];
    }

    public function inventoryLabel(User $actor, ProductInventory $inventory): string
    {
        $availability = $this->sourceAvailability($actor, (int) $inventory->id);

        return "{$inventory->product->sku} — {$inventory->product->name} — {$inventory->warehouse->name} · Transferable: {$availability['transferable_available']} · System/Unassigned: {$availability['system_unassigned']}";
    }

    private function authorizeRequestInventory(User $actor, ProductInventory $inventory): void
    {
        $this->inventoryAuthorization->authorize($actor, InventoryPermission::CreateStockRequests);

        if ($this->responsibilities->canAccessInventory($actor, (int) $inventory->id)) {
            $this->inventoryAuthorization->authorize($actor, InventoryPermission::CreateStockRequests, $inventory);

            return;
        }

        if (! $this->responsibilities->canViewWarehouseHolders($actor, (int) $inventory->id)) {
            throw new AuthorizationException;
        }
    }

    private function accountLabel(InventoryAllocationAccount $account): string
    {
        if ($account->employee !== null) {
            return trim("{$account->employee->employee_id} — {$account->employee->name}", ' —');
        }

        return $account->team?->name ?? $account->name;
    }
}
