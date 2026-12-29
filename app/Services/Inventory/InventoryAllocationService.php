<?php

namespace App\Services\Inventory;

use App\Enums\EmployeeRole;
use App\Enums\InventoryAllocationMode;
use App\Enums\InventoryPermission;
use App\Enums\MarketplaceRemovalSourceStockType;
use App\Exceptions\InventoryInvariantException;
use App\Models\CustomerReturnInspection;
use App\Models\CustomerReturnMarketplaceDisposition;
use App\Models\Employee;
use App\Models\InventoryAdjustment;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationEvent;
use App\Models\InventoryAllocationReservationLine;
use App\Models\InventoryAllocationTransitionLine;
use App\Models\InventoryReservation;
use App\Models\MarketplaceReturnRemovalItem;
use App\Models\OrderFulfillmentItem;
use App\Models\OrderItem;
use App\Models\ProductInventory;
use App\Models\PurchaseReceiptAllocationLine;
use App\Models\PurchaseReceiptItem;
use App\Models\Team;
use App\Models\User;
use App\Models\WarrantyRepair;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Orders\OrderShipmentStockCorrectionService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use App\Services\Responsibilities\WarehouseStockActionScopeService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryAllocationService
{
    public function __construct(
        private readonly InventoryAllocationPolicyService $policy,
        private readonly InventoryAuthorization $authorization,
        private readonly WarehouseStockActionScopeService $warehouseActions,
        private readonly OrderResponsibilityScopeService $orderScope,
    ) {}

    public function canSelectOrderSources(User $actor): bool
    {
        return $this->authorization->allows($actor, InventoryPermission::ConsumeFromAllAllocations);
    }

    /** @return array<int, string> */
    public function orderSourceOptions(int $productId, int $warehouseId, User $actor): array
    {
        $inventory = ProductInventory::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->first();
        if ($inventory === null) {
            return [];
        }

        return InventoryAllocationBalance::query()
            ->with(['account.employee', 'account.team'])
            ->where('product_inventory_id', $inventory->id)
            ->whereRaw('allocated_quantity > reserved_quantity')
            ->orderBy('account_id')
            ->get()
            ->filter(fn (InventoryAllocationBalance $balance): bool => $balance->account?->status === true
                && $this->canConsumeFromAccount($actor, $balance->account, $inventory))
            ->mapWithKeys(fn (InventoryAllocationBalance $balance): array => [
                $balance->account_id => $balance->account->name.' — '.$balance->availableQuantity().' available',
            ])->all();
    }

    /** @param array<int, int> $quantitiesByAccountId */
    public function assertOrderSources(ProductInventory $inventory, array $quantitiesByAccountId, int $required, User $actor, string $errorKey = 'items'): void
    {
        $quantitiesByAccountId = collect($quantitiesByAccountId)
            ->mapWithKeys(fn ($quantity, $accountId): array => [(int) $accountId => (int) $quantity])
            ->filter(fn (int $quantity): bool => $quantity > 0)
            ->all();

        if ($quantitiesByAccountId === [] || array_sum($quantitiesByAccountId) !== $required) {
            throw ValidationException::withMessages([$errorKey => "Stock Source quantities must total exactly {$required}."]);
        }

        foreach ($quantitiesByAccountId as $accountId => $quantity) {
            $account = InventoryAllocationAccount::query()->where('status', true)->find($accountId);
            if ($account === null || ! $this->canConsumeFromAccount($actor, $account, $inventory)) {
                throw ValidationException::withMessages([$errorKey => 'You are not authorized to consume from one of the selected allocation sources. Use Stock Requests for stock controlled by another employee or team.']);
            }
            if ($this->policy->mode() === InventoryAllocationMode::Strict && $account->is_system) {
                throw ValidationException::withMessages([$errorKey => 'System / Unallocated stock cannot be consumed in Strict allocation mode.']);
            }
            $balance = InventoryAllocationBalance::query()
                ->where('account_id', $accountId)
                ->where('product_inventory_id', $inventory->id)
                ->lockForUpdate()
                ->first();
            $available = $balance?->availableQuantity() ?? 0;
            if ($available < $quantity) {
                throw ValidationException::withMessages([$errorKey => "{$account->name} has only {$available} available. Correct the Stock Source split before continuing."]);
            }
        }
    }

    public function canConsumeFromAccount(User $actor, InventoryAllocationAccount $account, ?ProductInventory $inventory = null): bool
    {
        $scope = app(ResponsibilityProductScopeService::class);
        if ($scope->requiresScope($actor) && ($inventory === null || ! $scope->canAccessInventory($actor, $inventory->id))) {
            if ($inventory === null || ! $this->authorization->allows($actor, InventoryPermission::ConsumeFromAllAllocations)
                || ! $this->warehouseActions->allows($actor, $inventory, WarehouseStockActionScopeService::CONSUME_OTHER_EMPLOYEES_STOCK)) {
                return false;
            }
        }
        $account->loadMissing(['employee', 'team']);
        if (! $account->status
            || ($account->employee_id !== null && $account->employee?->status !== true)
            || ($account->team_id !== null && ! (bool) $account->team?->status)) {
            return false;
        }

        if ($account->is_system) {
            return $this->policy->mode() === InventoryAllocationMode::MigrationShadow;
        }

        $employee = $actor->employee;
        $ownsOrSharesTeam = $employee !== null
            && ($account->employee_id === $employee->id
                || ($account->team_id !== null && $account->team_id === $employee->team_id));

        if ($this->authorization->allows($actor, InventoryPermission::ConsumeFromAllAllocations)) {
            if (in_array($employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin], true) || $ownsOrSharesTeam) {
                return true;
            }

            return $inventory !== null
                && $this->warehouseActions->allows($actor, $inventory, WarehouseStockActionScopeService::CONSUME_OTHER_EMPLOYEES_STOCK);
        }

        return $ownsOrSharesTeam;
    }

    public function systemAccount(): InventoryAllocationAccount
    {
        return InventoryAllocationAccount::query()->firstOrCreate(['identity_key' => 'system'], [
            'type' => 'system', 'name' => 'System / Unallocated', 'is_system' => true, 'status' => true,
        ]);
    }

    public function employeeAccount(int $employeeId): InventoryAllocationAccount
    {
        $name = Employee::query()->whereKey($employeeId)->value('name') ?? "Employee #{$employeeId}";

        return InventoryAllocationAccount::query()->firstOrCreate(['identity_key' => "employee:{$employeeId}"], [
            'employee_id' => $employeeId, 'type' => 'employee', 'name' => $name, 'is_system' => false, 'status' => true,
        ]);
    }

    public function teamAccount(int $teamId): InventoryAllocationAccount
    {
        $name = Team::query()->whereKey($teamId)->value('name') ?? "Team #{$teamId}";

        return InventoryAllocationAccount::query()->firstOrCreate(['identity_key' => "team:{$teamId}"], [
            'team_id' => $teamId, 'type' => 'team', 'name' => $name, 'is_system' => false, 'status' => true,
        ]);
    }

    public function recordReceipt(PurchaseReceiptItem $item, ProductInventory $inventory, User $actor, ?int $selectedAccountId): void
    {
        $quantity = $item->accepted_quantity;
        if ($quantity < 1) {
            return;
        }
        [$account, $method] = $this->resolveReceiptAccount($inventory, $selectedAccountId);
        $this->increase($account, $inventory, $quantity, 'grn_allocation', $actor, $item, 'Accepted GRN stock allocation', [
            'allocation_method' => $method,
        ]);
        PurchaseReceiptAllocationLine::query()->create([
            'purchase_receipt_item_id' => $item->id, 'account_id' => $account->id,
            'quantity' => $quantity, 'allocation_method' => $method,
        ]);
    }

    /** @return array{InventoryAllocationAccount, string} */
    public function resolveReceiptAccount(ProductInventory $inventory, ?int $selectedAccountId): array
    {
        return $this->policy->receiptAccount($inventory->loadMissing('product'), $selectedAccountId);
    }

    public function releaseRecordedQcReceiptUnit(
        PurchaseReceiptItem $item,
        ProductInventory $inventory,
        int $accountId,
        string $allocationMethod,
        User $actor,
        Model $source,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Recorded QC allocation release requires an active transaction.');
        }

        $account = InventoryAllocationAccount::query()->findOrFail($accountId);
        $this->increase($account, $inventory, 1, 'renewed_qc_release', $actor, $source, 'Renewed receipt allocation released after successful QC', [
            'allocation_method' => $allocationMethod,
            'purchase_receipt_item_id' => $item->id,
        ]);

        $line = PurchaseReceiptAllocationLine::query()
            ->where('purchase_receipt_item_id', $item->id)
            ->where('account_id', $account->id)
            ->lockForUpdate()
            ->first();

        if ($line === null) {
            PurchaseReceiptAllocationLine::query()->create([
                'purchase_receipt_item_id' => $item->id,
                'account_id' => $account->id,
                'quantity' => 1,
                'allocation_method' => $allocationMethod,
            ]);

            return;
        }

        $line->increment('quantity');
    }

    /** @param array<int, string> $releaseMovementReferences */
    public function applyAdjustment(InventoryAdjustment $adjustment, ProductInventory $inventory, User $actor, array &$releaseMovementReferences): void
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Allocation adjustment requires an active transaction.');
        }

        if ($adjustment->type === 'restore_damaged') {
            $this->restoreDamaged($inventory, -$adjustment->damaged_delta, $adjustment, $actor, $adjustment->allocation_account_id);

            return;
        }

        if ($adjustment->type === 'mark_damaged') {
            if ($adjustment->allocation_account_id !== null) {
                $this->markDamagedFromAccount($inventory, -$adjustment->available_delta, $adjustment, $actor, $adjustment->allocation_account_id);
            } else {
                $this->releaseForAdjustmentIfNeeded($inventory, -$adjustment->available_delta, $adjustment, $actor, $releaseMovementReferences);
                $this->markDamaged($inventory, -$adjustment->available_delta, $adjustment, $actor);
            }

            return;
        }

        if ($adjustment->available_delta > 0) {
            $quantity = $adjustment->available_delta;
            $sources = $adjustment->allocation_account_id === null
                ? ($adjustment->receiptItem?->allocationLines()->with('account')->orderBy('id')->get() ?? collect())
                : collect();
            $sources = $sources->filter(fn ($line): bool => $line->account?->status === true)->values();
            if ($sources->isNotEmpty()) {
                $total = $sources->sum('quantity');
                foreach ($sources as $index => $line) {
                    $take = $index === $sources->count() - 1 ? $quantity : intdiv($adjustment->available_delta * $line->quantity, $total);
                    if ($take > 0) {
                        $this->increase($line->account, $inventory, $take, 'inventory_adjustment_increase', $actor, $adjustment, 'Stock count adjustment to original GRN holder');
                        $quantity -= $take;
                    }
                }

                return;
            }
            $account = InventoryAllocationAccount::query()->where('status', true)->find($adjustment->allocation_account_id);
            if ($account === null || ($adjustment->allocation_account_id === null && ! $this->canConsumeFromAccount($actor, $account, $inventory))) {
                throw new InventoryInvariantException('Select an authorized active allocation holder for this stock increase.');
            }
            $this->increase($account, $inventory, $quantity, 'inventory_adjustment_increase', $actor, $adjustment, 'Stock count adjustment');

            return;
        }

        $remaining = -$adjustment->available_delta;
        if ($adjustment->allocation_account_id !== null) {
            $balance = InventoryAllocationBalance::query()->where('account_id', $adjustment->allocation_account_id)
                ->where('product_inventory_id', $inventory->id)->lockForUpdate()->first();
            if ($balance === null || $balance->availableQuantity() < $remaining) {
                throw new InventoryInvariantException('The selected holder does not have enough unreserved stock for this adjustment.');
            }
            $balance->decrement('allocated_quantity', $remaining);
            $this->event('inventory_adjustment_decrease', $inventory, $remaining, $actor,
                'Stock count adjustment from selected holder', $adjustment, $balance->account, metadata: ['holder_targeted' => true]);

            return;
        }
        $preferredAccountIds = $adjustment->receiptItem?->allocationLines()->orderBy('id')->pluck('account_id')->all() ?? [];
        $balances = InventoryAllocationBalance::query()->with('account')
            ->where('product_inventory_id', $inventory->id)->orderBy('account_id')->lockForUpdate()->get()
            ->filter(fn (InventoryAllocationBalance $balance): bool => $balance->account !== null && $this->canConsumeFromAccount($actor, $balance->account, $inventory))
            ->sortBy(function (InventoryAllocationBalance $balance) use ($preferredAccountIds): int {
                $position = array_search($balance->account_id, $preferredAccountIds, true);

                return ($position === false ? count($preferredAccountIds) : $position) * 1000000 + $balance->account_id;
            });
        foreach ([false, true] as $reservedPass) {
            foreach ($balances as $balance) {
                if ($remaining === 0) {
                    break;
                }
                $take = min($remaining, $reservedPass ? $balance->allocated_quantity : $balance->availableQuantity());
                if ($take < 1) {
                    continue;
                }
                if ($reservedPass && $balance->availableQuantity() < $take) {
                    app(InventoryService::class)->releaseForAdjustment(
                        $inventory, $balance->account, $take - $balance->availableQuantity(),
                        $adjustment, $actor, $releaseMovementReferences,
                    );
                    $balance->refresh();
                }
                $balance->decrement('allocated_quantity', $take);
                $this->event('inventory_adjustment_decrease', $inventory, $take, $actor,
                    'Stock count adjustment', $adjustment, $balance->account);
                $remaining -= $take;
            }
        }
        if ($remaining > 0) {
            throw new InventoryInvariantException('Stock already fulfilled or consumed cannot be removed by an inventory adjustment.');
        }
    }

    /** @param array<int, string> $releaseMovementReferences */
    private function releaseForAdjustmentIfNeeded(ProductInventory $inventory, int $quantity, InventoryAdjustment $adjustment, User $actor, array &$releaseMovementReferences): void
    {
        $needed = max(0, $quantity - $inventory->sellableQuantity());
        if ($needed === 0) {
            return;
        }
        $balances = InventoryAllocationBalance::query()->with('account')
            ->where('product_inventory_id', $inventory->id)->where('reserved_quantity', '>', 0)
            ->orderBy('account_id')->lockForUpdate()->get();
        foreach ($balances as $balance) {
            if ($needed === 0) {
                break;
            }
            if (! $this->canConsumeFromAccount($actor, $balance->account, $inventory)) {
                continue;
            }
            $release = min($needed, $balance->reserved_quantity);
            app(InventoryService::class)->releaseForAdjustment($inventory, $balance->account, $release, $adjustment, $actor, $releaseMovementReferences);
            $needed -= $release;
        }
        if ($needed > 0) {
            throw new InventoryInvariantException('Stock already fulfilled or consumed cannot be removed by an inventory adjustment.');
        }
    }

    public function reconcile(ProductInventory $inventory, InventoryAllocationAccount $target, int $quantity, User $actor, string $reason): void
    {
        DB::transaction(function () use ($inventory, $target, $quantity, $actor, $reason): void {
            $this->reconcileInventory($inventory, $target, $quantity, $actor, $reason, 'quantity');
        }, 5);
    }

    /**
     * @param  array<int, int>  $quantitiesByInventoryId
     */
    public function reconcileMany(array $quantitiesByInventoryId, InventoryAllocationAccount $target, User $actor, string $reason): void
    {
        DB::transaction(function () use ($quantitiesByInventoryId, $target, $actor, $reason): void {
            ksort($quantitiesByInventoryId);

            foreach ($quantitiesByInventoryId as $inventoryId => $quantity) {
                $inventory = ProductInventory::query()
                    ->with(['product:id,sku,name', 'warehouse:id,name'])
                    ->lockForUpdate()
                    ->findOrFail($inventoryId);

                $this->reconcileInventory(
                    $inventory,
                    $target,
                    $quantity,
                    $actor,
                    $reason,
                    "allocationQuantities.{$inventoryId}",
                );
            }
        }, 5);
    }

    private function reconcileInventory(
        ProductInventory $inventory,
        InventoryAllocationAccount $target,
        int $quantity,
        User $actor,
        string $reason,
        string $errorKey,
    ): void {
        $this->authorization->authorize($actor, InventoryPermission::ManageAllocations, $inventory);
        $system = $this->systemAccount();
        $source = $this->balance($system, $inventory, true);
        if ($quantity < 1 || $source->availableQuantity() < $quantity || $target->is_system) {
            $product = $inventory->product;
            $warehouse = $inventory->warehouse;
            $available = $source->availableQuantity();
            $units = $available === 1 ? 'unit' : 'units';
            $label = $product === null
                ? "Inventory #{$inventory->id}"
                : trim("{$product->sku} — {$product->name}".($warehouse === null ? '' : " — {$warehouse->name}"));

            throw ValidationException::withMessages([
                $errorKey => "{$label} — Quantity cannot exceed the {$available} {$units} currently available.",
            ]);
        }
        $destination = $this->balance($target, $inventory, true);
        $source->decrement('allocated_quantity', $quantity);
        $destination->increment('allocated_quantity', $quantity);
        $this->event('reconciliation_transfer', $inventory, $quantity, $actor, $reason, null, $system, $target);
    }

    /** Existing authorized allocation sources only; never manufacture coverage for a manual hold. */
    public function manualAvailable(ProductInventory $inventory, User $actor): int
    {
        return $this->holdBalance($inventory, $actor)?->availableQuantity() ?? 0;
    }

    private function holdBalance(ProductInventory $inventory, User $actor, bool $company = false, bool $lock = false): ?InventoryAllocationBalance
    {
        $query = InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)
            ->orderBy('account_id')->with('account.employee', 'account.team');
        $balances = ($lock ? $query->lockForUpdate() : $query)->get();
        $employee = $actor->employee;
        $own = $company || $employee === null ? null : $balances->first(
            fn (InventoryAllocationBalance $balance): bool => $balance->account->employee_id === $employee->id
                && $balance->allocated_quantity > 0
        );
        if (! $company && $own === null && ! in_array($employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin], true)) {
            return null;
        }
        $balance = $own ?? $balances->first(fn (InventoryAllocationBalance $balance): bool => $balance->account->is_system);

        return $balance && $this->canConsumeFromAccount($actor, $balance->account, $inventory) ? $balance : null;
    }

    public function reserveManual(InventoryReservation $reservation, User $actor, bool $company = false): void
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Stock reservation requires an active transaction.');
        }
        $inventory = ProductInventory::query()->lockForUpdate()->findOrFail($reservation->product_inventory_id);
        $balance = $this->holdBalance($inventory, $actor, $company, true);
        if (! $balance || $balance->availableQuantity() < $reservation->quantity) {
            throw ValidationException::withMessages(['quantity' => 'Insufficient stock in the authorized allocation. Select a stock source or use Stock Request.']);
        }
        $balance->increment('reserved_quantity', $reservation->quantity);
        InventoryAllocationReservationLine::query()->create([
            'inventory_reservation_id' => $reservation->id, 'account_id' => $balance->account_id,
            'quantity' => $reservation->quantity, 'status' => 'reserved',
        ]);
        $this->event('reservation', $inventory, $reservation->quantity, $actor, 'Stock reservation', $reservation, $balance->account);
    }

    public function reserve(InventoryReservation $reservation, OrderItem $item, User $actor): void
    {
        $inventory = ProductInventory::query()->lockForUpdate()->findOrFail($reservation->product_inventory_id);
        $needed = $reservation->quantity;
        foreach ($this->candidateAccounts($item, $actor) as $account) {
            if ($needed === 0) {
                break;
            }
            $balance = $this->balance($account, $inventory, true);
            $take = min($needed, $balance->availableQuantity());
            if ($take < 1) {
                continue;
            }
            $balance->increment('reserved_quantity', $take);
            InventoryAllocationReservationLine::query()->create([
                'inventory_reservation_id' => $reservation->id, 'account_id' => $account->id,
                'quantity' => $take, 'status' => 'reserved',
            ]);
            $this->event($account->is_system ? 'legacy_system_reservation' : 'reservation', $inventory, $take, $actor,
                $account->is_system ? 'Migration/shadow legacy stock reservation' : 'Order allocation reservation', $reservation, $account);
            $needed -= $take;
        }
        if ($needed > 0) {
            throw ValidationException::withMessages(['items' => 'Insufficient explicitly allocated inventory for this Order. Request the required stock through Stock Request.']);
        }
    }

    /** @param array<int, int> $quantitiesByAccountId */
    public function reserveExact(InventoryReservation $reservation, array $quantitiesByAccountId, User $actor, bool $manualOrderSelection = false): void
    {
        $inventory = ProductInventory::query()->lockForUpdate()->findOrFail($reservation->product_inventory_id);
        $quantitiesByAccountId = array_filter($quantitiesByAccountId, fn (int $quantity): bool => $quantity > 0);
        ksort($quantitiesByAccountId);

        if ($manualOrderSelection) {
            $this->assertOrderSources($inventory, $quantitiesByAccountId, $reservation->quantity, $actor, 'items');
        }

        if (array_sum($quantitiesByAccountId) !== $reservation->quantity) {
            throw ValidationException::withMessages(['execution' => 'Approved stock sources do not match the required reservation quantity.']);
        }

        foreach ($quantitiesByAccountId as $accountId => $quantity) {
            $account = InventoryAllocationAccount::query()->where('status', true)->findOrFail($accountId);
            $balance = $this->balance($account, $inventory, true);
            if ($balance->availableQuantity() < $quantity) {
                throw ValidationException::withMessages([
                    'execution' => "{$account->name} now has only {$balance->availableQuantity()} of the {$quantity} approved units available. This request cannot be executed.",
                ]);
            }
            $balance->increment('reserved_quantity', $quantity);
            InventoryAllocationReservationLine::query()->create([
                'inventory_reservation_id' => $reservation->id,
                'account_id' => $account->id,
                'quantity' => $quantity,
                'status' => 'reserved',
            ]);
            $this->event(
                $manualOrderSelection
                    ? ($account->is_system ? 'selected_system_reservation' : 'selected_source_reservation')
                    : ($account->is_system ? 'approved_system_reservation' : 'approved_source_reservation'),
                $inventory,
                $quantity,
                $actor,
                $manualOrderSelection ? 'Order reservation from selected allocation source' : 'Approved Stock Request source reservation',
                $reservation,
                $account,
                null,
                $manualOrderSelection ? ['selection' => 'explicit'] : [],
            );
        }
    }

    public function transferExact(ProductInventory $inventory, InventoryAllocationAccount $source, InventoryAllocationAccount $destination, int $quantity, User $actor, Model $request, string $eventType = 'stock_request_transfer', string $reason = 'Approved permanent Stock Request transfer'): InventoryAllocationEvent
    {
        $lockedInventory = ProductInventory::query()->lockForUpdate()->findOrFail($inventory->id);
        $sourceBalance = $this->balance($source, $lockedInventory, true);
        if ($quantity < 1 || $sourceBalance->availableQuantity() < $quantity) {
            throw ValidationException::withMessages([
                'execution' => "{$source->name} now has only {$sourceBalance->availableQuantity()} of the {$quantity} approved units available. This request cannot be executed.",
            ]);
        }
        if ($source->is($destination)) {
            throw ValidationException::withMessages(['execution' => 'The approved source already belongs to the requester.']);
        }
        $destinationBalance = $this->balance($destination, $lockedInventory, true);
        $sourceBalance->decrement('allocated_quantity', $quantity);
        $destinationBalance->increment('allocated_quantity', $quantity);

        return $this->event($eventType, $lockedInventory, $quantity, $actor,
            $reason, $request, $source, $destination);
    }

    public function release(InventoryReservation $reservation, User $actor, string $reason): void
    {
        InventoryAllocationReservationLine::query()->where('inventory_reservation_id', $reservation->id)
            ->where('status', 'reserved')->orderBy('id')->lockForUpdate()->get()->each(function ($line) use ($reservation, $actor, $reason): void {
                $balance = InventoryAllocationBalance::query()->where('account_id', $line->account_id)
                    ->where('product_inventory_id', $reservation->product_inventory_id)->lockForUpdate()->firstOrFail();
                if ($balance->reserved_quantity < $line->quantity) {
                    throw new InventoryInvariantException('Allocation reserved balance is inconsistent.');
                }
                $balance->decrement('reserved_quantity', $line->quantity);
                $line->forceFill(['status' => 'released'])->save();
                $this->event('reservation_release', $reservation->inventory, $line->quantity, $actor, $reason, $reservation, $balance->account);
            });
    }

    public function releaseReservationAccountQuantity(InventoryReservation $reservation, InventoryAllocationAccount $account, int $quantity, User $actor, InventoryAdjustment $adjustment): void
    {
        $line = InventoryAllocationReservationLine::query()
            ->where('inventory_reservation_id', $reservation->id)
            ->where('account_id', $account->id)
            ->where('status', 'reserved')->lockForUpdate()->firstOrFail();
        $balance = $this->balance($account, $reservation->inventory, true);
        if ($quantity < 1 || $line->quantity < $quantity || $balance->reserved_quantity < $quantity) {
            throw new InventoryInvariantException('Allocation reservation attribution cannot satisfy the adjustment release.');
        }
        $balance->decrement('reserved_quantity', $quantity);
        $line->forceFill([
            'quantity' => $line->quantity - $quantity,
            'status' => $line->quantity === $quantity ? 'released' : 'reserved',
        ])->save();
        $this->event('reservation_decrease', $reservation->inventory, $quantity, $actor,
            'Unfulfilled reservation released for inventory adjustment', $reservation, $account,
            metadata: ['inventory_adjustment_id' => $adjustment->id]);
    }

    /** @param array<int, int>|null $additionalSources */
    public function adjustReservation(InventoryReservation $reservation, OrderItem $item, int $newQuantity, User $actor, ?array $additionalSources = null): void
    {
        $current = (int) InventoryAllocationReservationLine::query()->where('inventory_reservation_id', $reservation->id)->where('status', 'reserved')->sum('quantity');
        $delta = $newQuantity - $current;
        if ($delta === 0) {
            return;
        }
        $inventory = ProductInventory::query()->lockForUpdate()->findOrFail($reservation->product_inventory_id);
        if ($delta > 0) {
            if ($additionalSources !== null) {
                $this->assertOrderSources($inventory, $additionalSources, $delta, $actor, 'items');
                ksort($additionalSources);
                foreach ($additionalSources as $accountId => $take) {
                    $account = InventoryAllocationAccount::query()->findOrFail($accountId);
                    $balance = $this->balance($account, $inventory, true);
                    $balance->increment('reserved_quantity', $take);
                    $line = InventoryAllocationReservationLine::query()->firstOrNew([
                        'inventory_reservation_id' => $reservation->id, 'account_id' => $account->id,
                    ]);
                    $line->quantity = ((int) $line->quantity) + $take;
                    $line->status = 'reserved';
                    $line->save();
                    $this->event('reservation_increase', $inventory, $take, $actor,
                        'Controlled Order amendment from selected allocation source', $reservation, $account, null,
                        ['selection' => 'explicit']);
                }

                return;
            }
            $needed = $delta;
            $existingAccountIds = InventoryAllocationReservationLine::query()
                ->where('inventory_reservation_id', $reservation->id)
                ->where('status', 'reserved')
                ->orderBy('id')
                ->pluck('account_id');
            $existingAccounts = InventoryAllocationAccount::query()
                ->whereIn('id', $existingAccountIds)
                ->get()
                ->sortBy(fn (InventoryAllocationAccount $account): int => (int) $existingAccountIds->search($account->id))
                ->all();
            if (! $this->canSelectOrderSources($actor)) {
                $existingAccounts = collect($existingAccounts)
                    ->filter(fn (InventoryAllocationAccount $account): bool => $account->employee_id === $actor->employee?->id)
                    ->concat($this->candidateAccounts($item, $actor))
                    ->unique('id')->values()->all();
            }
            foreach ($existingAccounts as $account) {
                if ($needed === 0) {
                    break;
                }
                if (! $this->canConsumeFromAccount($actor, $account, $inventory)) {
                    continue;
                }
                $balance = $this->balance($account, $inventory, true);
                $take = min($needed, $balance->availableQuantity());
                if ($take < 1) {
                    continue;
                }
                $balance->increment('reserved_quantity', $take);
                $line = InventoryAllocationReservationLine::query()->firstOrNew([
                    'inventory_reservation_id' => $reservation->id, 'account_id' => $account->id,
                ]);
                $line->quantity = ((int) $line->quantity) + $take;
                $line->status = 'reserved';
                $line->save();
                $this->event('reservation_increase', $inventory, $take, $actor,
                    $account->is_system ? 'Migration/shadow Order amendment from System / Unallocated' : 'Controlled Order amendment',
                    $reservation, $account, metadata: ['selection' => 'automatic', 'legacy_system_source' => $account->is_system]);
                $needed -= $take;
            }
            if ($needed > 0) {
                throw ValidationException::withMessages(['items' => $this->canSelectOrderSources($actor)
                    ? 'The existing allocation source cannot cover this Order increase. Select an explicit additional Stock Source.'
                    : 'Your available allocated stock is insufficient for this Order increase. Request the required stock through Stock Request.']);
            }

            return;
        }
        $release = -$delta;
        $lines = InventoryAllocationReservationLine::query()->where('inventory_reservation_id', $reservation->id)
            ->where('status', 'reserved')->orderByDesc('id')->lockForUpdate()->get();
        foreach ($lines as $line) {
            if ($release === 0) {
                break;
            }
            $amount = min($release, $line->quantity);
            $balance = InventoryAllocationBalance::query()->where('account_id', $line->account_id)
                ->where('product_inventory_id', $inventory->id)->lockForUpdate()->firstOrFail();
            if ($balance->reserved_quantity < $amount) {
                throw new InventoryInvariantException('Allocation reserved balance is lower than the requested release.');
            }
            $balance->decrement('reserved_quantity', $amount);
            $line->forceFill(['quantity' => $line->quantity - $amount, 'status' => $line->quantity === $amount ? 'released' : 'reserved'])->save();
            $this->event('reservation_decrease', $inventory, $amount, $actor, 'Controlled Order amendment', $reservation, $balance->account);
            $release -= $amount;
        }
        if ($release > 0) {
            throw new InventoryInvariantException('Allocation reservation attribution is incomplete.');
        }
    }

    public function fulfill(InventoryReservation $reservation, User $actor): void
    {
        InventoryAllocationReservationLine::query()->where('inventory_reservation_id', $reservation->id)
            ->where('status', 'reserved')->orderBy('id')->lockForUpdate()->get()->each(function ($line) use ($reservation, $actor): void {
                $balance = InventoryAllocationBalance::query()->where('account_id', $line->account_id)
                    ->where('product_inventory_id', $reservation->product_inventory_id)->lockForUpdate()->firstOrFail();
                if ($balance->allocated_quantity < $line->quantity || $balance->reserved_quantity < $line->quantity) {
                    throw new InventoryInvariantException('Allocation balance cannot satisfy fulfilment.');
                }
                $balance->forceFill([
                    'allocated_quantity' => $balance->allocated_quantity - $line->quantity,
                    'reserved_quantity' => $balance->reserved_quantity - $line->quantity,
                ])->save();
                $line->forceFill(['status' => 'fulfilled'])->save();
                $this->event('fulfilment_consumption', $reservation->inventory, $line->quantity, $actor, 'Order fulfilment consumed allocated stock', $reservation, $balance->account);
            });
    }

    public function consumeDirect(OrderItem $item, ProductInventory $inventory, User $actor): void
    {
        $this->consumeDirectQuantity($item, $inventory, $item->ordered_quantity, $actor);
    }

    public function consumeDirectQuantity(OrderItem $item, ProductInventory $inventory, int $quantity, User $actor): void
    {
        $needed = $quantity;
        foreach ($this->candidateAccounts($item, $actor) as $account) {
            if ($needed === 0) {
                break;
            }
            $balance = $this->balance($account, $inventory, true);
            $take = min($needed, $balance->availableQuantity());
            if ($take < 1) {
                continue;
            }
            $balance->decrement('allocated_quantity', $take);
            $this->event($account->is_system ? 'legacy_system_consumption' : 'direct_fulfilment_consumption', $inventory, $take, $actor,
                $account->is_system ? 'Migration/shadow direct shipment from legacy stock' : 'Direct Order fulfilment', $item, $account);
            $needed -= $take;
        }
        if ($needed > 0) {
            throw ValidationException::withMessages(['items' => 'Insufficient explicitly allocated inventory for this shipment. Request the required stock through Stock Request.']);
        }
    }

    /** @param array<int, int> $quantitiesByAccountId */
    public function consumeDirectExact(OrderItem $item, ProductInventory $inventory, int $quantity, array $quantitiesByAccountId, User $actor): void
    {
        $this->assertOrderSources($inventory, $quantitiesByAccountId, $quantity, $actor);
        ksort($quantitiesByAccountId);
        foreach ($quantitiesByAccountId as $accountId => $amount) {
            $account = InventoryAllocationAccount::query()->findOrFail($accountId);
            $balance = $this->balance($account, $inventory, true);
            $balance->decrement('allocated_quantity', $amount);
            $this->event('direct_fulfilment_consumption', $inventory, $amount, $actor,
                'Direct Order fulfilment from selected allocation source', $item, $account, null,
                ['selection' => 'explicit']);
        }
    }

    public function ensureShadowCoverage(ProductInventory $inventory, User $actor): void
    {
        DB::transaction(function () use ($inventory, $actor): void {
            $locked = ProductInventory::query()->lockForUpdate()->findOrFail($inventory->id);
            $balances = InventoryAllocationBalance::query()->where('product_inventory_id', $locked->id)->orderBy('id')->lockForUpdate()->get();
            $missing = $locked->available_quantity - (int) $balances->sum('allocated_quantity');
            if ($missing <= 0 || $this->policy->mode() === InventoryAllocationMode::Strict) {
                return;
            }
            $this->increase($this->systemAccount(), $locked, $missing, 'shadow_reconciliation', $actor, $locked,
                'Migration/shadow physical stock reconciliation');
        }, 5);
    }

    public function recordOpeningStock(Model $source, ProductInventory $inventory, int $quantity, User $actor, ?int $selectedAccountId): void
    {
        if ($quantity < 1) {
            return;
        }
        $account = $selectedAccountId === null ? null : InventoryAllocationAccount::query()->where('status', true)->findOrFail($selectedAccountId);
        if ($this->policy->mode() === InventoryAllocationMode::Strict && ($account === null || $account->is_system)) {
            throw ValidationException::withMessages(['allocation_account_id' => 'Strict allocation requires an active Employee or Team account for available Opening Stock.']);
        }
        $account ??= $this->systemAccount();
        $this->increase($account, $inventory, $quantity, 'opening_stock_allocation', $actor, $source, 'Opening Stock allocation');
    }

    public function markDamaged(ProductInventory $inventory, int $quantity, Model $source, User $actor): void
    {
        $this->moveToHold('damaged', $source, $inventory, $quantity, $actor, 'damaged_allocation_hold');
    }

    /**
     * Marketplace sellable removals leave the original fulfilment location.
     * Physical stock and its unreserved holder allocation must leave together
     * in the same transaction; incoming transfers then restore only the
     * physically received allocation without duplicating stale holdings.
     */
    public function dispatchMarketplaceSellableRemoval(ProductInventory $inventory, int $quantity, MarketplaceReturnRemovalItem $source, User $actor): void
    {
        if (DB::transactionLevel() === 0 || $quantity < 1) {
            throw new InventoryInvariantException('Marketplace sellable allocation removal requires an active transaction and positive quantity.');
        }

        $totalAllocated = (int) InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)->sum('allocated_quantity');
        // MarketplaceReturnService already applied the physical movement.
        // If its source ledger was over-allocated before dispatch, fail closed.
        if ($totalAllocated > $inventory->available_quantity + $quantity) {
            throw new InventoryInvariantException('Marketplace source allocation already exceeds its pre-dispatch physical stock.');
        }

        $remaining = $quantity;
        $balances = InventoryAllocationBalance::query()
            ->with('account')
            ->where('product_inventory_id', $inventory->id)
            ->whereRaw('allocated_quantity > reserved_quantity')
            ->orderBy('id')->lockForUpdate()->get();

        foreach ($balances as $balance) {
            if ($remaining === 0) {
                break;
            }

            $amount = min($remaining, $balance->availableQuantity());
            if ($amount < 1) {
                continue;
            }

            $balance->decrement('allocated_quantity', $amount);
            $this->event(
                'marketplace_sellable_removal_dispatch',
                $inventory,
                $amount,
                $actor,
                'Marketplace sellable stock dispatched for return to company; source allocation removed',
                $source,
                $balance->account,
            );
            $remaining -= $amount;
        }

        if ($remaining > 0) {
            throw new InventoryInvariantException('Marketplace sellable removal exceeds unreserved allocation available at source.');
        }

        $totalAfter = (int) InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)->sum('allocated_quantity');
        if ($totalAfter > $inventory->available_quantity) {
            throw new InventoryInvariantException('Marketplace remaining allocation exceeds physical stock after removal.');
        }
    }

    public function reconcileMarketplaceLoss(ProductInventory $inventory, int $quantity, Model $source, User $actor): void
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Marketplace loss reconciliation requires an active transaction.');
        }
        $remaining = $quantity;
        $balances = InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)->whereRaw('allocated_quantity > reserved_quantity')->orderBy('id')->lockForUpdate()->get();
        foreach ($balances as $balance) {
            if ($remaining < 1) {
                break;
            }
            $amount = min($remaining, $balance->availableQuantity());
            if ($amount < 1) {
                continue;
            }
            $balance->decrement('allocated_quantity', $amount);
            $this->event('marketplace_loss_reconciliation', $inventory, $amount, $actor, 'Post-receipt marketplace loss removed from allocation', $source, $balance->account);
            $remaining -= $amount;
        }
        if ($remaining > 0) {
            throw new InventoryInvariantException('Marketplace loss exceeds unreserved allocation capacity.');
        }
    }

    private function markDamagedFromAccount(ProductInventory $inventory, int $quantity, Model $source, User $actor, int $accountId): void
    {
        $balance = InventoryAllocationBalance::query()->where('account_id', $accountId)
            ->where('product_inventory_id', $inventory->id)->lockForUpdate()->first();
        if ($balance === null || $balance->availableQuantity() < $quantity) {
            throw new InventoryInvariantException('The selected holder does not have enough unreserved stock to mark damaged.');
        }

        $balance->decrement('allocated_quantity', $quantity);
        InventoryAllocationTransitionLine::query()->create([
            'context_type' => 'damaged', 'context_id' => $source->getKey(), 'account_id' => $accountId,
            'source_product_inventory_id' => $inventory->id, 'quantity' => $quantity,
            'remaining_quantity' => $quantity, 'status' => 'held',
        ]);
        $this->event('damaged_allocation_hold', $inventory, $quantity, $actor,
            'Sellable allocation held while stock is damaged from selected holder', $source, $balance->account,
            metadata: ['holder_targeted' => true]);
    }

    public function restoreDamaged(ProductInventory $inventory, int $quantity, Model $source, User $actor, ?int $accountId = null): void
    {
        $remaining = $quantity;
        $lines = InventoryAllocationTransitionLine::query()->where('context_type', 'damaged')
            ->where('source_product_inventory_id', $inventory->id)->where('remaining_quantity', '>', 0)
            ->when($accountId !== null, fn ($query) => $query->where('account_id', $accountId))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($lines as $line) {
            if ($remaining === 0) {
                break;
            }
            $amount = min($remaining, $line->remaining_quantity);
            $account = InventoryAllocationAccount::query()->findOrFail($line->account_id);
            $this->increase($account, $inventory, $amount, 'damaged_allocation_restore', $actor, $source, 'Restored damaged stock to original allocation holder');
            $line->forceFill(['remaining_quantity' => $line->remaining_quantity - $amount, 'status' => $line->remaining_quantity === $amount ? 'restored' : 'held'])->save();
            $remaining -= $amount;
        }
        if ($remaining > 0 && $accountId === null) {
            if ($this->policy->mode() === InventoryAllocationMode::MigrationShadow) {
                $this->increase($this->systemAccount(), $inventory, $remaining, 'damaged_restore_unknown_system', $actor, $source, 'Restored legacy damaged stock with unknown allocation owner');
            } else {
                $this->event('damaged_restore_unallocated_strict', $inventory, $remaining, $actor, 'Restored damaged stock requires Owner/Admin reconciliation', $source);
            }
        }
        if ($remaining > 0) {
            throw new InventoryInvariantException('The selected holder does not have enough damaged stock available to restore.');
        }
    }

    /**
     * Move the damaged unit's known allocation holder to its condition SKU.
     * Unknown/legacy holders require an explicit management decision; never infer one from the repair assignee.
     */
    public function classifyRepairedStock(WarrantyRepair $repair, ProductInventory $source, ProductInventory $destination, User $actor, ?int $selectedAccountId, string $reference): string
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Repair allocation conversion requires an active transaction.');
        }

        $lines = $repair->damaged_stock_event_id === null ? collect() : InventoryAllocationTransitionLine::query()
            ->where('context_type', 'damaged')
            ->where('context_id', $repair->damaged_stock_event_id)
            ->where('source_product_inventory_id', $source->id)
            ->where('remaining_quantity', '>', 0)
            ->with('account')->orderBy('id')->lockForUpdate()->get();
        $known = (int) $lines->sum('remaining_quantity');
        $account = $selectedAccountId === null ? null : InventoryAllocationAccount::query()->where('status', true)->findOrFail($selectedAccountId);
        if ($account?->is_system) {
            throw ValidationException::withMessages(['allocation_account_id' => 'Choose an active employee or team allocation account.']);
        }
        if ($account !== null) {
            $holders = $account->employee_id !== null
                ? Employee::query()->whereKey($account->employee_id)->where('status', true)->whereNotNull('user_id')->get()
                : Employee::query()->where('team_id', $account->team_id)->where('status', true)->whereNotNull('user_id')->get();
            if ($holders->isEmpty() || $holders->contains(function (Employee $employee) use ($destination, $repair): bool {
                $user = $employee->user;

                return ! in_array($employee->role, [EmployeeRole::Owner, EmployeeRole::Admin], true)
                    && ! $this->orderScope->hasMatchingActiveResponsibility($user, $destination->product_id,
                        $repair->marketplace_platform_id, $destination->warehouse_id);
            })) {
                throw ValidationException::withMessages(['allocation_account_id' => 'The chosen holder has no active responsibility for the destination SKU and warehouse. Reconcile responsibility first.']);
            }
        }
        if ($source->product_id !== $destination->product_id && $account === null) {
            throw ValidationException::withMessages(['allocation_account_id' => 'A condition-specific SKU needs an explicit allocation-holder decision. Choose an authorized employee or team.']);
        }
        if ($account === null && ($known < $repair->quantity || $lines->contains(fn ($line): bool => ! $line->account?->status || $line->account->is_system))) {
            throw ValidationException::withMessages(['allocation_account_id' => 'The original stock holder cannot be verified. Select an active employee or team allocation account for this conversion.']);
        }

        $remaining = $repair->quantity;
        foreach ($lines as $line) {
            if ($remaining === 0) {
                break;
            }
            $amount = min($remaining, $line->remaining_quantity);
            $holder = $account ?? $line->account;
            $this->increase($holder, $destination, $amount, 'repair_classification_allocation', $actor, $repair,
                'Damaged repair stock classified into condition-specific SKU', ['classification_reference' => $reference]);
            $line->forceFill([
                'remaining_quantity' => $line->remaining_quantity - $amount,
                'destination_product_inventory_id' => $destination->id,
                'status' => $line->remaining_quantity === $amount ? 'classified' : 'held',
            ])->save();
            $remaining -= $amount;
        }
        if ($remaining > 0) {
            // Legacy damage has no original allocation trail. The selected holder is an explicit approval.
            $this->increase($account, $destination, $remaining, 'repair_classification_allocation', $actor, $repair,
                'Repaired legacy stock assigned by management', ['classification_reference' => $reference, 'holder_selection' => 'explicit']);
        }

        return $account === null ? 'original_holders' : 'management_selected';
    }

    public function dispatchTransfer(Model $item, ProductInventory $inventory, int $quantity, User $actor, ?array $sources = null): void
    {
        if ($sources !== null && array_sum($sources) !== $quantity) {
            throw new InventoryInvariantException('Transfer sources must match the shipment quantity.');
        }
        $this->moveToHold('transfer', $item, $inventory, $quantity, $actor, 'warehouse_transfer_dispatch', $sources);
    }

    public function completeTransfer(Model $item, ProductInventory $destination, User $actor, bool $returned, ?int $quantity = null): void
    {
        // Receive only the quantity physically posted by this transaction. A
        // partial receipt must retain the unreceived portion in the in-transit
        // allocation ledger for the next receipt, rather than restoring it now.
        $lines = InventoryAllocationTransitionLine::query()->where('context_type', 'transfer')->where('context_id', $item->getKey())
            ->where('remaining_quantity', '>', 0)->orderBy('id')->lockForUpdate()->get();

        // Preserve the pre-existing behavior for historical transfers without
        // allocation provenance. Do not invent an owner for legacy stock.
        if ($lines->isEmpty()) {
            return;
        }

        $held = (int) $lines->sum('remaining_quantity');
        $remaining = $quantity ?? $held;
        if ($remaining < 1 || $remaining > $held) {
            throw new InventoryInvariantException('Received transfer allocation exceeds the outstanding in-transit allocation.');
        }

        foreach ($lines as $line) {
            if ($remaining === 0) {
                break;
            }

            $amount = min($remaining, (int) $line->remaining_quantity);
            $account = InventoryAllocationAccount::query()->findOrFail($line->account_id);
            $this->increase($account, $destination, $amount, $returned ? 'warehouse_transfer_return' : 'warehouse_transfer_receipt', $actor, $item, $returned ? 'Transferred stock returned to source holder' : 'Transferred stock received for original holder');
            $unreceived = (int) $line->remaining_quantity - $amount;
            $line->forceFill([
                'destination_product_inventory_id' => $destination->id,
                'remaining_quantity' => $unreceived,
                'status' => $unreceived === 0 ? ($returned ? 'returned' : 'received') : 'dispatched',
            ])->save();
            $remaining -= $amount;
        }
    }

    public function restoreMarketplaceReturn(MarketplaceReturnRemovalItem $item, ProductInventory $inventory, CustomerReturnInspection $inspection, User $actor): void
    {
        if ($item->returnItem !== null && $item->source_stock_type === MarketplaceRemovalSourceStockType::NonSellable) {
            $this->restoreCustomerReturn($item->returnItem, $inventory, $inspection->quantity, $inspection, $actor, marketplace: true);

            return;
        }
        // Only a recorded removal from a single holder identifies the owner of a partial QC result.
        $sources = InventoryAllocationEvent::query()
            ->where('event_type', 'marketplace_sellable_removal_dispatch')
            ->where('source_type', $item->getMorphClass())->where('source_id', $item->id)
            ->where('product_inventory_id', $item->source_product_inventory_id)
            ->get(['from_account_id', 'quantity']);
        $holders = $sources->pluck('from_account_id')->unique();
        $singleSource = $holders->count() === 1 && $holders->first() !== null;
        $complete = (int) $sources->sum('quantity') === $item->dispatched_quantity;
        $account = $singleSource && $complete
            ? InventoryAllocationAccount::query()->findOrFail($holders->first())
            : $this->systemAccount();
        $this->increase($account, $inventory, $inspection->quantity, 'marketplace_return_restore', $actor,
            $inspection, 'Sellable marketplace return after QC', ['removal_item_id' => $item->id]);
    }

    public function restoreCustomerReturn(Model $returnItem, ProductInventory $inventory, int $quantity, Model $source, User $actor, bool $marketplace = false): void
    {
        $remaining = $quantity;
        $sourceInventoryId = $inventory->id;
        $fulfilled = OrderFulfillmentItem::query()->with('fulfillment.order')->find($returnItem->order_fulfillment_item_id);
        if ($marketplace && $fulfilled !== null) {
            $sourceInventoryId = $fulfilled->product_inventory_id;
        } elseif ($fulfilled !== null
            && app(OrderShipmentStockCorrectionService::class)->correctedWarehouseId($fulfilled->fulfillment->order) === $inventory->warehouse_id) {
            // A routine correction preserves each proven allocation account at the new warehouse.
            $sourceInventoryId = $fulfilled->product_inventory_id;
        }
        $reservationIds = InventoryReservation::query()->where('order_item_id', $returnItem->order_item_id)->pluck('id');
        $sources = InventoryAllocationEvent::query()
            ->where('product_inventory_id', $sourceInventoryId)
            ->where(function ($query) use ($reservationIds, $returnItem): void {
                $query->where(function ($reserved) use ($reservationIds): void {
                    $reserved->where('event_type', 'fulfilment_consumption')
                        ->where('source_type', (new InventoryReservation)->getMorphClass())
                        ->whereIn('source_id', $reservationIds);
                })->orWhere(function ($direct) use ($returnItem): void {
                    $direct->whereIn('event_type', ['direct_fulfilment_consumption', 'legacy_system_consumption'])
                        ->where('source_type', (new OrderItem)->getMorphClass())
                        ->where('source_id', $returnItem->order_item_id);
                });
            })
            ->orderBy('id')->get();
        if ($marketplace && ($fulfilled === null || $sources->pluck('from_account_id')->unique()->count() !== 1
            || (int) $sources->sum('quantity') !== (int) $fulfilled->quantity)) {
            $sources = collect();
        }
        foreach ($sources->groupBy('from_account_id') as $accountId => $events) {
            if ($remaining === 0) {
                break;
            }
            if (! $accountId) {
                continue;
            }
            $already = (int) InventoryAllocationTransitionLine::query()->whereIn('context_type', ['return', 'marketplace_return'])->where('order_item_id', $returnItem->order_item_id)->where('account_id', $accountId)->sum('quantity');
            $amount = min($remaining, max(0, $events->sum('quantity') - $already));
            if ($amount < 1) {
                continue;
            }
            $account = InventoryAllocationAccount::query()->findOrFail($accountId);
            $this->increase($account, $inventory, $amount, 'customer_return_restore', $actor, $source, 'Customer return restored original allocation holder');
            InventoryAllocationTransitionLine::query()->create(['context_type' => $marketplace && $source instanceof CustomerReturnMarketplaceDisposition ? 'marketplace_return' : 'return', 'context_id' => $source->getKey(), 'account_id' => $account->id, 'source_product_inventory_id' => $inventory->id, 'order_item_id' => $returnItem->order_item_id, 'quantity' => $amount, 'remaining_quantity' => 0, 'status' => 'restored']);
            $remaining -= $amount;
        }
        if ($remaining > 0) {
            if ($marketplace || $this->policy->mode() === InventoryAllocationMode::MigrationShadow) {
                $this->increase($this->systemAccount(), $inventory, $remaining, 'customer_return_unknown_system', $actor, $source, 'Customer return source allocation could not be proven');
            } else {
                $this->event('customer_return_unallocated_strict', $inventory, $remaining, $actor, 'Customer return requires Owner/Admin reconciliation', $source);
            }
        }
    }

    public function employeeMetrics(int $employeeId, Collection $inventoryIds): Collection
    {
        $accountIds = InventoryAllocationAccount::query()->where('employee_id', $employeeId)
            ->orWhereIn('team_id', fn ($query) => $query->select('team_id')->from('employees')->where('id', $employeeId))->pluck('id');

        return InventoryAllocationBalance::query()->join('inventory_allocation_accounts as allocation_accounts', 'allocation_accounts.id', '=', 'inventory_allocation_balances.account_id')
            ->whereIn('product_inventory_id', $inventoryIds)
            ->selectRaw('product_inventory_id')
            ->selectRaw('SUM(CASE WHEN inventory_allocation_balances.account_id IN ('.($accountIds->isEmpty() ? '0' : $accountIds->implode(',')).') THEN allocated_quantity ELSE 0 END) allocated')
            ->selectRaw('SUM(CASE WHEN inventory_allocation_balances.account_id IN ('.($accountIds->isEmpty() ? '0' : $accountIds->implode(',')).') THEN reserved_quantity ELSE 0 END) reserved')
            ->selectRaw('SUM(CASE WHEN allocation_accounts.is_system = 0 AND inventory_allocation_balances.account_id NOT IN ('.($accountIds->isEmpty() ? '0' : $accountIds->implode(',')).') THEN allocated_quantity - reserved_quantity ELSE 0 END) other_allocated')
            ->selectRaw('SUM(CASE WHEN allocation_accounts.is_system = 1 THEN allocated_quantity - reserved_quantity ELSE 0 END) system_unallocated')
            ->selectRaw('SUM(allocated_quantity) ledger_allocated')
            ->groupBy('product_inventory_id')->get()->keyBy('product_inventory_id');
    }

    /** Resolve only the normal own/team/shadow sources, never unrelated holders. */
    public function plannedOrderSources(OrderItem $item, ProductInventory $inventory, User $actor, array $alreadyPlanned = []): array
    {
        $remaining = $item->ordered_quantity;
        $sources = [];
        foreach ($this->candidateAccounts($item, $actor) as $account) {
            if (! $this->canConsumeFromAccount($actor, $account, $inventory)) {
                continue;
            }
            $balance = $this->balance($account, $inventory, true);
            $take = min($remaining, max(0, $balance->availableQuantity() - ($alreadyPlanned[$account->id] ?? 0)));
            if ($take > 0) {
                $sources[$account->id] = $take;
                $remaining -= $take;
            }
            if ($remaining === 0) {
                return $sources;
            }
        }
        throw ValidationException::withMessages(['items' => 'Insufficient authorized allocated inventory. Select an authorized stock source or use Stock Request.']);
    }

    private function candidateAccounts(OrderItem $item, User $actor): array
    {
        $employeeId = $actor->employee?->id;
        $accounts = [];
        if ($employeeId !== null) {
            $employee = Employee::query()->find($employeeId);
            $accounts[] = $this->employeeAccount($employeeId);
            if ($employee?->team_id !== null) {
                $accounts[] = $this->teamAccount($employee->team_id);
            }
        }
        $system = $this->systemAccount();
        $canUseSystem = $this->policy->mode() === InventoryAllocationMode::MigrationShadow;
        if ($canUseSystem) {
            $accounts[] = $system;
        }

        return collect($accounts)->unique('id')->values()->all();
    }

    private function increase(InventoryAllocationAccount $account, ProductInventory $inventory, int $quantity, string $type, ?User $actor, Model $source, string $reason, array $metadata = []): void
    {
        if (DB::transactionLevel() === 0) {
            throw new InventoryInvariantException('Allocation mutation requires an active transaction.');
        }
        $balance = $this->balance($account, $inventory, true);
        $balance->increment('allocated_quantity', $quantity);
        $total = (int) InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)->sum('allocated_quantity');
        if ($total > $inventory->available_quantity) {
            throw new InventoryInvariantException('Allocation cannot exceed physical available inventory.');
        }
        $this->event($type, $inventory, $quantity, $actor, $reason, $source, null, $account, $metadata);
    }

    private function moveToHold(string $context, Model $source, ProductInventory $inventory, int $quantity, User $actor, string $eventType, ?array $sources = null): void
    {
        $remaining = $quantity;
        $balances = InventoryAllocationBalance::query()->where('product_inventory_id', $inventory->id)
            ->whereRaw('allocated_quantity > reserved_quantity')->orderBy('id')->lockForUpdate()->get();
        foreach ($balances as $balance) {
            if ($remaining === 0) {
                break;
            }
            if ($source instanceof InventoryAdjustment && ! $this->canConsumeFromAccount($actor, $balance->account, $inventory)) {
                continue;
            }
            $limit = $sources === null ? $remaining : ($sources[$balance->account_id] ?? 0);
            $amount = min($remaining, $balance->availableQuantity(), $limit);
            if ($amount < 1) {
                continue;
            }
            $balance->decrement('allocated_quantity', $amount);

            // One unique transfer/holder/source row represents cumulative
            // dispatches. A second partial shipment must add its held units
            // to that row, not insert a duplicate under the existing unique
            // index. The immutable allocation events still record each move.
            $transition = $context === 'transfer'
                ? InventoryAllocationTransitionLine::query()
                    ->where('context_type', 'transfer')
                    ->where('context_id', $source->getKey())
                    ->where('account_id', $balance->account_id)
                    ->where('source_product_inventory_id', $inventory->id)
                    ->lockForUpdate()
                    ->first()
                : null;
            if ($transition !== null) {
                $transition->forceFill([
                    'quantity' => (int) $transition->quantity + $amount,
                    'remaining_quantity' => (int) $transition->remaining_quantity + $amount,
                    'status' => 'dispatched',
                ])->save();
            } else {
                InventoryAllocationTransitionLine::query()->create(['context_type' => $context, 'context_id' => $source->getKey(), 'account_id' => $balance->account_id, 'source_product_inventory_id' => $inventory->id, 'quantity' => $amount, 'remaining_quantity' => $amount, 'status' => $context === 'damaged' ? 'held' : 'dispatched']);
            }
            $this->event($eventType, $inventory, $amount, $actor, $context === 'damaged' ? 'Sellable allocation held while stock is damaged' : 'Allocation dispatched with physical warehouse transfer', $source, $balance->account);
            $remaining -= $amount;
        }
        if ($remaining > 0) {
            throw new InventoryInvariantException('Allocated sellable stock cannot satisfy the physical stock transition.');
        }
    }

    private function balance(InventoryAllocationAccount $account, ProductInventory $inventory, bool $lock): InventoryAllocationBalance
    {
        InventoryAllocationBalance::query()->firstOrCreate(['account_id' => $account->id, 'product_inventory_id' => $inventory->id]);
        $query = InventoryAllocationBalance::query()->where('account_id', $account->id)->where('product_inventory_id', $inventory->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function event(string $type, ProductInventory $inventory, int $quantity, ?User $actor, string $reason, ?Model $source = null, ?InventoryAllocationAccount $from = null, ?InventoryAllocationAccount $to = null, array $metadata = []): InventoryAllocationEvent
    {
        return InventoryAllocationEvent::query()->create([
            'event_key' => (string) Str::uuid(), 'event_type' => $type, 'product_inventory_id' => $inventory->id,
            'from_account_id' => $from?->id, 'to_account_id' => $to?->id, 'quantity' => $quantity,
            'source_type' => $source?->getMorphClass(), 'source_id' => $source?->getKey(),
            'order_id' => $source instanceof InventoryReservation ? $source->orderItem?->order_id : ($source instanceof OrderItem ? $source->order_id : null),
            'purchase_receipt_id' => $source instanceof PurchaseReceiptItem
                ? $source->purchase_receipt_id
                : ($source instanceof InventoryAdjustment ? $source->purchase_receipt_id : null),
            'performed_by_user_id' => $actor?->id, 'reason' => $reason, 'metadata' => $metadata ?: null, 'created_at' => now(),
        ]);
    }
}
