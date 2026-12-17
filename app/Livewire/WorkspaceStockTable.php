<?php

namespace App\Livewire;

use App\DTOs\Inventory\ReserveInventoryData;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\OrderPermission;
use App\Enums\WebSalesPermission;
use App\Exceptions\InsufficientInventoryException;
use App\Filament\Resources\ResponsibilityAssignments\ResponsibilityAssignmentResource;
use App\Filament\Tables\Columns\PurchaseCostHistoryColumn;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryAllocationEvent;
use App\Models\InventoryAllocationTransitionLine;
use App\Models\InventoryReservation;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\WebSalesAuthorization;
use App\Services\BusinessTimezone;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use App\Services\Inventory\InventoryAllocationBreakdownReadService;
use App\Services\Inventory\ManualStockReservationService;
use App\Services\Orders\OrderReadService;
use App\Services\Orders\WebSalesReadService;
use App\Services\Products\OperationalProductDisplay;
use App\Services\Purchases\PurchaseCostHistoryService;
use App\Services\Responsibilities\ResponsibilityReadService;
use App\Services\Search\SearchQuery;
use Filament\Notifications\Notification;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class WorkspaceStockTable extends Component
{
    use WithPagination;

    #[Locked]
    public string $mode = 'locations';

    #[Locked]
    public ?int $quickViewId = null;

    public string $search = '';

    public string $location = '';

    public string $holder = '';

    public string $stock = 'all';

    public string $scope = 'all';

    public bool $showTransitInfo = false;

    public string $metricSelection = '';

    #[Locked]
    public array $applied = [];

    #[Locked]
    public ?int $detailsId = null;

    #[Locked]
    public bool $history = false;

    #[Locked]
    public string $detailTab = 'allocation';

    public string $reserveLocation = '';

    public string $reserveQuantity = '1';

    public string $reserveReason = '';

    public string $reservePlatform = '';

    public string $reserveExternalOrderNumber = '';

    public function updatedReservePlatform(): void
    {
        if ($this->reservePlatform === '') {
            $this->reserveExternalOrderNumber = '';
        }
    }

    public string $reserveDate = '';

    public string $reserveSellingPrice = '';

    #[Locked]
    public ?string $reserveOperationKey = null;

    public function detailSection(string $section): void
    {
        abort_unless(in_array($section, ['allocation', 'info', 'provenance', 'reservations'], true), 404);
        $this->detailTab = $section;
    }

    private function query(bool $filters = true)
    {
        $user = auth()->user();
        $authorization = app(InventoryAuthorization::class);
        abort_unless($user && in_array($this->mode, ['mine', 'locations', 'unified'], true)
            && $authorization->allows($user, InventoryPermission::View)
            && $authorization->allows($user, InventoryPermission::ViewLocationBalances), 403);
        $service = app(EmployeeOwnedInventoryReadService::class);
        $query = $service->locationInventories($user);
        if ($this->mode === 'mine') {
            // Personal stock is a subdivision, never an additional physical total.
            $query->whereIn('product_inventories.id', $service->inventoryIds($user));
        }
        if ($filters) {
            $f = $this->applied;
            if (filled($f['search'] ?? null)) {
                $query->whereHas('product', function ($product) use ($f): void {
                    foreach (SearchQuery::tokens($f['search']) as $token) {
                        $product->where(function ($match) use ($token): void {
                            SearchQuery::matchModel($match, OperationalProductDisplay::SEARCH_COLUMNS, $token)
                                ->orWhereHas('brandRelation', fn ($brand) => SearchQuery::matchModel($brand, ['product_brands.name'], $token));
                        });
                    }
                });
            }
            if (filled($f['location'] ?? null)) {
                $query->where('product_inventories.warehouse_id', $f['location']);
            }
            if (filled($f['holder'] ?? null)) {
                abort_unless(! $service->isEmployeeView($user), 403);
                $query->whereIn('product_inventories.id', app(InventoryAllocationBreakdownReadService::class)->inventoryIdsForHolder($user, (int) $f['holder']));
            }
            if ($this->mode !== 'unified' && ($f['stock'] ?? 'all') === 'in_stock') {
                if ($this->mode === 'mine') {
                    $query->whereIn('product_inventories.id', $service->balances($user)->whereColumn('allocated_quantity', '>', 'reserved_quantity')->select('product_inventory_id'));
                } else {
                    $query->whereColumn('product_inventories.available_quantity', '>', 'product_inventories.reserved_quantity');
                }
            }
            if ($this->mode !== 'unified' && ($f['stock'] ?? 'all') === 'reserved') {
                if ($this->mode === 'mine') {
                    $query->whereIn('product_inventories.id', $service->balances($user)
                        ->where('reserved_quantity', '>', 0)->select('product_inventory_id'));
                } else {
                    $query->where('product_inventories.reserved_quantity', '>', 0);
                }
            }
            if ($this->mode !== 'unified' && ($f['stock'] ?? 'all') === 'allocated') {
                if ($this->mode === 'mine') {
                    $query->whereIn('product_inventories.id', $service->balances($user)
                        ->where('allocated_quantity', '>', 0)->select('product_inventory_id'));
                } else {
                    $query->whereIn('product_inventories.id', InventoryAllocationBalance::query()
                        ->where('allocated_quantity', '>', 0)->select('product_inventory_id'));
                }
            }
            if ($this->mode !== 'unified' && ($f['stock'] ?? 'all') === 'zero_stock') {
                if ($this->mode === 'mine') {
                    $query->whereNotIn('product_inventories.id', $service->balances($user)->whereColumn('allocated_quantity', '>', 'reserved_quantity')->select('product_inventory_id'));
                } else {
                    $query->whereColumn('product_inventories.available_quantity', '<=', 'product_inventories.reserved_quantity');
                }
            }
        }

        return $query->with([
            'product' => fn ($product) => $product->select(OperationalProductDisplay::COLUMNS)
                ->with(['brandRelation:id,name', 'categoryRelation:id,name']),
            'warehouse:id,name,code',
        ]);
    }

    public function updatedLocation(): void
    {
        // Apply only the live warehouse selection; other draft filters require Apply Filters.
        $this->validateOnly('location', ['location' => ['nullable', 'integer', 'min:1']]);
        $this->applied = array_replace($this->applied, ['location' => $this->location]);
        $this->metricSelection = '';
        $this->showTransitInfo = false;
        $this->query()->count();
        $this->resetPage('workspace-stock-page');
    }

    public function applyFilters(): void
    {
        $this->validate(['search' => ['string', 'max:200'], 'location' => ['nullable', 'integer', 'min:1'], 'holder' => ['nullable', 'integer', 'min:1'], 'stock' => ['in:all,in_stock,zero_stock,reserved,allocated,on_hand'], 'scope' => ['in:all,mine']]);
        $this->applied = $this->only(['search', 'location', 'holder', 'stock', 'scope']);
        $this->metricSelection = '';
        $this->showTransitInfo = false;
        $this->query()->count();
        $this->resetPage('workspace-stock-page');
    }

    public function selectMetric(string $metric): void
    {
        abort_unless(in_array($metric, ['rows', 'skus', 'held', 'reserved', 'allocated', 'sellable', 'transit'], true), 404);

        // Permission-scoped read only: a statistic click applies a display filter.
        $this->query(false)->count();
        $this->showTransitInfo = $metric === 'transit';
        $this->metricSelection = $metric;
        if ($metric !== 'transit') {
            $this->stock = match ($metric) {
                'reserved' => 'reserved',
                'allocated' => 'allocated',
                'sellable' => 'in_stock',
                'held' => $this->mode === 'unified' ? 'on_hand' : 'all',
                default => 'all',
            };
            $this->applied = $this->only(['search', 'location', 'holder', 'stock', 'scope']);
            $this->query()->count();
            $this->resetPage('workspace-stock-page');
        }
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'location', 'holder', 'stock', 'scope', 'applied', 'showTransitInfo', 'metricSelection');
        $this->resetPage('workspace-stock-page');
    }

    public function quickView(int $inventoryId): void
    {
        $this->query(false)->findOrFail($inventoryId);
        $this->quickViewId = $inventoryId;
    }

    public function closeQuickView(): void
    {
        $this->quickViewId = null;
    }

    public function details(int $inventoryId, string $section = 'allocation'): void
    {
        // Display filters are not authorization. A location shown in the scoped
        // product breakdown must remain openable without clearing table filters.
        $this->query(false)->findOrFail($inventoryId);
        abort_unless(in_array($section, ['allocation', 'info', 'provenance', 'reservations'], true), 404);
        $this->detailsId = $inventoryId;
        $this->history = false;
        $this->detailTab = $section;
    }

    public function prepareReserve(int $inventoryId): void
    {
        $record = $this->query(false)->findOrFail($inventoryId);
        abort_unless(app(InventoryAuthorization::class)->allows(auth()->user(), InventoryPermission::Reserve, $record), 403);
        $this->details($inventoryId);
        $this->reserveLocation = (string) $record->id;
        $this->reserveQuantity = '1';
        $this->reserveReason = '';
        $this->reservePlatform = '';
        $this->reserveExternalOrderNumber = '';
        $this->reserveDate = app(BusinessTimezone::class)->date(now())->toDateString();
        $this->reserveSellingPrice = '';
        $this->reserveOperationKey = (string) Str::uuid();
        $this->detailTab = 'reserve';
    }

    public function confirmReserve(): void
    {
        abort_unless($this->detailsId && $this->detailTab === 'reserve' && $this->reserveOperationKey, 403);
        $this->validate([
            'reserveLocation' => ['required', 'integer', 'min:1'],
            'reserveQuantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'reserveReason' => ['required', 'string', 'max:2000'],
            'reservePlatform' => ['nullable', 'integer', 'exists:marketplace_platforms,id'],
            'reserveExternalOrderNumber' => ['nullable', 'string', 'max:255'],
            'reserveDate' => ['required', 'date_format:Y-m-d'],
            'reserveSellingPrice' => ['nullable', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/'],
        ]);
        $product = $this->query(false)->findOrFail($this->detailsId);
        $location = $this->query(false)->where('product_inventories.product_id', $product->product_id)->findOrFail((int) $this->reserveLocation);
        $service = app(ManualStockReservationService::class);
        abort_unless(app(InventoryAuthorization::class)->allows(auth()->user(), InventoryPermission::Reserve, $location), 403);
        if ((int) $this->reserveQuantity > $service->available(auth()->user(), $location)) {
            throw ValidationException::withMessages(['reserveQuantity' => 'Quantity exceeds your available stock at this location.']);
        }
        try {
            $result = $service->reserve(new ReserveInventoryData(
                $location->id, (int) $this->reserveQuantity, $this->reserveReason, $this->reserveOperationKey,
                platformId: $this->reservePlatform === '' ? null : (int) $this->reservePlatform,
                reservationDate: $this->reserveDate,
                sellingPrice: $this->reserveSellingPrice === '' ? null : $this->reserveSellingPrice,
                externalOrderNumber: $this->reserveExternalOrderNumber === '' ? null : $this->reserveExternalOrderNumber,
            ), auth()->user());
        } catch (InsufficientInventoryException) {
            throw ValidationException::withMessages(['reserveQuantity' => 'Stock availability has changed. Review the available quantity and retry.']);
        } catch (ValidationException $exception) {
            $fields = ['marketplace_platform_id' => 'reservePlatform', 'reservation_date' => 'reserveDate', 'selling_price' => 'reserveSellingPrice', 'external_order_number' => 'reserveExternalOrderNumber'];
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(fn ($messages, $field) => [$fields[$field] ?? 'reserveQuantity' => $messages])->all());
        }
        $this->reserveOperationKey = null;
        $this->details($location->id, 'reservations');
        Notification::make()->success()->title('Stock reserved: '.$result->source->reference)->send();
    }

    public function purchaseHistory(int $inventoryId): void
    {
        abort_unless(PurchaseCostHistoryColumn::allowed(), 403);
        $this->details($inventoryId);
        $this->history = true;
    }

    public function closeDetails(): void
    {
        $this->detailsId = null;
        $this->history = false;
        $this->reserveOperationKey = null;
    }

    #[On('workspace-stock-changed')]
    public function refreshStock(): void
    {
        $this->detailsId = null;
    }

    public function render()
    {
        $query = $this->query();
        $user = auth()->user();
        $personal = $this->mode === 'mine';
        $unified = $this->mode === 'unified';
        $service = app(EmployeeOwnedInventoryReadService::class);
        $all = (clone $query)->orderBy('product_inventories.product_id')->orderBy('product_inventories.warehouse_id')->get();
        $own = $service->metrics($user, $all->pluck('id'));
        $groups = collect();
        if ($unified) {
            // Aggregate only the service's authorized projections, never raw physical stock.
            // Scope and stock filters select whole products in the chosen locations.
            $groups = $all->groupBy('product_id')->filter(function ($locations) use ($own) {
                $held = $locations->sum(fn ($row) => (int) $row->available_quantity);
                $reserved = $locations->sum(fn ($row) => (int) $row->reserved_quantity);
                $mine = $locations->sum(fn ($row) => (int) $own->get($row->id)?->allocated_quantity);

                if (($this->applied['scope'] ?? 'all') === 'mine' && $mine <= 0) {
                    return false;
                }

                return match ($this->applied['stock'] ?? 'all') {
                    'in_stock' => $held > $reserved,
                    'zero_stock' => $held <= $reserved,
                    'reserved' => $reserved > 0,
                    'allocated' => $mine > 0,
                    'on_hand' => $held > 0,
                    default => true,
                };
            });
            $all = $all->filter(fn ($row) => $groups->has($row->product_id))->values();
        }
        $summary = ['my_stock' => 0, 'rows' => $all->count(), 'skus' => $all->pluck('product_id')->unique()->count(), 'held' => 0, 'reserved' => 0, 'allocated' => 0, 'sellable' => 0];
        foreach ($all as $row) {
            $held = (int) ($personal ? $own->get($row->id)?->allocated_quantity : $row->available_quantity);
            $reserved = (int) ($personal ? $own->get($row->id)?->reserved_quantity : $row->reserved_quantity);
            $summary['my_stock'] += (int) $own->get($row->id)?->allocated_quantity;
            $summary['held'] += $held;
            $summary['reserved'] += $reserved;
            $summary['allocated'] += $personal ? $held : (int) $row->allocated_quantity;
            $summary['sellable'] += $held - $reserved;
        }
        if ($unified) {
            $page = $this->getPage('workspace-stock-page');
            $rows = new LengthAwarePaginator($groups->forPage($page, 15)->values(), $groups->count(), 15, $page, [
                'path' => request()->url(),
                'pageName' => 'workspace-stock-page',
            ]);
            $pageInventoryIds = $rows->getCollection()->flatMap(fn ($locations) => $locations->pluck('id'))->values();
        } else {
            $rows = (clone $query)->orderBy('product_inventories.product_id')->orderBy('product_inventories.warehouse_id')->paginate(15, pageName: 'workspace-stock-page');
            $pageInventoryIds = $rows->getCollection()->modelKeys();
        }
        $manual = app(ManualStockReservationService::class);
        $reserveOptions = $all->whereIn('id', $pageInventoryIds)
            ->mapWithKeys(fn ($row) => [$row->id => $manual->available($user, $row)]);
        $financial = app(InventoryAuthorization::class)->allows($user, InventoryPermission::ViewFinancials);
        $costHistory = PurchaseCostHistoryColumn::allowed();
        $latest = collect();
        if ($costHistory) {
            $latestQuery = $this->query()->whereIn('product_inventories.id', $pageInventoryIds);
            app(PurchaseCostHistoryService::class)->addLatestCostSelect($latestQuery, 'product_inventories.product_id', $user);
            $latest = $latestQuery->get()->keyBy('id');
        }
        $details = $this->detailsId ? $this->query(false)->findOrFail($this->detailsId) : null;
        $details?->load('product');
        $detailLocations = $details ? $this->query(false)->where('product_inventories.product_id', $details->product_id)->get() : collect();
        $detailOwnByLocation = $details ? $service->metrics($user, collect($detailLocations->modelKeys())) : collect();
        // Only totals within the current user's authorized location scope. This is
        // an aggregate of physical pools, never a sum of employee allocations.
        $detailTotals = [
            'held' => $detailLocations->sum(fn ($item) => (int) $item->available_quantity),
            'reserved' => $detailLocations->sum(fn ($item) => (int) $item->reserved_quantity),
            'sellable' => $detailLocations->sum(fn ($item) => max(0, (int) $item->available_quantity - (int) $item->reserved_quantity)),
        ];
        $detailRowCosts = $financial && $detailLocations->isNotEmpty()
            ? DB::table('product_inventories')->whereIn('id', $detailLocations->modelKeys())->pluck('average_cost', 'id')
            : collect();
        $detailHasUnknownCost = $financial && $detailLocations->contains(fn ($item) => (int) $item->available_quantity > 0 && $detailRowCosts->get($item->id) === null);
        $detailTotalValue = $financial && ! $detailHasUnknownCost
            ? $detailLocations->sum(fn ($item) => (float) ($detailRowCosts->get($item->id) ?? 0) * (int) $item->available_quantity)
            : null;
        $latestPurchaseData = $details && $costHistory
            ? app(PurchaseCostHistoryService::class)->summaryForProduct($details->product_id, $user)
            : null;
        $inTransit = (int) InventoryAllocationTransitionLine::query()->where('context_type', 'transfer')->where('status', 'dispatched')
            ->whereIn('source_product_inventory_id', $all->modelKeys())
            ->when($personal || $service->isEmployeeView($user), fn ($q) => $q->whereHas('account', fn ($q) => $q->where('employee_id', $user->employee->id)))
            ->sum('remaining_quantity');
        $reservationRows = $details ? InventoryReservation::query()->where('product_inventory_id', $details->id)
            ->when($service->isEmployeeView($user), fn ($q) => $q->whereHas('allocationLines.account', fn ($q) => $q->where('employee_id', $user->employee->id)))
            ->with('orderItem.order')->latest('id')->limit(30)->get() : collect();
        $events = $details && app(InventoryAuthorization::class)->allows($user, InventoryPermission::ViewAllocations)
            ? InventoryAllocationEvent::query()->where('product_inventory_id', $details->id)
                ->when($service->isEmployeeView($user), fn ($q) => $q->where(fn ($q) => $q->whereHas('fromAccount', fn ($q) => $q->where('employee_id', $user->employee->id))->orWhereHas('toAccount', fn ($q) => $q->where('employee_id', $user->employee->id))))
                ->with(['fromAccount:id,name', 'toAccount:id,name'])->latest('id')->limit(30)->get() : collect();
        // Only expose order information permitted by the existing channel and
        // current-responsibility read scopes; the ledger itself remains immutable.
        $eventOrderIds = $events->pluck('order_id')->filter()->unique()->values();
        $eventOrders = collect();
        if ($eventOrderIds->isNotEmpty()) {
            if (app(OrderAuthorization::class)->allows($user, OrderPermission::View)) {
                $eventOrders = app(OrderReadService::class)->standardOrders($user)
                    ->whereIn('orders.id', $eventOrderIds)->with('platform:id,name')->get()->keyBy('id');
            }
            if (app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::View)) {
                $eventOrders = $eventOrders->union(app(WebSalesReadService::class)->scoped($user)
                    ->whereIn('orders.id', $eventOrderIds)->select(['orders.id', 'orders.reference', 'orders.web_sales_channel', 'orders.marketplace_platform_id'])
                    ->with('platform:id,name')->get()->keyBy('id'));
            }
        }
        $receipts = collect();
        if ($details && app(InventoryAuthorization::class)->allows($user, InventoryPermission::ViewAllocations)) {
            $ownAccountIds = InventoryAllocationAccount::query()->where('employee_id', $user->employee->id)->pluck('id');
            $receiverIds = InventoryAllocationEvent::query()->where('product_inventory_id', $details->id)
                ->whereIn('from_account_id', $ownAccountIds)->whereNotNull('to_account_id')->pluck('to_account_id');
            $receipts = InventoryAllocationTransitionLine::query()->where('context_type', 'transfer')
                ->where('source_product_inventory_id', $details->id)
                ->when($service->isEmployeeView($user), fn ($q) => $q->where(fn ($q) => $q->whereIn('account_id', $ownAccountIds)->orWhereIn('account_id', $receiverIds)))
                ->with('destinationInventory.warehouse:id,name')->orderByDesc('id')->limit(30)->get();
        }

        return view('livewire.workspace-stock-table', [
            'rows' => $rows, 'summary' => $summary, 'own' => $own, 'personal' => $personal, 'unified' => $unified, 'financial' => $financial,
            'costHistory' => $costHistory, 'latest' => $latest, 'details' => $details,
            'detailLocations' => $detailLocations, 'detailTotals' => $detailTotals,
            'reserveOptions' => $reserveOptions,
            'reserveLocations' => $this->detailTab === 'reserve' ? $detailLocations->mapWithKeys(fn ($row) => [$row->id => $manual->available($user, $row)])->filter(fn ($quantity) => $quantity > 0) : collect(),
            'detailRowCosts' => $detailRowCosts, 'detailTotalValue' => $detailTotalValue,
            'latestPurchaseData' => $latestPurchaseData, 'inTransit' => $inTransit,
            'detailOwnByLocation' => $detailOwnByLocation,
            'detailOwnAllocated' => $detailOwnByLocation->sum('allocated_quantity'),
            'detailOwnReserved' => $detailOwnByLocation->sum('reserved_quantity'),
            'detailOwnAvailable' => $detailOwnByLocation->sum(fn ($row) => max(0, (int) $row->allocated_quantity - (int) $row->reserved_quantity)),
            'detailWeightedCost' => $detailTotalValue !== null && $detailTotals['held'] > 0 ? $detailTotalValue / $detailTotals['held'] : null,
            'detailCost' => $financial && $details ? DB::table('product_inventories')->where('id', $details->id)->value('average_cost') : null,
            'showProductResponsibilities' => $details && $user->employee?->role === EmployeeRole::Owner && ResponsibilityAssignmentResource::canViewAny(),
            'productResponsibilities' => $details && $user->employee?->role === EmployeeRole::Owner && ResponsibilityAssignmentResource::canViewAny()
                ? app(ResponsibilityReadService::class)->currentProductAssignments($user, $details->product, $detailLocations->pluck('warehouse_id')->all())->groupBy('employee_id')
                : collect(),
            'averageCosts' => $financial ? DB::table('product_inventories')->whereIn('id', $pageInventoryIds)->pluck('average_cost', 'id') : collect(),
            'breakdown' => $details ? app(InventoryAllocationBreakdownReadService::class)->forInventory($user, $details) : null,
            'reservationRows' => $reservationRows, 'events' => $events, 'eventOrders' => $eventOrders,
            'provenanceReceipts' => $receipts,
            'historyData' => $details && $this->history && $costHistory ? app(PurchaseCostHistoryService::class)->summaryForProduct($details->product_id, $user) : null,
            'locations' => $this->query(false)->get()->pluck('warehouse')->unique('id')->pluck('name', 'id'),
            'holders' => ! $service->isEmployeeView($user) ? InventoryAllocationAccount::query()->where('type', 'employee')->where('status', true)->pluck('name', 'id') : collect(),
        ]);
    }
}
