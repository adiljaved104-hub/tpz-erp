<?php

namespace App\Filament\Pages\Inventory;

use App\DTOs\Inventory\InventoryAdjustmentData;
use App\Enums\InventoryPermission;
use App\Enums\PurchasePermission;
use App\Filament\Pages\InventoryWorkspace;
use App\Filament\Pages\Purchasing\QuickStockPurchase;
use App\Models\InventoryAllocationAccount;
use App\Models\ProductInventory;
use App\Models\PurchaseReceiptItem;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\PurchaseAuthorization;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use App\Services\Inventory\InventoryAdjustmentOptionService;
use App\Services\Inventory\InventoryAdjustmentScopeService;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Inventory\InventoryAllocationBreakdownReadService;
use App\Services\Inventory\InventoryReadService;
use App\Services\Inventory\StockAdjustmentColumnRegistry;
use App\Services\Products\OperationalProductDisplay;
use App\Services\Search\SearchQuery;
use App\Services\UserTimezoneResolver;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;
use Throwable;

abstract class StockAdjustmentGridPage extends Page
{
    use WithPagination;

    protected string $view = 'filament.pages.inventory.stock-adjustments';

    #[Locked]
    public bool $embedded = false;

    public string $search = '';

    public string $brand = '';

    public string $warehouse = '';

    public string $holder = '';

    public string $stockFilter = '';

    public int $perPage = 20;

    public string $historyFrom = '';

    public string $historyTo = '';

    public string $historyType = '';

    public string $historyEmployee = '';

    public string $historyProduct = '';

    public string $sortBy = 'sku';

    public array $visibleColumns = ['brand', 'warehouse', 'saleable', 'damaged', 'reserved', 'holder'];

    public ?int $linkedInventoryId = null;

    public ?int $linkedReceiptItemId = null;

    /** @var array<int, array<string, mixed>> */
    public array $drafts = [];

    /** @var array<int, string> */
    public array $savedRows = [];

    public static function canAccess(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(InventoryAuthorization::class)->allows($actor, InventoryPermission::View);
    }

    public function mount(bool $embedded = false): void
    {
        $this->embedded = $embedded;
        $this->hydrate();
        $this->visibleColumns = app(StockAdjustmentColumnRegistry::class)->resolve(auth()->user());
        if ($this->embedded) {
            return;
        }
        $receiptItemId = (int) request()->query('receipt_item_id', 0);
        if ($receiptItemId < 1) {
            return;
        }
        $receiptItem = PurchaseReceiptItem::query()->with('receipt.purchase')->findOrFail($receiptItemId);
        app(PurchaseAuthorization::class)->authorize(auth()->user(), PurchasePermission::ViewReceipts, $receiptItem->receipt->purchase);
        $inventory = ProductInventory::query()->where('product_id', $receiptItem->product_id)
            ->where('warehouse_id', $receiptItem->receipt->warehouse_id)->firstOrFail();
        abort_unless($this->canAdjustInventory($inventory), 403);
        $this->linkedInventoryId = $inventory->id;
        $this->linkedReceiptItemId = $receiptItem->id;
        $this->drafts[$inventory->id] = ['selected' => true, 'quantity' => 1, 'receipt_item_id' => $receiptItem->id, 'idempotency_key' => (string) Str::uuid()];
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess() && (! $this->embedded || InventoryWorkspace::canAccess()), 403);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedBrand(): void
    {
        $this->resetPage();
    }

    public function updatedWarehouse(): void
    {
        $this->resetPage();
    }

    public function updatedHolder(): void
    {
        $this->resetPage();
    }

    public function updatedStockFilter(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function updatedSortBy(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->brand = '';
        $this->warehouse = '';
        $this->holder = '';
        $this->stockFilter = '';
        $this->sortBy = 'sku';
        $this->resetPage();
    }

    public function applyFilters(): void
    {
        $this->resetPage();
    }

    public function activeFilterCount(): int
    {
        return collect([$this->search, $this->brand, $this->warehouse, $this->holder, $this->stockFilter, $this->sortBy !== 'sku' ? $this->sortBy : ''])
            ->filter(fn (mixed $value): bool => filled($value))->count();
    }

    public function columnVisible(string $column): bool
    {
        // Never hide posting controls, purchase classification or row errors.
        if (in_array($column, ['new_purchase', 'status'], true)) {
            return true;
        }
        // A holder source must remain selectable while any adjustment is drafted.
        if ($column === 'holder' && collect($this->drafts)
            ->contains(fn (array $draft): bool => filled($draft['type'] ?? null))) {
            return true;
        }

        return in_array($column, $this->visibleColumns, true);
    }

    public function visibleColumnCount(): int
    {
        return 7 + count(array_filter(
            ['brand', 'warehouse', 'saleable', 'damaged', 'reserved', 'holder'],
            fn (string $column): bool => $this->columnVisible($column),
        ));
    }

    public function updatedDrafts(mixed $value, string $key): void
    {
        $id = (int) explode('.', $key)[0];
        if ($id > 0 && $key !== "{$id}.selected") {
            $this->drafts[$id]['selected'] = true;
        }
        $this->savedRows[$id] = '';
        $this->resetErrorBag();
    }

    public function toggleColumn(string $column): void
    {
        $registry = app(StockAdjustmentColumnRegistry::class);
        abort_unless(array_key_exists($column, $registry->columns()), 422);
        $this->visibleColumns = in_array($column, $this->visibleColumns, true)
            ? array_values(array_diff($this->visibleColumns, [$column]))
            : [...$this->visibleColumns, $column];
        $registry->save(auth()->user(), $this->visibleColumns);
        $this->visibleColumns = $registry->resolve(auth()->user());
    }

    public function resetColumns(): void
    {
        $registry = app(StockAdjustmentColumnRegistry::class);
        $registry->reset(auth()->user());
        $this->visibleColumns = $registry->defaults();
    }

    public function applyColumns(): void
    {
        app(StockAdjustmentColumnRegistry::class)->save(auth()->user(), $this->visibleColumns);
        $this->visibleColumns = app(StockAdjustmentColumnRegistry::class)->resolve(auth()->user());
    }

    public function resetHistoryFilters(): void
    {
        $this->reset('historyFrom', 'historyTo', 'historyType', 'historyEmployee', 'historyProduct');
    }

    public function updatedVisibleColumns(): void
    {
        app(StockAdjustmentColumnRegistry::class)->save(auth()->user(), $this->visibleColumns);
    }

    public function canAdjust(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(InventoryAuthorization::class)->allows($actor, InventoryPermission::AdjustStock);
    }

    private function canAdjustInventory(ProductInventory $inventory): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(InventoryAdjustmentOptionService::class)->canAdjust($actor, $inventory);
    }

    public function canQuickPurchase(): bool
    {
        return QuickStockPurchase::canAccess();
    }

    public function rows(): LengthAwarePaginator
    {
        abort_unless(static::canAccess(), 403);
        $query = app(InventoryReadService::class)->adjustmentGridInventories(auth()->user())->with([
            ...OperationalProductDisplay::eagerLoads(),
            'product.brandRelation:id,name',
        ]);
        foreach (SearchQuery::tokens($this->search) as $token) {
            $query->where(function (Builder $scope) use ($token): void {
                $scope->whereHas('product', fn (Builder $product): Builder => SearchQuery::matchModel($product, OperationalProductDisplay::SEARCH_COLUMNS, $token))
                    ->orWhereHas('warehouse', fn (Builder $warehouse): Builder => SearchQuery::matchModel($warehouse, ['warehouses.name', 'warehouses.code'], $token));
            });
        }
        if ($this->brand !== '') {
            $query->whereHas('product', fn (Builder $product) => $product->where('brand_id', (int) $this->brand));
        }
        if ($this->warehouse !== '') {
            $query->where('warehouse_id', (int) $this->warehouse);
        }
        if ($this->holder !== '') {
            $query->whereHas('allocationBalances', fn (Builder $balance) => $balance->where('account_id', (int) $this->holder)->where('allocated_quantity', '>', 0));
        }
        match ($this->stockFilter) {
            'saleable' => $query->where('available_quantity', '>', 0),
            'damaged' => $query->where('damaged_quantity', '>', 0),
            'reserved' => $query->where('reserved_quantity', '>', 0),
            'zero' => $query->where('available_quantity', 0),
            default => null,
        };
        if ($this->linkedInventoryId !== null) {
            $query->orderByRaw('CASE WHEN product_inventories.id = ? THEN 0 ELSE 1 END', [$this->linkedInventoryId]);
        }
        switch ($this->sortBy) {
            case 'low_stock':
                $query->orderBy('available_quantity')->orderBy('product_id');
                break;
            case 'highest_stock':
                $query->orderByDesc('available_quantity')->orderBy('product_id');
                break;
            case 'recent':
                $query->orderByDesc('product_inventories.updated_at')->orderByDesc('product_inventories.id');
                break;
            default:
                $query->orderBy('product_id');
        }
        $rows = $query->orderBy('warehouse_id')->paginate(min(50, max(10, $this->perPage)));
        $records = $rows->getCollection();
        // The canonical projection decides custody before any holder prefetch.
        $unrestrictedIds = $records->reject(fn (ProductInventory $row): bool => (bool) $row->adjustment_scope_restricted)->pluck('id');
        $holderIds = app(EmployeeOwnedInventoryReadService::class)
            ->visibleWarehouseStockHolderIds(auth()->user(), $unrestrictedIds)->flip();
        // Scope before eager loading: never fetch holder details for hidden rows.
        $records->filter(fn (ProductInventory $row): bool => $holderIds->has($row->id))
            ->loadMissing(['allocationBalances.account:id,name,status,is_system,employee_id,team_id', 'allocationBalances.account.employee:id,employee_id,name,status', 'allocationBalances.account.team:id,name,status']);
        $records->each(function (ProductInventory $row) use ($holderIds): void {
            $restricted = (bool) $row->adjustment_scope_restricted;
            $row->holder_labels = $holderIds->has($row->id)
                ? $row->allocationBalances
                    ->filter(fn ($balance): bool => $balance->account !== null && ($balance->allocated_quantity > 0 || $balance->reserved_quantity > 0))
                    ->map(fn ($balance): string => app(InventoryAllocationBreakdownReadService::class)->accountLabelForAccount($balance->account, includeEmployeeCode: false).' ('.$balance->allocated_quantity.')')->values()->all()
                : ($restricted ? [auth()->user()->employee->name.' ('.$row->available_quantity.')'] : []);
        });

        return $rows;
    }

    /** @return array{brands: array<int, string>, warehouses: array<int, string>, holders: array<int, string>} */
    public function filterOptions(): array
    {
        $reader = app(EmployeeOwnedInventoryReadService::class);
        $ids = app(InventoryReadService::class)->adjustmentGridInventories(auth()->user())->select('product_inventories.id');
        $holderIds = $ids;

        return [
            'brands' => DB::table('product_brands as b')->join('products as p', 'p.brand_id', '=', 'b.id')
                ->join('product_inventories as pi', 'pi.product_id', '=', 'p.id')->whereIn('pi.id', $ids)->distinct()->orderBy('b.name')->pluck('b.name', 'b.id')->all(),
            'warehouses' => DB::table('warehouses as w')->join('product_inventories as pi', 'pi.warehouse_id', '=', 'w.id')
                ->whereIn('pi.id', $ids)->distinct()->orderBy('w.name')->pluck('w.name', 'w.id')->all(),
            'holders' => InventoryAllocationAccount::query()->with(['employee', 'team'])
                ->when($reader->isEmployeeView(auth()->user()), fn ($query) => $query->where('employee_id', auth()->user()->employee->id))
                ->whereIn('id', DB::table('inventory_allocation_balances')->select('account_id')->whereIn('product_inventory_id', $holderIds)
                    ->where(fn ($query) => $query->where('allocated_quantity', '>', 0)->orWhere('reserved_quantity', '>', 0)))
                ->orderBy('name')->limit(100)->get()->mapWithKeys(fn ($account) => [$account->id => app(InventoryAllocationBreakdownReadService::class)->accountLabelForAccount($account, includeEmployeeCode: false)])->all(),
        ];
    }

    /** @return array<int, string> */
    public function increaseHolderOptions(ProductInventory $inventory): array
    {
        return app(InventoryAdjustmentOptionService::class)->holderOptions(auth()->user(), $inventory, 'saleable_increase');
    }

    public function requiresScopedHolderTarget(ProductInventory $inventory): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(InventoryAdjustmentOptionService::class)->requiresScopedHolderTarget($actor, $inventory);
    }

    public function shouldSelectAdjustmentHolder(ProductInventory $inventory, ?string $type): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(InventoryAdjustmentOptionService::class)->shouldSelectHolder($actor, $inventory, $type);
    }

    /** @return array<int, string> */
    public function stockAdjustmentHolderOptions(ProductInventory $inventory, ?string $type): array
    {
        return app(InventoryAdjustmentOptionService::class)->holderOptions(auth()->user(), $inventory, $type);
    }

    /** @return array<int, string> */
    public function adjustmentHolderOptions(ProductInventory $inventory, ?string $type = null): array
    {
        $actor = auth()->user();

        return $actor instanceof User ? app(InventoryAdjustmentOptionService::class)->holderOptions($actor, $inventory, $type) : [];
    }

    public function rowStatus(ProductInventory $inventory): string
    {
        if (($this->savedRows[$inventory->id] ?? '') !== '') {
            return $this->savedRows[$inventory->id];
        }
        $draft = $this->drafts[$inventory->id] ?? [];
        if (! ($draft['selected'] ?? false) || blank($draft['type'] ?? null) || (int) ($draft['quantity'] ?? 0) < 1) {
            return 'No Change';
        }
        // Blank row status needs no quantity read. Selected rows always refresh
        // the actor's canonical projection; saveAll and the writer reauthorize.
        if (app(InventoryAdjustmentScopeService::class)->restricted(auth()->user(), $inventory)) {
            $inventory = app(InventoryReadService::class)->adjustmentGridInventories(auth()->user())->where('id', $inventory->id)->first();
            if ($inventory === null) {
                return 'Permission Denied';
            }
        }
        if (! $this->canAdjustInventory($inventory)) {
            return 'Permission Denied';
        }
        if ($draft['type'] === 'saleable_increase' && ($draft['is_new_purchase'] ?? null) === 'yes') {
            return 'New Purchase';
        }
        $requiresHolderTarget = $this->shouldSelectAdjustmentHolder($inventory, $draft['type'])
            && ! ($draft['type'] === 'saleable_increase' && ($draft['is_new_purchase'] ?? null) === 'yes');
        if ($requiresHolderTarget && blank($draft['allocation_account_id'] ?? null)) {
            return 'Original Holder Required';
        }
        $quantity = (int) $draft['quantity'];
        if ($draft['type'] === 'restore_damaged' && $quantity > $inventory->damaged_quantity) {
            return 'Insufficient Damaged';
        }
        if (in_array($draft['type'], ['saleable_decrease', 'mark_damaged'], true)) {
            if ($quantity > $inventory->available_quantity) {
                return 'Insufficient Saleable';
            }
            if ($quantity > $inventory->sellableQuantity()) {
                return 'Reserved Stock Involved';
            }
        }
        if (mb_strlen(trim((string) ($draft['reason'] ?? ''))) < 5) {
            return 'Reason Required';
        }

        return 'Ready';
    }

    public function saveAll(): void
    {
        abort_unless($this->canAdjust(), 403);
        $entries = [];
        $purchaseRows = 0;
        foreach ($this->drafts as $inventoryId => $draft) {
            if (! ($draft['selected'] ?? false)) {
                continue;
            }
            if (blank($draft['type'] ?? null) && blank($draft['quantity'] ?? null)) {
                continue;
            }
            $inventory = ProductInventory::query()->findOrFail((int) $inventoryId);
            abort_unless($this->canAdjustInventory($inventory), 403);
            if (($draft['type'] ?? null) === 'saleable_increase' && ($draft['is_new_purchase'] ?? null) === 'yes') {
                abort_unless($this->canQuickPurchase(), 403);
                $purchaseRows++;

                continue;
            }
            $retry = app(InventoryAdjustmentService::class)->hasPostedSubmission(
                auth()->user(), $inventory->id, (string) ($draft['idempotency_key'] ?? ''),
            );
            if (! $retry) {
                $status = $this->rowStatus($inventory);
                if (! in_array($status, ['Ready', 'Reserved Stock Involved'], true)) {
                    throw ValidationException::withMessages(["drafts.{$inventoryId}" => "This row is {$status}. Complete or correct it before saving."]);
                }
            }
            if (($draft['type'] ?? null) === 'saleable_increase' && ! isset($draft['is_new_purchase'])) {
                throw ValidationException::withMessages(["drafts.{$inventoryId}.is_new_purchase" => 'Choose whether this is a new purchase.']);
            }
            $entries[] = ['inventory_id' => (int) $inventoryId, 'data' => new InventoryAdjustmentData(
                (int) $inventoryId, (string) $draft['type'], (int) $draft['quantity'], (string) $draft['reason'],
                (string) ($draft['idempotency_key'] ?? Str::uuid()),
                filled($draft['receipt_item_id'] ?? null) ? (int) $draft['receipt_item_id'] : null,
                filled($draft['allocation_account_id'] ?? null) ? (int) $draft['allocation_account_id'] : null,
                $draft['type'] === 'saleable_increase' ? false : null,
                filled($draft['valuation_unit_cost'] ?? null) ? (string) $draft['valuation_unit_cost'] : null,
            )];
        }
        if ($entries === []) {
            if ($purchaseRows > 0) {
                Notification::make()->info()->title('New Purchase rows were not adjusted')->body('Open Quick Stock Purchase from each marked row.')->send();

                return;
            }
            throw ValidationException::withMessages(['drafts' => 'Select a row, adjustment type, and quantity before saving.']);
        }

        try {
            $posted = app(InventoryAdjustmentService::class)->postBatch(array_column($entries, 'data'), auth()->user());
        } catch (ValidationException $exception) {
            $messages = [];
            foreach ($exception->errors() as $key => $errors) {
                if (preg_match('/^lines\.(\d+)(\..+)?$/', $key, $match)) {
                    $inventoryId = $entries[(int) $match[1]]['inventory_id'];
                    $messages['drafts.'.$inventoryId.($match[2] ?? '')] = $errors;
                    $this->savedRows[$inventoryId] = 'Error';
                } else {
                    $messages[$key] = $errors;
                }
            }
            Notification::make()->danger()->title('Stock adjustments were not posted')->body(collect($messages)->flatten()->first())->send();
            throw ValidationException::withMessages($messages);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title('Stock adjustments were not posted')->body('The batch failed. No stock changes were saved.')->send();
            throw $exception;
        }

        foreach ($entries as $entry) {
            unset($this->drafts[$entry['inventory_id']]);
            $this->savedRows[$entry['inventory_id']] = 'Saved';
        }
        Notification::make()->success()->title(count($posted).' stock adjustment(s) posted')
            ->body(collect($posted)->pluck('reference')->implode(', '))->send();
        if ($purchaseRows > 0) {
            Notification::make()->info()->title("{$purchaseRows} New Purchase row(s) kept")->body('Open Quick Stock Purchase from those rows.')->send();
        }
    }

    public function recentHistory(): Collection
    {
        $ids = app(InventoryReadService::class)->adjustmentGridInventories(auth()->user())->select('product_inventories.id');
        $validDate = static function (string $value): ?string {
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)) {
                return null;
            }

            return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
        };
        $range = app(UserTimezoneResolver::class)->utcDateRange($validDate($this->historyFrom), $validDate($this->historyTo));

        return app(InventoryAdjustmentScopeService::class)->history(auth()->user())->with(['product:id,sku,name', 'warehouse:id,name', 'performedBy:id,name'])
            ->when($range['from'], fn (Builder $query, $from): Builder => $query->where('performed_at', '>=', $from))
            ->when($range['until'], fn (Builder $query, $until): Builder => $query->where('performed_at', '<', $until))
            ->when($this->historyType !== '', fn (Builder $query): Builder => $query->where('type', $this->historyType))
            ->when($this->historyEmployee !== '', fn (Builder $query): Builder => $query->where('performed_by_user_id', (int) $this->historyEmployee))
            ->when($this->historyProduct !== '', fn (Builder $query): Builder => $query->whereHas('product', fn (Builder $product): Builder => $product->where('sku', 'like', '%'.$this->historyProduct.'%')->orWhere('name', 'like', '%'.$this->historyProduct.'%')))
            ->orderByDesc('performed_at')->orderByDesc('id')->limit(25)->get();
    }

    /** @return array<string, mixed> */
    public function historyFilterOptions(): array
    {
        $adjustments = app(InventoryAdjustmentScopeService::class)->history(auth()->user());

        return [
            'types' => (clone $adjustments)->whereNotNull('type')->distinct()->orderBy('type')->pluck('type')->all(),
            'employees' => User::query()->whereIn('id', $adjustments->select('performed_by_user_id'))
                ->orderBy('name')->pluck('name', 'id')->all(),
        ];
    }
}
