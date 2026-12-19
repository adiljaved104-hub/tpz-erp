<?php

namespace App\Filament\Pages;

use App\DTOs\StockRequests\CreateStockRequestData;
use App\DTOs\StockRequests\StockRequestItemData;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationStatus;
use App\Enums\ProductPermission;
use App\Enums\StockRequestPurpose;
use App\Enums\StockRequestSourceStatus;
use App\Enums\StockRequestStatus;
use App\Filament\Concerns\OpensWorkspaceRecordDialog;
use App\Filament\Pages\Inventory\InventoryOverview;
use App\Filament\Pages\Inventory\StockAdjustments;
use App\Filament\Pages\Inventory\StockByHolder;
use App\Filament\Resources\ProductInventories\ProductInventoryResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Resources\StockRequests\Schemas\StockRequestForm;
use App\Filament\Resources\StockRequests\StockRequestResource;
use App\Filament\Resources\StockTransfers\StockTransferResource;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryReservation;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\StockRequest;
use App\Models\StockRequestExecution;
use App\Models\StockRequestSourceLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\ProductAuthorization;
use App\Services\BusinessTimezone;
use App\Services\Dashboard\ErpDashboardService;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use App\Services\Inventory\InventoryAllocationBreakdownReadService;
use App\Services\Inventory\InventoryLocationOverviewService;
use App\Services\Inventory\InventoryReadService;
use App\Services\Inventory\StockByHolderReportService;
use App\Services\Inventory\StockRequestApprovalService;
use App\Services\Inventory\StockRequestExecutionService;
use App\Services\Inventory\StockRequestService;
use App\Services\Mobile\StockStatus;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Navigation\WorkspaceRecordPreviewService;
use App\Services\Products\OperationalProductDisplay;
use App\Services\Search\SearchQuery;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

class InventoryWorkspace extends Page
{
    use OpensWorkspaceRecordDialog;
    use WithPagination;

    protected string $view = 'filament.pages.inventory-workspace';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|\UnitEnum|null $navigationGroup = 'Inventory & Warehouse';

    protected static ?string $navigationLabel = 'Inventory';

    protected static ?string $slug = 'inventory-workspace';

    protected static ?int $navigationSort = 0;

    #[Url(as: 'tab', history: true, except: 'overview')]
    public string $activeTab = 'overview';

    #[Url(as: 'module', history: true)]
    public ?int $activeExtraModule = null;

    #[Url(as: 'created')]
    public int $createdRecordId = 0;

    public string $search = '';

    // This is a view filter only. Never mutate stock or allocation balances.
    public string $inventoryStockFilter = 'all';

    public string $inventoryHolderFilter = '';

    public string $inventoryBrandFilter = '';

    public string $movementFrom = '';

    public string $movementTo = '';

    public string $productSearch = '';

    public string $myInventorySearch = '';

    public string $ownershipHolderId = '';

    public string $ownershipSearch = '';

    public string $ownershipBrandId = '';

    public string $ownershipCategoryId = '';

    public string $ownershipWarehouseId = '';

    public bool $ownershipUnassignedOnly = false;

    // Store only the selected inventory ID; always load through the scoped
    // InventoryReadService instead of persisting record data in Livewire state.
    public ?int $quickViewInventoryId = null;

    public ?int $pendingExecutionRequestId = null;

    #[Locked]
    public ?int $completedExecutionRequestId = null;

    public ?int $pendingOwnerTransferRequestId = null;

    #[Locked]
    public ?int $lastOwnerTransferRequestId = null;

    #[Locked]
    public ?string $ownerTransferSubmissionKey = null;

    /** @var array<int|string, int|string> */
    public array $ownerTransferQuantities = [];

    public ?int $pendingSourceDecisionRequestId = null;

    public ?int $pendingSourceDecisionLineId = null;

    public string $sourceDecision = 'approved';

    public int $sourceApprovedQuantity = 1;

    public string $sourceDecisionNote = '';

    #[Locked]
    public ?string $stockRequestSubmissionKey = null;

    protected function getHeaderActions(): array
    {
        return [
            $this->workspaceRecordDialogAction(),
            Action::make('createStockRequest')
                ->label('Create Stock Request')
                ->modalHeading('Request Stock')
                ->extraModalWindowAttributes(['class' => 'tpz-b74-request-modal'])
                ->modalDescription('Choose authorized products, enter quantities and submit for approval. No stock moves until approved and executed.')
                ->modalWidth('6xl')
                ->modalSubmitActionLabel('Submit Stock Request')
                ->visible(fn (): bool => static::canAccess() && StockRequestResource::canCreate())
                ->schema(StockRequestForm::workspaceComponents())
                ->mountUsing(function (Schema $schema): void {
                    abort_unless(static::canAccess() && StockRequestResource::canCreate(), 403);
                    $this->stockRequestSubmissionKey = (string) Str::uuid();
                    $schema->fill();
                })
                ->action(function (array $data): void {
                    abort_unless(static::canAccess() && StockRequestResource::canCreate() && $this->stockRequestSubmissionKey !== null, 403);
                    $actor = auth()->user();
                    $purpose = StockRequestPurpose::from($data['purpose']);
                    $orderId = $purpose === StockRequestPurpose::ForOrder && ($data['order_context'] ?? 'existing') === 'existing' ? (int) ($data['order_id'] ?? 0) : null;
                    $service = app(StockRequestService::class);
                    if ($orderId !== null && $service->requestableOrder($actor, $orderId) === null) {
                        throw ValidationException::withMessages(['order_id' => 'Select an Order in your authorized scope.']);
                    }

                    $request = $service->create(new CreateStockRequestData(
                        $purpose,
                        $orderId,
                        array_map(
                            fn (array $item): StockRequestItemData => new StockRequestItemData((int) $item['product_inventory_id'], (int) $item['quantity'], empty($item['sources']) ? null : array_values($item['sources'])),
                            array_values($data['items']),
                        ),
                        $data['reason'],
                        $this->stockRequestSubmissionKey,
                        isset($data['marketplace_platform_id']) ? (int) $data['marketplace_platform_id'] : null,
                        $data['marketplace_order_number'] ?? null,
                    ), $actor);

                    if (StockRequestResource::canViewAny()) {
                        $this->setTab('requests');
                    }
                    Notification::make()->success()->title("Stock Request {$request->reference} submitted")->send();
                }),
        ];
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && app(NavigationPreferenceService::class)->workspaceModeEnabled($user)
            && (
                app(InventoryAuthorization::class)->allows($user, InventoryPermission::View)
                || app(InventoryAuthorization::class)->allows($user, InventoryPermission::ViewStockRequests)
                || app(InventoryAuthorization::class)->allows($user, InventoryPermission::ViewLocationBalances)
                || app(ProductAuthorization::class)->allows($user, ProductPermission::View)
            );
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->activeTab === 'inventory') {
            $this->activeTab = 'locations';
        }

        // The tab is restored from the URL on a full browser refresh.
        // Never trust query parameters to grant access to an ERP module.
        if ($this->activeTab === 'extra') {
            if ($this->activeExtraModule === null || ! $this->extraModules()->has($this->activeExtraModule)) {
                $this->activeTab = 'overview';
                $this->activeExtraModule = null;
            }

            return;
        }

        if (! $this->isPermittedWorkspaceTab($this->activeTab)) {
            $this->activeTab = 'overview';
        }

        $this->activeExtraModule = null;
    }

    protected function getViewData(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $authorization = app(InventoryAuthorization::class);
        $canInventory = $authorization->allows($user, InventoryPermission::View);
        $canLocationBalances = $authorization->allows($user, InventoryPermission::ViewLocationBalances);
        // The location overview and low-stock analysis are only rendered on
        // Overview; avoid computing them during inventory/search/module tabs.
        $products = ($this->activeTab === 'overview' && $canInventory && $canLocationBalances)
            ? app(InventoryLocationOverviewService::class)->forUser($user, false)
            : collect();
        $inventoryQuery = $canInventory
            ? app(InventoryReadService::class)->inventories($user)->with(OperationalProductDisplay::eagerLoads())
            : null;

        $overviewBrandOptions = collect();
        if ($this->activeTab === 'overview' && $inventoryQuery !== null) {
            $overviewBrandOptions = ProductBrand::query()
                ->whereIn('id', Product::query()->whereIn('id', (clone $inventoryQuery)->select('product_inventories.product_id'))->select('brand_id'))
                ->orderBy('name')->pluck('name', 'id');
            if ($this->inventoryBrandFilter !== '') {
                if (ctype_digit($this->inventoryBrandFilter) && $overviewBrandOptions->has((int) $this->inventoryBrandFilter)) {
                    $inventoryQuery->whereHas('product', fn ($product) => $product->where('brand_id', (int) $this->inventoryBrandFilter));
                } else {
                    $inventoryQuery->whereRaw('1 = 0');
                }
            }
        }

        if ($inventoryQuery !== null && trim($this->search) !== '') {
            $needle = addcslashes(trim($this->search), '%_\\\\');
            $inventoryQuery->whereHas('product', function ($query) use ($needle): void {
                $query->where(function ($product) use ($needle): void {
                    $product->where('sku', 'like', '%'.$needle.'%')
                        ->orWhere('name', 'like', '%'.$needle.'%');
                });
            });
        }

        $inventoryHolderOptions = [];
        if ($canInventory && $canLocationBalances && ! app(EmployeeOwnedInventoryReadService::class)->isEmployeeView($user)) {
            $inventoryHolderOptions = InventoryAllocationAccount::query()
                ->with('employee')
                ->where('type', 'employee')
                ->where('is_system', false)
                ->whereHas('employee')
                ->orderBy('id')->get()
                ->mapWithKeys(fn (InventoryAllocationAccount $account): array => [
                    (string) $account->id => $account->employee?->name ?? 'Employee',
                ])->all();
            if ($inventoryQuery !== null && ctype_digit($this->inventoryHolderFilter) && $this->inventoryHolderFilter !== '') {
                $holderId = (int) $this->inventoryHolderFilter;
                if (array_key_exists((string) $holderId, $inventoryHolderOptions)) {
                    $inventoryQuery->whereIn('product_inventories.id', app(InventoryAllocationBreakdownReadService::class)
                        ->inventoryIdsForHolder($user, $holderId));
                } else {
                    $inventoryQuery->whereRaw('1 = 0');
                }
            } elseif ($inventoryQuery !== null && $this->inventoryHolderFilter !== '') {
                $inventoryQuery->whereRaw('1 = 0');
            }
        }

        if ($inventoryQuery !== null) {
            // Apply this filter before pagination, preserving the original
            // responsibility scope. Staff see their own holder quantity,
            // not a company's combined warehouse quantity, for this filter.
            $ownedInventory = app(EmployeeOwnedInventoryReadService::class);
            $personalView = $ownedInventory->isEmployeeView($user);
            if ($this->inventoryStockFilter === 'in_stock') {
                if ($personalView) {
                    $inventoryQuery->whereIn('product_inventories.id', $ownedInventory->balances($user)
                        ->whereColumn('allocated_quantity', '>', 'reserved_quantity')->select('product_inventory_id'));
                } else {
                    $inventoryQuery->whereColumn('product_inventories.available_quantity', '>', 'product_inventories.reserved_quantity');
                }
            } elseif ($this->inventoryStockFilter === 'zero_stock') {
                if ($personalView) {
                    $inventoryQuery->whereNotIn('product_inventories.id', $ownedInventory->balances($user)
                        ->whereColumn('allocated_quantity', '>', 'reserved_quantity')->select('product_inventory_id'));
                } else {
                    $inventoryQuery->whereColumn('product_inventories.available_quantity', '<=', 'product_inventories.reserved_quantity');
                }
            }
        }

        $inventory = (in_array($this->activeTab, ['overview', 'inventory'], true) && $inventoryQuery !== null)
            ? $inventoryQuery->latest('product_inventories.updated_at')->paginate(15, pageName: 'inventory-page')
            : collect();

        // Movement history must remain inside BOTH the existing responsibility scope
        // and the independent inventory.view_movements Access Control grant.
        $canSeeMovements = $authorization->allows($user, InventoryPermission::ViewMovements);
        $recentMovements = collect();
        $movementDatesValid = true;
        if ($this->activeTab === 'overview' && $canSeeMovements) {
            $movementDatesValid = validator(
                ['from' => $this->movementFrom, 'to' => $this->movementTo],
                ['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']],
            )->passes() && ($this->movementFrom === '' || $this->movementTo === '' || $this->movementFrom <= $this->movementTo);
            if ($movementDatesValid) {
                $timezone = app(BusinessTimezone::class)->name();
                $movementQuery = app(InventoryReadService::class)->movements($user)
                    ->with([...OperationalProductDisplay::eagerLoads(), 'actor:id,name', 'warehouse:id,name', 'inventory:id,product_id,warehouse_id']);
                if ($this->movementFrom !== '') {
                    $movementQuery->where('occurred_at', '>=', CarbonImmutable::parse($this->movementFrom, $timezone)->startOfDay()->utc());
                }
                if ($this->movementTo !== '') {
                    $movementQuery->where('occurred_at', '<', CarbonImmutable::parse($this->movementTo, $timezone)->startOfDay()->addDay()->utc());
                }
                $recentMovements = $movementQuery->latest('occurred_at')->orderByDesc('id')->limit(6)->get();
            }
        }

        // The same configurable threshold used by ERP stock intelligence;
        // product data already comes from the responsibility-scoped overview.
        $lowStockThreshold = app(StockStatus::class)->low();
        $lowStockProducts = $products
            ->filter(fn (array $product): bool => (int) $product['sellable'] <= $lowStockThreshold)
            ->sortBy('sellable')
            ->take(6)
            ->values();

        // Tab listings keep the same resource visibility scopes as Classic.
        // Product search is limited to the authorized ProductResource query.
        $moduleQuery = match ($this->activeTab) {
            'products' => ProductResource::canViewAny() ? ProductResource::getEloquentQuery() : null,
            'myInventory' => ProductInventoryResource::canViewAny() ? ProductInventoryResource::getEloquentQuery()->with(OperationalProductDisplay::eagerLoads()) : null,
            'requests' => StockRequestResource::canViewAny() ? StockRequestResource::getEloquentQuery()
                ->with('requester:id,name')->withSum('items as requested_quantity', 'quantity') : null,
            'transfers' => StockTransferResource::canViewAny() ? StockTransferResource::getEloquentQuery() : null,
            default => null,
        };
        if ($moduleQuery !== null && $this->createdRecordId > 0 && in_array($this->activeTab, ['requests', 'transfers'], true)) {
            $key = $moduleQuery->getModel()->getQualifiedKeyName();
            $moduleQuery->orderByRaw('CASE WHEN '.$key.' = ? THEN 0 ELSE 1 END', [$this->createdRecordId]);
        }

        if ($this->activeTab === 'myInventory' && $moduleQuery !== null && trim($this->myInventorySearch) !== '') {
            $needle = addcslashes(trim($this->myInventorySearch), '%_\\\\');
            $moduleQuery->whereHas('product', function ($query) use ($needle): void {
                $query->where(function ($product) use ($needle): void {
                    $product->where('sku', 'like', '%'.$needle.'%')
                        ->orWhere('name', 'like', '%'.$needle.'%');
                });
            });
        }
        if ($this->activeTab === 'products' && $moduleQuery !== null && trim($this->productSearch) !== '') {
            SearchQuery::matchModel($moduleQuery,
                OperationalProductDisplay::SEARCH_COLUMNS, $this->productSearch);
        }

        $moduleRecords = $moduleQuery?->latest()->orderByDesc($moduleQuery->getModel()->getQualifiedKeyName())->paginate(10, pageName: 'module-page') ?? collect();

        // Reuse Classic's already permission-filtered operational cards,
        // including independently gated inventory valuation. Only compute
        // the additional snapshot on the selected Overview tab.
        $inventoryDashboard = $this->activeTab === 'overview'
            ? app(ErpDashboardService::class)->forUser(
                $user, widgetKeys: ['inventory', 'inventory_intelligence', 'attention']
            )
            : null;
        $inventoryCards = $inventoryDashboard === null
            ? collect()
            : $inventoryDashboard['cards']->keyBy('key');
        $inventoryAttention = $inventoryDashboard === null
            ? collect()
            : $inventoryDashboard['attention']->take(8)->values();

        $tabCounts = [];
        if ($canInventory) {
            $tabCounts['inventory'] = $inventory instanceof LengthAwarePaginator
                ? $inventory->total()
                : ($inventoryQuery?->count() ?? 0);
        }
        if (ProductInventoryResource::canViewAny()) {
            $tabCounts['myInventory'] = app(EmployeeOwnedInventoryReadService::class)->inventoryIds($user)->count();
            $tabCounts['locations'] = ProductInventoryResource::getEloquentQuery()->count();
            if ($canInventory && $canLocationBalances) {
                $tabCounts['stockProducts'] = app(EmployeeOwnedInventoryReadService::class)->locationInventories($user)
                    ->distinct()->count('product_inventories.product_id');
            }
        }
        if (ProductResource::canViewAny()) {
            $tabCounts['products'] = ProductResource::getEloquentQuery()->count();
        }
        if (StockRequestResource::canViewAny()) {
            $tabCounts['requests'] = StockRequestResource::getEloquentQuery()->count();
        }
        if (StockTransferResource::canViewAny()) {
            $tabCounts['transfers'] = StockTransferResource::getEloquentQuery()->count();
        }

        $selectedExtra = $this->activeTab === 'extra' && $this->activeExtraModule !== null
            ? $this->extraModules()->get($this->activeExtraModule)
            : null;
        $extraPreview = is_array($selectedExtra)
            ? app(WorkspaceRecordPreviewService::class)->forLink($selectedExtra)
            : null;

        // Inline reads reuse the same narrowly scoped services as the existing
        // modules. No allocation balances from other employees are exposed.
        $allocatedRows = collect();
        $locationRows = collect();
        $ownershipRows = collect();
        $ownershipSummaries = collect();
        $ownershipMetrics = [];
        $ownershipHolderOptions = collect();
        $ownershipBrandOptions = collect();
        $ownershipCategoryOptions = collect();
        $ownershipWarehouseOptions = collect();

        if (is_array($selectedExtra) && $selectedExtra['label'] === 'Stock Ownership'
            && StockByHolder::canAccess()) {
            // The existing report enforces Owner/Admin access. Reuse its
            // ledger-backed query and filters, never generic inventory balances.
            $report = app(StockByHolderReportService::class);
            $filters = [
                'holder_id' => $this->ownershipHolderId,
                'search' => $this->ownershipSearch,
                'brand_id' => $this->ownershipBrandId,
                'category_id' => $this->ownershipCategoryId,
                'warehouse_id' => $this->ownershipWarehouseId,
                'unassigned' => $this->ownershipUnassignedOnly,
            ];
            $ownershipSummaries = $report->holderSummaries($filters);
            $held = (int) $ownershipSummaries->sum('total_held');
            $reserved = (int) $ownershipSummaries->sum('reserved_quantity');
            $ownershipMetrics = [
                'total_held' => $held,
                'available' => $held - $reserved,
                'reserved' => $reserved,
                'models' => $report->distinctModelCount($filters),
                'unassigned' => (int) $ownershipSummaries->where('is_system', true)->sum('total_held'),
            ];
            $ownershipRows = $report->balances($filters)
                ->orderBy('account_id')->orderBy('product_inventory_id')
                ->paginate(15, pageName: 'ownership-page');
            $ownershipHolderOptions = $report->holders()->mapWithKeys(
                fn ($account): array => [$account->id => app(StockByHolder::class)->holderLabel($account)]
            );
            $ownershipBrandOptions = ProductBrand::query()->orderBy('name')->pluck('name', 'id');
            $ownershipCategoryOptions = ProductCategory::query()->orderBy('name')->pluck('name', 'id');
            $ownershipWarehouseOptions = Warehouse::query()->orderBy('name')->pluck('name', 'id');
        }
        if (is_array($selectedExtra) && $canInventory && $canLocationBalances) {
            if ($selectedExtra['label'] === 'My Allocated Stock') {
                $allocatedRows = app(EmployeeOwnedInventoryReadService::class)
                    ->balances($user)
                    ->where('allocated_quantity', '>', 0)
                    ->with([...OperationalProductDisplay::eagerLoads('inventory.product'), 'inventory.warehouse:id,name'])
                    ->orderByDesc('allocated_quantity')
                    ->limit(50)
                    ->get();
            } elseif ($selectedExtra['label'] === 'Inventory by Location') {
                $locationRows = app(InventoryLocationOverviewService::class)
                    ->forUser($user, false)
                    ->flatMap(fn (array $item): array => collect($item['locations'])->map(fn (array $location): array => [
                        'sku' => $item['product']->sku,
                        'product' => $item['product']->name,
                        'location' => $location['name'],
                        'available' => (int) $location['available'],
                        'reserved' => (int) $location['reserved'],
                        'sellable' => (int) $location['sellable'],
                    ])->all())
                    ->take(50)->values();
            }
        }

        $inventoryOwnBalances = collect();
        $employeeInventoryView = app(EmployeeOwnedInventoryReadService::class)->isEmployeeView($user);
        if ($employeeInventoryView && $inventory instanceof LengthAwarePaginator) {
            $ids = $inventory->getCollection()->pluck('id')->all();
            if ($ids !== []) {
                $inventoryOwnBalances = app(EmployeeOwnedInventoryReadService::class)->balances($user)
                    ->whereIn('product_inventory_id', $ids)
                    ->get(['product_inventory_id', 'allocated_quantity', 'reserved_quantity'])
                    ->keyBy('product_inventory_id');
            }
        }

        return [
            'employeeInventoryView' => $employeeInventoryView,
            'inventoryHolderOptions' => $inventoryHolderOptions,
            'overviewBrandOptions' => $overviewBrandOptions,
            'movementDatesValid' => $movementDatesValid,
            'inventoryOwnBalances' => $inventoryOwnBalances,
            'quickViewInventory' => $this->loadInventoryQuickView($user, $authorization),
            'pendingExecutionRequest' => $this->pendingExecutionRequest($user),
            'pendingOwnerTransfer' => $this->pendingOwnerTransfer($user),
            'pendingSourceDecision' => $this->pendingSourceDecision($user),
            'extraPreview' => $extraPreview,
            'allocatedRows' => $allocatedRows,
            'ownershipRows' => $ownershipRows,
            'ownershipSummaries' => $ownershipSummaries,
            'ownershipMetrics' => $ownershipMetrics,
            'ownershipHolderOptions' => $ownershipHolderOptions,
            'ownershipBrandOptions' => $ownershipBrandOptions,
            'ownershipCategoryOptions' => $ownershipCategoryOptions,
            'ownershipWarehouseOptions' => $ownershipWarehouseOptions,
            'locationRows' => $locationRows,
            'overviewWarehouses' => $inventoryDashboard['warehouse_breakdown'] ?? [],
            'inventoryCards' => $inventoryCards,
            'inventoryAttention' => $inventoryAttention,
            'tabCounts' => $tabCounts,
            'moduleRecords' => $moduleRecords,
            'inventory' => $inventory,
            'recentMovements' => $recentMovements,
            'lowStockProducts' => $lowStockProducts,
            'lowStockThreshold' => $lowStockThreshold,
            'summary' => [
                'products' => $products->count(),
                'available' => $products->sum('available'),
                'reserved' => $products->sum('reserved'),
                'allocated' => $products->sum('total_owned'),
            ],
            'canSeeSummary' => $canInventory && $canLocationBalances,
            'extraModules' => $this->extraModules(),
            'links' => array_filter([
                'products' => ProductResource::canViewAny() ? ProductResource::getUrl() : null,
                'createProduct' => ProductResource::canCreate() ? ProductResource::getUrl('create') : null,
                'inventory' => InventoryOverview::canAccess() ? InventoryOverview::getUrl() : null,
                'myInventory' => ProductInventoryResource::canViewAny() ? ProductInventoryResource::getUrl() : null,
                'locations' => $canInventory && $canLocationBalances ? ProductInventoryResource::getUrl() : null,
                'requests' => StockRequestResource::canViewAny() ? StockRequestResource::getUrl() : null,
                'transfers' => StockTransferResource::canViewAny() ? StockTransferResource::getUrl() : null,
                'createTransfer' => StockTransferResource::canCreate() ? StockTransferResource::getUrl('create') : null,
                'adjustments' => StockAdjustments::canAccess() ? StockAdjustments::getUrl() : null,
                'movements' => $canSeeMovements && StockMovementResource::canViewAny() ? StockMovementResource::getUrl() : null,
            ]),
            'canViewProducts' => ProductResource::canViewAny(),
        ];
    }

    public function openInventoryQuickView(int $inventoryId): void
    {
        abort_unless(static::canAccess() && $inventoryId > 0, 403);
        $user = auth()->user();
        abort_unless($user instanceof User
            && app(InventoryAuthorization::class)->allows($user, InventoryPermission::View), 403);

        // Check record-level responsibility every time, including on the
        // action request; never trust an inventory ID sent by the browser.
        abort_unless(app(InventoryReadService::class)->inventories($user)
            ->whereKey($inventoryId)->exists(), 404);

        $this->quickViewInventoryId = $inventoryId;
    }

    public function closeInventoryQuickView(): void
    {
        $this->quickViewInventoryId = null;
    }

    #[On('workspace-stock-changed')]
    public function refreshStockCounters(): void {}

    private function loadInventoryQuickView(User $user, InventoryAuthorization $authorization): ?array
    {
        if ($this->quickViewInventoryId === null) {
            return null;
        }

        if ($this->quickViewInventoryId < 1 || ! static::canAccess()
            || ! $authorization->allows($user, InventoryPermission::View)) {
            $this->closeInventoryQuickView();

            return null;
        }

        $inventory = app(InventoryReadService::class)->inventories($user)
            ->whereKey($this->quickViewInventoryId)->first();

        if ($inventory === null) {
            $this->closeInventoryQuickView();

            return null;
        }

        // Movements have an independent grant and their own responsibility
        // scope. No financial costs or cross-employee allocations are loaded.
        $movements = $authorization->allows($user, InventoryPermission::ViewMovements)
            ? app(InventoryReadService::class)->movements($user)
                ->where('product_inventory_id', $inventory->id)
                ->latest('occurred_at')->orderByDesc('id')->limit(5)->get()
            : collect();

        $product = $inventory->product;
        $mayViewProduct = $product !== null
            && ProductResource::canViewAny()
            && ProductResource::canView($product);

        $personal = app(EmployeeOwnedInventoryReadService::class)->isEmployeeView($user);
        $ownBalance = $personal
            ? app(EmployeeOwnedInventoryReadService::class)->balances($user)
                ->where('product_inventory_id', $inventory->id)->first()
            : null;

        $reservationQuery = app(InventoryReadService::class)->reservations($user)
            ->where('product_inventory_id', $inventory->id)
            ->where('status', InventoryReservationStatus::Active);

        // Contextual responsibility is checked before exposing a reservation;
        // original allocation ownership is not an operational access grant.
        $activeReservations = $reservationQuery->with('orderItem.order')->orderByDesc('id')->limit(5)->get();
        $reservationRows = $activeReservations->map(function (InventoryReservation $reservation): array {
            $quantity = (int) $reservation->quantity;

            return [
                'reference' => 'Reservation #'.$reservation->id,
                'context' => $reservation->orderItem?->order?->reference
                    ?? ($reservation->order_item_id ? 'Sales Order Item #'.$reservation->order_item_id : 'Warehouse Reservation'),
                'quantity' => $quantity,
                'reserved_at' => $reservation->reserved_at?->format('d M Y, H:i') ?? '—',
            ];
        })->all();

        return [
            'sku' => $product?->sku ?? '—',
            'name' => $product?->name ?? '—',
            'warehouse' => $inventory->warehouse?->name ?? '—',
            'available' => $personal ? (int) ($ownBalance?->allocated_quantity ?? 0) : (int) $inventory->available_quantity,
            'reserved' => $personal ? (int) ($ownBalance?->reserved_quantity ?? 0) : (int) $inventory->reserved_quantity,
            'damaged' => $personal ? 0 : (int) $inventory->damaged_quantity,
            'personal' => $personal,
            'reservationRows' => $reservationRows,
            'movements' => $movements->map(fn ($movement): array => [
                'reference' => $movement->reference ?? ('#'.$movement->id),
                'type' => $movement->movement_type?->label() ?? 'Movement',
                'quantity' => (int) $movement->quantity,
                'date' => $movement->occurred_at?->format('d M Y, H:i') ?? '—',
            ])->all(),
            'movementsAllowed' => $authorization->allows($user, InventoryPermission::ViewMovements),
            'productUrl' => $mayViewProduct
                ? ProductResource::getUrl('view', ['record' => $product])
                : null,
        ];
    }

    /**
     * The request list remains scoped by StockRequestResource, then each
     * transactional action re-checks the request visibility and Execute grant.
     */
    public function prepareStockRequestExecution(int $requestId): void
    {
        $this->authorizedExecutableRequest($requestId);
        $this->pendingExecutionRequestId = $requestId;
    }

    public function cancelStockRequestExecution(): void
    {
        $this->pendingExecutionRequestId = null;
    }

    public function executePreparedStockRequest(): void
    {
        $requestId = $this->pendingExecutionRequestId ?? $this->completedExecutionRequestId;
        abort_unless($requestId !== null, 403);
        $request = $this->authorizedExecutableRequest($requestId, allowCompleted: true);
        $this->pendingExecutionRequestId = null;

        try {
            $execution = app(StockRequestExecutionService::class)->execute(
                $request, (string) str()->uuid(), auth()->user()
            );
            if ($execution instanceof StockRequestExecution) {
                $this->completedExecutionRequestId = $request->id;
                $this->dispatch('workspace-stock-changed');
                Notification::make()->success()->title('Stock Request executed successfully')->send();
            }
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (ValidationException $e) {
            Notification::make()->warning()->title('Stock Request execution was not completed')
                ->body(collect($e->errors())->flatten()->first() ?? 'Review the request before retrying.')->send();
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->danger()->title('Stock Request execution failed')
                ->body('Open the full request to review the issue.')->send();
        }
    }

    public function canExecuteWorkspaceRequest(StockRequest $request): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && StockRequestResource::canView($request)
            && app(StockRequestExecutionService::class)->canExecute($user, $request);
    }

    private function authorizedExecutableRequest(int $requestId, bool $allowCompleted = false): StockRequest
    {
        abort_unless(static::canAccess()
            && $requestId > 0
            && StockRequestResource::canViewAny(), 403);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $request = app(StockRequestService::class)->visibleQuery($user)
            ->whereKey($requestId)->first();
        abort_unless($request instanceof StockRequest, 404);
        abort_unless(app(StockRequestService::class)->canView($user, $request), 403);
        abort_unless(app(StockRequestExecutionService::class)->canExecute($user, $request)
            || ($allowCompleted && $request->status === StockRequestStatus::Completed
                && app(InventoryAuthorization::class)->allows($user, InventoryPermission::ExecuteStockRequests)
                && app(StockRequestService::class)->hasCompleteOperationalScope($user, $request)), 403);

        return $request;
    }

    private function pendingExecutionRequest(User $user): ?array
    {
        if ($this->pendingExecutionRequestId === null
            || ! StockRequestResource::canViewAny()) {
            return null;
        }

        $request = app(StockRequestService::class)->visibleQuery($user)
            ->whereKey($this->pendingExecutionRequestId)->first();
        if ($request === null || ! app(StockRequestService::class)->canView($user, $request)
            || ! app(StockRequestExecutionService::class)->canExecute($user, $request)) {
            $this->pendingExecutionRequestId = null;

            return null;
        }

        return [
            'reference' => $request->reference,
            'summary' => app(StockRequestExecutionService::class)->summary($request),
        ];
    }

    /**
     * Only individual source-line decisions are surfaced here. The existing
     * StockRequestApprovalService retains ownership, availability, locking,
     * idempotency, and audit enforcement.
     */
    public function prepareSourceDecision(int $requestId): void
    {
        $request = $this->authorizedApprovalRequest($requestId);
        $eligible = app(StockRequestApprovalService::class)
            ->eligiblePendingLines($request, auth()->user());

        abort_unless($eligible->isNotEmpty(), 403);

        $this->pendingSourceDecisionRequestId = $requestId;
        $this->pendingSourceDecisionLineId = null;
        $this->sourceDecision = StockRequestSourceStatus::Approved->value;
        $this->sourceApprovedQuantity = 1;
        $this->sourceDecisionNote = '';
    }

    public function cancelSourceDecision(): void
    {
        $this->pendingSourceDecisionRequestId = null;
        $this->pendingSourceDecisionLineId = null;
        $this->sourceDecisionNote = '';
    }

    public function submitSourceDecision(): void
    {
        abort_unless($this->pendingSourceDecisionRequestId !== null
            && $this->pendingSourceDecisionLineId !== null, 403);

        $request = $this->authorizedApprovalRequest($this->pendingSourceDecisionRequestId);
        $line = app(StockRequestApprovalService::class)
            ->eligiblePendingLines($request, auth()->user())
            ->firstWhere('id', $this->pendingSourceDecisionLineId);
        abort_unless($line instanceof StockRequestSourceLine, 403);
        abort_unless(in_array($this->sourceDecision, [
            StockRequestSourceStatus::Approved->value, StockRequestSourceStatus::Rejected->value,
        ], true), 403);

        $decision = StockRequestSourceStatus::from($this->sourceDecision);
        $note = trim($this->sourceDecisionNote);
        $quantity = $decision === StockRequestSourceStatus::Approved
            ? $this->sourceApprovedQuantity : null;

        try {
            app(StockRequestApprovalService::class)->decide(
                $line, $decision, $note === '' ? null : $note,
                (string) str()->uuid(), auth()->user(), $quantity
            );
            $this->cancelSourceDecision();
            Notification::make()->success()->title(
                $decision === StockRequestSourceStatus::Approved
                    ? 'Stock source approval recorded' : 'Stock source rejection recorded'
            )->send();
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (ValidationException $e) {
            Notification::make()->warning()->title('Stock source decision was not recorded')
                ->body(collect($e->errors())->flatten()->first() ?? 'Review the quantity or reason.')->send();
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->danger()->title('Stock source decision failed')
                ->body('Open the full Stock Request for details.')->send();
        }
    }

    public function canApproveWorkspaceRequest(StockRequest $request): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && StockRequestResource::canView($request)
            && app(StockRequestApprovalService::class)
                ->eligiblePendingLines($request, $user)->isNotEmpty();
    }

    private function authorizedApprovalRequest(int $requestId): StockRequest
    {
        abort_unless(static::canAccess() && $requestId > 0
            && StockRequestResource::canViewAny(), 403);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $request = app(StockRequestService::class)->visibleQuery($user)
            ->whereKey($requestId)->first();
        abort_unless($request instanceof StockRequest, 404);
        abort_unless(app(StockRequestService::class)->canView($user, $request), 403);

        return $request;
    }

    private function pendingSourceDecision(User $user): ?array
    {
        if ($this->pendingSourceDecisionRequestId === null
            || ! StockRequestResource::canViewAny()) {
            return null;
        }
        $request = app(StockRequestService::class)->visibleQuery($user)
            ->whereKey($this->pendingSourceDecisionRequestId)->first();
        if ($request === null || ! app(StockRequestService::class)->canView($user, $request)) {
            $this->cancelSourceDecision();

            return null;
        }
        $eligible = app(StockRequestApprovalService::class)
            ->eligiblePendingLines($request, $user);
        if ($eligible->isEmpty()) {
            $this->cancelSourceDecision();

            return null;
        }

        return [
            'reference' => $request->reference,
            'options' => $eligible->mapWithKeys(fn (StockRequestSourceLine $line): array => [
                $line->id => $line->item->sku.' — '.$line->source_label
                    .' — '.max(0, (int) $line->proposed_quantity - (int) $line->approved_quantity).' remaining',
            ])->all(),
        ];
    }

    /**
     * Owner-only combined approval and transfer for permanent Stock Requests.
     * Pending quantities default to ZERO, so previously approved quantities
     * never silently approve other sources.
     */
    public function prepareOwnerApproveTransfer(int $requestId): void
    {
        $request = $this->authorizedOwnerTransferRequest($requestId);
        $this->pendingOwnerTransferRequestId = $request->id;
        $this->ownerTransferSubmissionKey = (string) Str::uuid();
        $this->ownerTransferQuantities = $request->sourceLines()
            ->where('status', StockRequestSourceStatus::Pending->value)
            ->orderBy('id')->pluck('id')->mapWithKeys(fn (int $id): array => [$id => 0])->all();
    }

    public function cancelOwnerApproveTransfer(): void
    {
        $this->pendingOwnerTransferRequestId = null;
        $this->lastOwnerTransferRequestId = null;
        $this->ownerTransferSubmissionKey = null;
        $this->ownerTransferQuantities = [];
    }

    public function submitOwnerApproveTransfer(): void
    {
        $requestId = $this->pendingOwnerTransferRequestId ?? $this->lastOwnerTransferRequestId;
        abort_unless($requestId !== null && $this->ownerTransferSubmissionKey !== null, 403);
        $request = $this->authorizedOwnerTransferRequest($requestId, allowCompleted: true);
        $completed = $request->status === StockRequestStatus::Completed;
        $replay = $request->execution()->where(fn ($query) => $query->where('idempotency_key', $this->ownerTransferSubmissionKey)
            ->orWhereHas('lines', fn ($line) => $line->where('idempotency_key', $this->ownerTransferSubmissionKey)))->exists();

        // Validate every submitted source against this exact request before
        // passing it to the existing transaction/locking implementation.
        $pending = $request->sourceLines()
            ->where('status', StockRequestSourceStatus::Pending->value)
            ->get()->keyBy('id');
        $quantities = [];
        foreach ($completed || $replay ? [] : $this->ownerTransferQuantities as $lineId => $rawQuantity) {
            abort_unless(ctype_digit((string) $lineId) && $pending->has((int) $lineId), 403);
            if (filter_var($rawQuantity, FILTER_VALIDATE_INT) === false || (int) $rawQuantity < 0) {
                Notification::make()->warning()->title('Invalid approval quantity')
                    ->body('Enter a whole number of zero or more.')->send();

                return;
            }
            $line = $pending->get((int) $lineId);
            $remaining = max(0, (int) $line->proposed_quantity - (int) $line->approved_quantity);
            if ((int) $rawQuantity > $remaining) {
                Notification::make()->warning()->title('Approval exceeds requested quantity')
                    ->body('Review the remaining quantity for each source.')->send();

                return;
            }
            if ((int) $rawQuantity > 0) {
                $quantities[(int) $lineId] = (int) $rawQuantity;
            }
        }

        $alreadyApproved = $request->sourceLines()->where('approved_quantity', '>', 0)
            ->whereColumn('approved_quantity', '>', 'transferred_quantity')->exists();
        if (! $completed && ! $replay && $quantities === [] && ! $alreadyApproved) {
            Notification::make()->warning()->title('No stock selected')
                ->body('Enter a quantity for a pending source or approve stock first.')->send();

            return;
        }

        try {
            $execution = app(StockRequestExecutionService::class)->approveAndTransfer(
                $request, $this->ownerTransferSubmissionKey, auth()->user(), $quantities
            );
            if ($execution instanceof StockRequestExecution) {
                $this->lastOwnerTransferRequestId = $request->id;
                $this->pendingOwnerTransferRequestId = null;
                $this->ownerTransferQuantities = [];
                $this->dispatch('workspace-stock-changed');
                Notification::make()->success()->title('Approved stock transferred successfully')->send();
            }
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (ValidationException $e) {
            Notification::make()->warning()->title('Approve & Transfer not completed')
                ->body(collect($e->errors())->flatten()->first() ?? 'Review the request quantities.')->send();
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->danger()->title('Approve & Transfer failed')
                ->body('Open the full Stock Request for details.')->send();
        }
    }

    public function canOwnerApproveTransfer(StockRequest $request): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && StockRequestResource::canView($request)
            && app(StockRequestExecutionService::class)->canApproveAndTransfer($user, $request);
    }

    private function authorizedOwnerTransferRequest(int $requestId, bool $allowCompleted = false): StockRequest
    {
        abort_unless(static::canAccess() && $requestId > 0
            && StockRequestResource::canViewAny(), 403);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $request = app(StockRequestService::class)->visibleQuery($user)
            ->whereKey($requestId)->first();
        abort_unless($request instanceof StockRequest, 404);
        abort_unless(app(StockRequestService::class)->canView($user, $request), 403);
        abort_unless(app(StockRequestExecutionService::class)->canApproveAndTransfer($user, $request)
            || ($allowCompleted && $request->status === StockRequestStatus::Completed
                && $user->employee?->role === EmployeeRole::Owner
                && app(InventoryAuthorization::class)->allows($user, InventoryPermission::ExecuteStockRequests)
                && app(InventoryAuthorization::class)->allows($user, InventoryPermission::DecideAllStockRequestSources)
                && app(StockRequestService::class)->hasCompleteOperationalScope($user, $request)), 403);

        return $request;
    }

    private function pendingOwnerTransfer(User $user): ?array
    {
        if ($this->pendingOwnerTransferRequestId === null || ! StockRequestResource::canViewAny()) {
            return null;
        }
        $request = app(StockRequestService::class)->visibleQuery($user)
            ->whereKey($this->pendingOwnerTransferRequestId)->first();
        if ($request === null || ! app(StockRequestService::class)->canView($user, $request)
            || ! app(StockRequestExecutionService::class)->canApproveAndTransfer($user, $request)) {
            $this->cancelOwnerApproveTransfer();

            return null;
        }

        return [
            'reference' => $request->reference,
            'alreadyApproved' => $request->sourceLines()
                ->get()->sum(fn (StockRequestSourceLine $line): int => max(0, (int) $line->approved_quantity - (int) $line->transferred_quantity)),
            'lines' => $request->sourceLines()->with('item')
                ->where('status', StockRequestSourceStatus::Pending->value)->orderBy('id')->get()
                ->map(fn (StockRequestSourceLine $line): array => [
                    'id' => $line->id,
                    'label' => $line->item->sku.' — '.$line->source_label,
                    'remaining' => max(0, (int) $line->proposed_quantity - (int) $line->approved_quantity),
                ])->all(),
        ];
    }

    public static function extraDestinationLinks(): array
    {
        $links = (new static)->extraModules();

        return $links->mapWithKeys(fn (array $tab, int $index): array => [
            rtrim((string) parse_url($tab['url'], PHP_URL_PATH), '/') => static::getUrl(['tab' => 'extra', 'module' => $index]),
        ])->all();
    }

    private function extraModules(): Collection
    {
        $sequence = array_flip(['My Allocated Stock', 'Damaged Items', 'QC Pending', 'Quality Control', 'Renewed QC/Dispatch', 'Stock Ownership', 'Upgrade Components', 'Sales Configurations']);

        return collect(app(NavigationPreferenceService::class)->workspaceModuleLinks(auth()->user(), 'Inventory & Warehouse'))
            ->reject(fn (array $item): bool => in_array($item['label'], [
                'Products', 'Inventory Overview', 'My Inventory', 'Inventory by Location',
                'Stock Requests', 'Stock Transfers', 'Stock Adjustments',
                'Inventory Workspace',
            ], true))
            ->sortBy(fn (array $item): int => $sequence[str_replace(' / ', '/', $item['label'])] ?? 99)
            ->values();
    }

    public function updatedOwnershipHolderId(): void
    {
        $this->resetPage('ownership-page');
    }

    public function updatedOwnershipSearch(): void
    {
        $this->resetPage('ownership-page');
    }

    public function updatedOwnershipBrandId(): void
    {
        $this->resetPage('ownership-page');
    }

    public function updatedOwnershipCategoryId(): void
    {
        $this->resetPage('ownership-page');
    }

    public function updatedOwnershipWarehouseId(): void
    {
        $this->resetPage('ownership-page');
    }

    public function updatedOwnershipUnassignedOnly(): void
    {
        $this->resetPage('ownership-page');
    }

    public function chooseOwnershipHolder(int $accountId): void
    {
        abort_unless(static::canAccess() && StockByHolder::canAccess(), 403);
        $this->ownershipHolderId = (string) $accountId;
        $this->ownershipUnassignedOnly = false;
        $this->resetPage('ownership-page');
    }

    public function resetOwnershipFilters(): void
    {
        abort_unless(static::canAccess() && StockByHolder::canAccess(), 403);
        $this->reset(
            'ownershipHolderId', 'ownershipSearch', 'ownershipBrandId',
            'ownershipCategoryId', 'ownershipWarehouseId', 'ownershipUnassignedOnly'
        );
        $this->resetPage('ownership-page');
    }

    public function selectExtraModule(int $index): void
    {
        abort_unless(static::canAccess() && $this->extraModules()->has($index), 403);
        $this->activeTab = 'extra';
        $this->activeExtraModule = $index;
    }

    public function setTab(string $tab): void
    {
        $tab = $tab === 'inventory' ? 'locations' : $tab;
        // Both clicks and refresh restoration enforce the same access rules.
        abort_unless($this->isPermittedWorkspaceTab($tab), 403);

        $this->activeTab = $tab;
        $this->activeExtraModule = null;
        $this->resetPage('inventory-page');
        $this->resetPage('module-page');
    }

    private function isPermittedWorkspaceTab(string $tab): bool
    {
        if (! static::canAccess()) {
            return false;
        }

        if ($tab === 'overview') {
            return true;
        }

        $user = auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        return match ($tab) {
            'products' => ProductResource::canViewAny(),
            'inventory' => InventoryOverview::canAccess(),
            'locations' => app(InventoryAuthorization::class)->allows($user, InventoryPermission::View)
                && app(InventoryAuthorization::class)->allows($user, InventoryPermission::ViewLocationBalances),
            'myInventory' => ProductInventoryResource::canViewAny(),
            'requests' => StockRequestResource::canViewAny(),
            'transfers' => StockTransferResource::canViewAny(),
            'adjustments' => StockAdjustments::canAccess(),
            default => false,
        };
    }

    public function setMovementPeriod(string $period): void
    {
        abort_unless(static::canAccess() && $this->activeTab === 'overview'
            && app(InventoryAuthorization::class)->allows(auth()->user(), InventoryPermission::ViewMovements)
            && in_array($period, ['today', 'week', 'month', 'all'], true), 403);
        $today = now(app(BusinessTimezone::class)->name());
        $this->movementFrom = match ($period) {
            'today' => $today->toDateString(),
            'week' => $today->copy()->startOfWeek()->toDateString(),
            'month' => $today->copy()->startOfMonth()->toDateString(),
            default => '',
        };
        $this->movementTo = $period === 'all' ? '' : $today->toDateString();
    }

    public function updatedInventoryBrandFilter(): void
    {
        $this->resetPage('inventory-page');
    }

    public function updatedInventoryHolderFilter(): void
    {
        $this->resetPage('inventory-page');
    }

    public function updatedInventoryStockFilter(): void
    {
        $this->resetPage('inventory-page');
    }

    public function updatedSearch(): void
    {
        $this->resetPage('inventory-page');
    }

    public function updatedProductSearch(): void
    {
        $this->resetPage('module-page');
    }

    public function updatedMyInventorySearch(): void
    {
        $this->resetPage('module-page');
    }

    public function clearMyInventorySearch(): void
    {
        abort_unless(static::canAccess() && ProductInventoryResource::canViewAny(), 403);
        $this->myInventorySearch = '';
        $this->resetPage('module-page');
    }
}
