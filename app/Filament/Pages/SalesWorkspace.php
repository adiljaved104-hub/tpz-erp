<?php

namespace App\Filament\Pages;

use App\Actions\Orders\ReserveDraftOrder;
use App\Actions\Orders\SaveAsShippedOrder;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Enums\InventoryReservationStatus;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\QcPermission;
use App\Enums\QuotationDocumentType;
use App\Enums\QuotationPermission;
use App\Enums\QuotationStatus;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesPermission;
use App\Exceptions\InvalidOrderTransitionException;
use App\Exceptions\InventoryInvariantException;
use App\Exceptions\SupplierDirectShippingAuthorizationException;
use App\Filament\Actions\GenerateMarketplaceInvoiceAction;
use App\Filament\Concerns\CreatesWorkspaceSalesDocuments;
use App\Filament\Concerns\OpensWorkspaceRecordDialog;
use App\Filament\Pages\Inventory\RenewedQcWorkQueue;
use App\Filament\Resources\InventoryReservations\InventoryReservationResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Filament\Resources\Quotations\QuotationResource;
use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;
use App\Livewire\Workspaces\Records\EmbeddedViewOrder;
use App\Livewire\Workspaces\Records\EmbeddedViewWebSalesOrder;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\QcAuthorization;
use App\Services\Authorization\QuotationAuthorization;
use App\Services\Authorization\WebSalesAuthorization;
use App\Services\BusinessTimezone;
use App\Services\Dashboard\DashboardTrendSeries;
use App\Services\Dashboard\ErpDashboardService;
use App\Services\Inventory\InventoryReadService;
use App\Services\Inventory\SalesReservationService;
use App\Services\Invoices\MarketplaceOrderInvoiceService;
use App\Services\Navigation\NavigationPreferenceService;
use App\Services\Navigation\WorkspaceRecordPreviewService;
use App\Services\Orders\OrderAmendmentService;
use App\Services\Orders\OrderFulfillmentLocationService;
use App\Services\Orders\OrderReadService;
use App\Services\Orders\OrderReservationReleaseService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderShipmentStockCorrectionService;
use App\Services\Orders\SalesOrderQueryService;
use App\Services\Orders\WebSalesReadService;
use App\Services\Orders\WebSalesService;
use App\Services\Qc\RenewedQcDispatchService;
use App\Services\Quotations\QuotationService;
use App\Support\NativeQuotationFormLayout;
use App\Support\SalesOverviewCharts;
use App\Support\WorkspaceCsvDownload;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalesWorkspace extends Page
{
    use CreatesWorkspaceSalesDocuments;
    use OpensWorkspaceRecordDialog;
    use WithPagination;

    protected string $view = 'filament.pages.sales-workspace';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static ?string $navigationLabel = 'Sales';

    protected static ?string $slug = 'sales-workspace';

    protected static ?int $navigationSort = 0;

    #[Url(as: 'tab')]
    public string $activeTab = 'overview';

    public ?int $activeExtraModule = null;

    #[Url(as: 'module', except: '')]
    public string $selectedModule = '';

    #[Url(as: 'status')]
    public string $status = 'all';

    #[Url(as: 'created')]
    public int $createdRecordId = 0;

    #[Url(as: 'search')]
    public string $search = '';

    public string $customer = '';

    public string $channel = '';

    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    #[Url(as: 'platformFilter')]
    public string $platformFilter = '';

    #[Url(as: 'handlerFilter')]
    public string $handlerFilter = '';

    public string $brandFilter = '';

    public string $conditionFilter = '';

    public string $qcFilter = '';

    public string $quotationSearch = '';

    public string $quotationType = '';

    public string $quotationStatus = '';

    public string $quotationCustomer = '';

    public function canExportSalesPage(): bool
    {
        return static::canAccess() && in_array($this->activeTab, ['orders', 'webSales'], true)
            && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::Export)
            && ($this->activeTab === 'orders'
                ? app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::View)
                : app(WebSalesAuthorization::class)->allows(auth()->user(), WebSalesPermission::View));
    }

    public function exportSalesPage(): StreamedResponse
    {
        abort_unless($this->canExportSalesPage(), 403);
        $web = $this->activeTab === 'webSales';
        $data = $this->getViewData();
        $values = $data[$web ? 'canSeeWebSalesValues' : 'canSeeOrderValues'];
        $rows = collect($data[$web ? 'webSales' : 'orders']->items())
            ->filter(fn ($record) => app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::Export, $record))
            ->map(fn ($record) => [$record->reference, $record->order_date?->toDateString(), $record->status->value,
                ...($values ? [($web
                    ? app(WebSalesAuthorization::class)->allows(auth()->user(), WebSalesPermission::ViewRevenue, $record)
                    : app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $record)) ? $record->grand_total : null] : [])])->all();

        return WorkspaceCsvDownload::make($web ? 'web-sales-current-page.csv' : 'sales-orders-current-page.csv',
            ['Reference', 'Order Date', 'Status', ...($values ? ['Total (AED)'] : [])], $rows);
    }

    public function exportQuotationPage(): StreamedResponse
    {
        abort_unless(static::canAccess() && $this->activeTab === 'quotations' && QuotationResource::allowed(QuotationPermission::Export), 403);
        $rows = collect($this->getViewData()['quotations']->items())->filter(fn ($record) => QuotationResource::canView($record) && QuotationResource::allowed(QuotationPermission::Export, $record))
            ->map(fn ($record) => [$record->reference, $record->customer_name, $record->document_type?->label(), $record->quotation_date?->toDateString(), $record->valid_until?->toDateString(), $record->grand_total, $record->effectiveStatus()->label()])->all();

        return WorkspaceCsvDownload::make('quotations-current-page.csv', ['Reference', 'Customer', 'Document Type', 'Date', 'Valid Until', 'Total (AED)', 'Status'], $rows);
    }

    // Only an ID and a module type live in Livewire state. Every render
    // reloads the requested record through its existing responsibility-scoped
    // read service, so stale or tampered IDs cannot disclose data.
    public ?int $quickViewOrderId = null;

    public ?string $quickViewOrderType = null;

    public bool $confirmQuickViewReserve = false;

    public ?string $pendingWebSaleOperation = null;

    public string $webSaleCancellationReason = '';

    public string $webSaleQcOverrideReason = '';

    #[Locked]
    public ?string $webSaleQcOverrideKey = null;

    /**
     * Reuses the exact full Sales Order form fields, product search and
     * existing draft and shipped order services; stock reservation is separate.
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->workspaceRecordDialogAction(),
            GenerateMarketplaceInvoiceAction::make(),
            $this->createWorkspaceWebSaleAction(),
            Action::make('createWorkspaceQuotation')
                ->label('Create Quotation / Proforma')
                ->modalHeading('Create Quotation / Proforma Invoice')
                ->modalDescription('Uses the existing quotation workflow. No stock hold, shipment, Tax Invoice or payment is created.')
                ->modalWidth('6xl')
                ->model(Quotation::class)
                ->visible(fn (): bool => static::canAccess() && QuotationResource::canCreate())
                ->authorize(fn (): bool => static::canAccess() && QuotationResource::canCreate())
                ->schema(fn (Schema $schema): Schema => NativeQuotationFormLayout::configure(QuotationResource::form($schema)))
                ->action(function (array $data): void {
                    abort_unless(static::canAccess() && QuotationResource::canCreate(), 403);
                    $quotation = app(QuotationService::class)->create($data, auth()->user());
                    $this->activeTab = 'quotations';
                    $this->resetPage('quotation-page');
                    Notification::make()->success()->title($quotation->document_type->label().' created')
                        ->body($quotation->reference)->send();
                }),
            $this->createWorkspaceTaxInvoiceAction(),
            Action::make('correctShippedOrder')
                ->label('Post-Shipment Correction')
                ->modalHeading('Audited Post-Shipment Correction')
                ->modalDescription('Only documentary date, external order reference, corrected fulfillment location and authorized selling prices may change. Original shipment, products, quantities, allocations and COGS remain unchanged.')
                ->modalWidth('5xl')
                ->modalSubmitActionLabel('Confirm Correction')
                ->fillForm(function (array $arguments): array {
                    $order = $this->authorizedWorkspaceShippedOrder((int) ($arguments['orderId'] ?? 0));
                    $priceAllowed = app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $order)
                        && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::EditSellingPrice, $order);

                    return [
                        'order_date' => $order->order_date?->format('Y-m-d'),
                        'warehouse_id' => app(OrderAmendmentService::class)->correctedWarehouseId($order) ?? $order->warehouse_id,
                        'external_order_number' => $order->external_order_number,
                        'items' => $priceAllowed ? $order->items()->orderBy('line_number')->get()->map(fn ($item): array => [
                            'id' => $item->id, 'product' => $item->sku.' · '.$item->product_name,
                            'selling_price' => $item->selling_price,
                        ])->all() : [],
                        'idempotency_key' => (string) Str::uuid(),
                    ];
                })
                ->schema([
                    Hidden::make('idempotency_key'),
                    DatePicker::make('order_date')->label('Corrected Order Date')->required(),
                    Select::make('warehouse_id')->label('Corrected Warehouse (documentary only)')
                        ->helperText('For a wrong stock deduction, open the order and use Correct Shipment Stock Warehouse.')
                        ->options(function (array $arguments): array {
                            $order = $this->authorizedWorkspaceShippedOrder((int) ($arguments['orderId'] ?? 0));

                            return app(OrderFulfillmentLocationService::class)->options($order->marketplace_platform_id);
                        })->required()->searchable(),
                    TextInput::make('external_order_number')->label('External Order Number')->maxLength(255),
                    Repeater::make('items')->label('Selling Prices (products and quantities locked)')
                        ->visible(fn (array $arguments): bool => $this->workspaceCanEditOrderPrice((int) ($arguments['orderId'] ?? 0)))
                        ->schema([
                            Hidden::make('id'),
                            TextInput::make('product')->label('Product')->disabled()->dehydrated(false),
                            TextInput::make('selling_price')->label('Selling Price (AED)')->numeric()->minValue(0)->required(),
                        ])->addable(false)->deletable(false)->reorderable(false),
                    Textarea::make('reason')->label('Reason for correction')->required()->minLength(5)->maxLength(2000),
                ])
                ->action(function (array $data, array $arguments): void {
                    $order = $this->authorizedWorkspaceShippedOrder((int) ($arguments['orderId'] ?? 0));
                    app(OrderAmendmentService::class)->correctShipped($order, $data, auth()->user());
                    Notification::make()->success()->title('Post-shipment correction recorded')->send();
                }),
            Action::make('createSalesReservation')
                ->label('Sales Reservation')
                ->modalHeading('Sales Reservation')
                ->modalWidth('7xl')
                ->extraModalWindowAttributes(['class' => 'tpz-sales-entry-modal tpz-b74-sales-order-modal'])
                ->modalDescription('Hold the selected stock at this warehouse. Convert the reservation to an order when ready.')
                ->modalSubmitActionLabel('Save Reservation')
                ->schema(OrderForm::components(reservation: true))
                ->authorize(fn (): bool => self::canCreateSalesReservation())
                ->action(function (array $data, Schema $schema): void {
                    abort_unless(self::canCreateSalesReservation(), 403);
                    try {
                        $reservation = app(SalesReservationService::class)->create(self::workspaceOrderData($data), auth()->user());
                    } catch (ValidationException $exception) {
                        OrderForm::surfaceCreationValidation($this, $schema, $exception);
                        throw (new Halt)->rollBackDatabaseTransaction();
                    } catch (InventoryInvariantException $exception) {
                        OrderForm::surfaceCreationValidation($this, $schema, ValidationException::withMessages(['items' => $exception->getMessage()]));
                        throw (new Halt)->rollBackDatabaseTransaction();
                    }

                    $this->setTab('reservations');
                    $this->dispatch('workspace-stock-changed');
                    Notification::make()->success()->title('Sales Reservation saved')->body($reservation->reference)->send();
                }),
            Action::make('createSalesOrder')
                ->label('Create Sales Order')
                ->modalHeading('Create Sales Order')
                ->modalWidth('7xl')
                ->extraModalWindowAttributes(['class' => 'tpz-sales-entry-modal tpz-b74-sales-order-modal'])
                ->schema(OrderForm::components())
                ->visible(fn (): bool => OrderResource::canCreate())
                ->modalSubmitAction(false)
                ->extraModalFooterActions(fn (Action $action): array => [
                    ...(auth()->user() instanceof User
                        && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::Fulfill)
                        && ! OrderForm::containsRenewed($this->getMountedActionSchema()?->getRawState()['items'] ?? [])
                            ? [$action->makeModalSubmitAction('saveAsShipped', arguments: ['mode' => 'shipped'])
                                ->label('Save as Shipped')->color('success')]
                            : []),
                    ...(OrderForm::eligibleQcOverride((array) ($this->getMountedActionSchema()?->getRawState() ?? []), auth()->user())
                        ? [$action->makeModalSubmitAction('saveDirectShipQcOverride', arguments: ['mode' => 'qc_override'])
                            ->label('Save as Shipped (QC Override)')->color('warning')] : []),
                    ...(OrderForm::containsRenewed($this->getMountedActionSchema()?->getRawState()['items'] ?? []) && InventoryReservationResource::canViewAny()
                        ? [Action::make('stockReservations')->label('Stock Reservations')->url(InventoryReservationResource::getUrl())] : []),
                    ...(OrderForm::containsRenewed($this->getMountedActionSchema()?->getRawState()['items'] ?? []) && RenewedQcWorkQueue::canAccess()
                        ? [Action::make('qcDispatch')->label('QC Pending Dispatch')->url(RenewedQcWorkQueue::getUrl())] : []),
                ])
                ->action(function (array $data, array $arguments, Schema $schema): void {
                    try {
                        abort_unless(OrderResource::canCreate(), 403);
                        $user = auth()->user();
                        abort_unless($user instanceof User, 403);
                        $mode = $arguments['mode'] ?? 'shipped';
                        abort_unless(in_array($mode, ['shipped', 'qc_override'], true), 403);
                        abort_unless(app(OrderAuthorization::class)->allows($user, OrderPermission::Fulfill), 403);
                        if ($mode === 'shipped' && OrderForm::containsRenewed($data['items'] ?? [])) {
                            throw ValidationException::withMessages(['items' => 'Use Stock Reservations and QC Pending Dispatch for renewed products.']);
                        }
                        if ($mode === 'shipped' && ! ($data['confirm_physical_shipment'] ?? false)) {
                            throw ValidationException::withMessages([
                                'confirm_physical_shipment' => 'Confirm that all products have physically left the warehouse before posting shipment.',
                            ]);
                        }

                        $dto = self::workspaceOrderData($data);

                        OrderForm::validateCreationStockSources($dto, $user, true);

                        $order = match ($mode) {
                            'shipped' => app(SaveAsShippedOrder::class)->handle($dto, $user),
                            'qc_override' => app(OrderService::class)->saveAndDirectShipRenewed($dto, $user, (string) ($data['qc_override_reason'] ?? ''), (bool) ($data['confirm_qc_override'] ?? false)),
                        };

                        // Stay in the current Sales Workspace section after saving.
                        // Do not force employees into the complete Sales Orders list.
                        // Refresh the orders pagination only when already viewing that tab.
                        if ($this->activeTab === 'orders') {
                            $this->resetPage('sales-page');
                        }
                        Notification::make()->success()->title(match ($mode) {
                            'shipped' => 'Sales Order created and shipped',
                            'qc_override' => 'Shipped (QC Override)',
                        })->body($order->reference)
                            ->actions([Action::make('openOrder')->label('Open Sales Order')->url(OrderResource::getUrl('view', ['record' => $order]))])->send();
                    } catch (ValidationException $exception) {
                        OrderForm::surfaceCreationValidation($this, $schema, $exception);
                        throw (new Halt)->rollBackDatabaseTransaction();
                    } catch (InvalidOrderTransitionException|InventoryInvariantException $exception) {
                        OrderForm::surfaceCreationValidation($this, $schema, ValidationException::withMessages(['items' => $exception->getMessage()]));
                        throw (new Halt)->rollBackDatabaseTransaction();
                    }
                }),
        ];
    }

    public function workspaceCanCorrectShipped(Order $order): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && app(OrderAmendmentService::class)->canCorrectShipped($order, $user);
    }

    private function workspaceCanEditOrderPrice(int $id): bool
    {
        $order = $this->authorizedWorkspaceShippedOrder($id);

        return app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $order)
            && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::EditSellingPrice, $order);
    }

    private function authorizedWorkspaceShippedOrder(int $id): Order
    {
        abort_unless(static::canAccess() && $id > 0, 403);
        $user = auth()->user();
        abort_unless($user instanceof User
            && app(OrderAuthorization::class)->allows($user, OrderPermission::View), 403);
        $order = app(OrderReadService::class)->standardOrders($user)->whereKey($id)->first();
        abort_unless($order instanceof Order, 404);
        abort_unless(app(OrderAmendmentService::class)->canCorrectShipped($order, $user), 403);

        return $order;
    }

    private static function workspaceOrderData(array $data): SaveAndReserveOrderData
    {
        $items = collect($data['items'] ?? [])->values()->map(fn (array $item): OrderItemData => new OrderItemData(
            productId: (int) $item['product_id'],
            quantity: (int) $item['quantity'],
            sellingPrice: (string) $item['selling_price'],
            discountTotal: (string) ($item['discount_total'] ?? '0.00'),
            vatRate: (string) ($item['vat_rate'] ?? '0.0000'),
            notes: $item['notes'] ?? null,
            salesConfigurationId: filled($item['sales_configuration_id'] ?? null) ? (int) $item['sales_configuration_id'] : null,
            upgradeRecipeId: filled($item['upgrade_recipe_id'] ?? null) ? (int) $item['upgrade_recipe_id'] : null,
            allocationSources: self::workspaceAllocationSources($item['allocation_sources'] ?? []),
            invoiceDescription: $item['invoice_description'] ?? null,
        ))->all();

        return new SaveAndReserveOrderData(
            warehouseId: (int) $data['warehouse_id'],
            platformId: filled($data['marketplace_platform_id'] ?? null) ? (int) $data['marketplace_platform_id'] : null,
            externalOrderNumber: $data['external_order_number'] ?? null,
            orderDate: (string) $data['order_date'],
            handledByEmployeeId: filled($data['handled_by_employee_id'] ?? null) ? (int) $data['handled_by_employee_id'] : null,
            notes: $data['notes'] ?? null,
            items: $items,
            idempotencyKey: (string) $data['idempotency_key'],
            invoiceCustomerName: $data['invoice_customer_name'] ?? null,
            invoiceCustomerAddress: $data['invoice_customer_address'] ?? null,
            invoiceCustomerTrn: $data['invoice_customer_trn'] ?? null,
        );
    }

    private static function workspaceAllocationSources(array $rows): ?array
    {
        $sources = collect($rows)
            ->filter(fn ($row): bool => is_array($row) && filled($row['account_id'] ?? null) && (int) ($row['quantity'] ?? 0) > 0)
            ->mapWithKeys(fn (array $row): array => [(int) $row['account_id'] => (int) $row['quantity']])->all();

        return $sources === [] ? null : $sources;
    }

    public static function canCreateSalesReservation(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && self::canAccess() && app(SalesReservationService::class)->canCreate($actor);
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && app(NavigationPreferenceService::class)->workspaceModeEnabled($user)
            && (app(OrderAuthorization::class)->allows($user, OrderPermission::View)
                || app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::View)
                || app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::Dashboard)
                || app(QuotationAuthorization::class)->allows($user, QuotationPermission::View));
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $module = $this->selectedModule;
        if (is_string($module) && $module !== '') {
            $index = $this->extraModules()->search(fn (array $link): bool => basename((string) parse_url($link['url'], PHP_URL_PATH)) === $module);
            abort_if($index === false, 403);
            $this->selectExtraModule($index);
        } elseif ($this->activeTab !== 'overview') {
            $this->setTab($this->activeTab);
        }
    }

    protected function getViewData(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $canOrders = app(OrderAuthorization::class)->allows($user, OrderPermission::View);
        $canWebSales = app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::View);
        $canQuotations = app(QuotationAuthorization::class)->allows($user, QuotationPermission::View);
        $canDashboard = app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::Dashboard);

        // Always start with the existing responsibility-scoped read services.
        $ordersQuery = $canOrders ? app(OrderReadService::class)->standardOrders($user) : null;
        $webSalesQuery = $canWebSales ? app(WebSalesReadService::class)->orders($user) : null;
        if ($this->createdRecordId > 0) {
            $ordersQuery?->orderByRaw('CASE WHEN orders.id = ? THEN 0 ELSE 1 END', [$this->createdRecordId]);
            $webSalesQuery?->orderByRaw('CASE WHEN orders.id = ? THEN 0 ELSE 1 END', [$this->createdRecordId]);
        }

        $canReserveStock = app(InventoryAuthorization::class)->allows($user, InventoryPermission::View)
            && app(InventoryAuthorization::class)->allows($user, InventoryPermission::ViewLocationBalances)
            && app(InventoryAuthorization::class)->allows($user, InventoryPermission::Reserve);

        // Quantities are operational data; selling amounts retain their
        // independent Access Control gates inside the existing read services.
        $ordersQuery?->withCount('items')->withSum('items as total_units', 'ordered_quantity');

        foreach ([$ordersQuery, $webSalesQuery] as $query) {
            if ($query === null) {
                continue;
            }

            if ($this->status === 'shipped') {
                $query->where('orders.status', 'fulfilled')->whereNull('orders.delivered_at');
            } elseif ($this->status === 'delivered') {
                $query->where('orders.status', '!=', 'cancelled')->whereNotNull('orders.delivered_at');
            } elseif ($this->status === 'pending') {
                $query->whereNotIn('orders.status', ['fulfilled', 'cancelled']);
            } elseif ($this->status === 'returns') {
                $query->whereHas('customerReturns');
            } elseif ($this->status !== 'all' && in_array($this->status, array_column(OrderStatus::cases(), 'value'), true)) {
                $query->where('orders.status', $this->status);
            }
            if (trim($this->search) !== '') {
                app(SalesOrderQueryService::class)->search($query, $this->search);
            }
        }

        if ($ordersQuery !== null) {
            app(SalesOrderQueryService::class)->filters($ordersQuery, $user, ['platform' => $this->platformFilter, 'handler' => $this->handlerFilter,
                'brand' => $this->brandFilter, 'condition' => $this->conditionFilter, 'qc' => $this->qcFilter]);
        }

        if ($webSalesQuery !== null && $this->channel !== '' && in_array($this->channel, array_column(WebSalesChannel::cases(), 'value'), true)) {
            $webSalesQuery->where('orders.web_sales_channel', $this->channel);
        }
        if (trim($this->customer) !== '') {
            $needle = addcslashes(trim($this->customer), '%_\\\\');
            // Web Sales has a customer name on orders; ordinary Sales Orders
            // do not share the same denormalized customer-name field.
            if ($webSalesQuery !== null) {
                $webSalesQuery->where('orders.customer_name', 'like', '%'.$needle.'%');
            }
        }

        // Clone the same filtered, authorized queries before adding the selected date range.
        $previousOrders = $ordersQuery === null ? null : clone $ordersQuery;
        $previousWebSales = $webSalesQuery === null ? null : clone $webSalesQuery;
        foreach ([$ordersQuery, $webSalesQuery] as $query) {
            if ($query !== null) {
                $this->applyOverviewDates($query, 'orders.order_date');
            }
        }

        $salesModuleMetrics = [];
        $metricQuery = match ($this->activeTab) {
            'orders' => $ordersQuery, 'webSales' => $webSalesQuery, default => null,
        };
        if ($metricQuery !== null) {
            $canSeeValue = $this->activeTab === 'orders'
                ? app(OrderAuthorization::class)->allows($user, OrderPermission::ViewSellingPrice)
                : app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::ViewRevenue);
            $counts = (clone $metricQuery)->reorder()->toBase()->select([])->selectRaw(
                "COUNT(*) AS total, SUM(CASE WHEN orders.status = 'fulfilled' THEN 1 ELSE 0 END) AS fulfilled, SUM(CASE WHEN orders.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled, SUM(CASE WHEN orders.status NOT IN ('fulfilled','cancelled') THEN 1 ELSE 0 END) AS pending"
                .($this->activeTab === 'webSales' ? ", SUM(CASE WHEN orders.status = 'fulfilled' AND orders.delivered_at IS NULL THEN 1 ELSE 0 END) AS shipped, SUM(CASE WHEN orders.status != 'cancelled' AND orders.delivered_at IS NOT NULL THEN 1 ELSE 0 END) AS delivered" : '')
                .($canSeeValue ? ', SUM(orders.grand_total) AS value' : ''),
            )->first();
            $metricDefinitions = $this->activeTab === 'webSales'
                ? [['Total Web Sales', 'total', 'all', 'blue'], ['Delivered', 'delivered', 'delivered', 'green'], ['Shipped', 'shipped', 'shipped', 'blue'], ['Pending / Reserved', 'pending', 'pending', 'amber']]
                : [['Total Orders', 'total', 'all', 'blue'], ['Fulfilled', 'fulfilled', 'fulfilled', 'green'], ['Pending / Reserved', 'pending', 'pending', 'amber'], ['Cancelled', 'cancelled', 'cancelled', 'danger']];
            foreach ($metricDefinitions as [$label, $key, $filter, $tone]) {
                $salesModuleMetrics[] = compact('label', 'filter', 'tone') + ['value' => number_format($counts->{$key} ?? 0)];
            }
            $salesModuleMetrics[] = ['label' => 'Orders with Returns', 'filter' => 'returns', 'tone' => 'violet',
                'value' => number_format((clone $metricQuery)->whereHas('customerReturns')->count())];
            if ($canSeeValue) {
                $salesModuleMetrics[] = ['label' => 'Total Sales Value', 'filter' => 'all', 'tone' => 'blue', 'value' => 'AED '.number_format((float) ($counts->value ?? 0), 2)];
            }
        }

        $overviewSalesValue = null;
        if ($this->activeTab === 'overview' && $user->employee?->role === EmployeeRole::Owner
            && $ordersQuery !== null && $webSalesQuery !== null
            && app(OrderAuthorization::class)->allows($user, OrderPermission::ViewSellingPrice)
            && app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::ViewRevenue)) {
            // Fulfilled order totals only, using the same channel and date scopes as the overview.
            $overviewSalesValue = bcadd(
                (string) (clone $ordersQuery)->where('orders.status', OrderStatus::Fulfilled)->sum('orders.grand_total'),
                (string) (clone $webSalesQuery)->where('orders.status', OrderStatus::Fulfilled)->sum('orders.grand_total'),
                2,
            );
        }

        // Pagination executes against the pre-existing responsibility-scoped queries.
        // Explicit page names prevent Sales and Web Sales from interfering with one another.
        // Only paginate the table currently visible (or both on Overview,
        // which uses their first rows for recent updates). Inactive modules
        // retain permission-scoped counts without loading their record pages.
        if (in_array($this->activeTab, ['overview', 'orders'], true)) {
            $ordersQuery?->with(['platform:id,name,status,automatic_tax_invoice_enabled', 'handledBy:id,name']);
        }
        if (in_array($this->activeTab, ['overview', 'webSales'], true)) {
            $webSalesQuery?->with(['platform:id,name', 'handledBy:id,name', 'items:id,order_id,product_id,sku,product_name,ordered_quantity']);
        }
        $orders = $ordersQuery !== null && in_array($this->activeTab, ['overview', 'orders'], true)
            ? $ordersQuery->with('items:id,order_id,product_id,product_name,sku,ordered_quantity')->latest('orders.created_at')->orderByDesc('orders.id')->paginate(10, pageName: 'sales-page')
            : collect();
        $webSales = $webSalesQuery !== null && in_array($this->activeTab, ['overview', 'webSales'], true)
            ? $webSalesQuery->latest('orders.created_at')->orderByDesc('orders.id')->paginate(10, pageName: 'web-sales-page')
            : collect();

        $quotations = collect();
        $quotationMetrics = [];
        $quotationCustomers = [];
        if ($canQuotations && $this->activeTab === 'quotations') {
            $quotationQuery = QuotationResource::getEloquentQuery()->with('salesperson:id,name');
            $quotationCustomers = (clone $quotationQuery)->reorder()->whereNotNull('customer_name')->distinct()->orderBy('customer_name')->limit(200)->pluck('customer_name')->all();
            if (trim($this->quotationCustomer) !== '') {
                $quotationQuery->where('customer_name', mb_substr($this->quotationCustomer, 0, 190));
            }
            $this->applyOverviewDates($quotationQuery, 'quotation_date');
            $needle = mb_substr(trim($this->quotationSearch), 0, 200);
            if ($needle !== '') {
                $needle = addcslashes($needle, '%_\\');
                $quotationQuery->where(fn (Builder $query) => $query
                    ->where('reference', 'like', '%'.$needle.'%')
                    ->orWhere('customer_name', 'like', '%'.$needle.'%')
                    ->orWhere('customer_company', 'like', '%'.$needle.'%')
                    ->orWhere('external_reference', 'like', '%'.$needle.'%')
                    ->orWhereHas('items', fn (Builder $items) => $items
                        ->where('description', 'like', '%'.$needle.'%')->orWhere('sku', 'like', '%'.$needle.'%')));
            }
            if (in_array($this->quotationType, array_column(QuotationDocumentType::cases(), 'value'), true)) {
                $quotationQuery->where('document_type', $this->quotationType);
            }
            if ($this->quotationStatus === 'expired') {
                $quotationQuery->effectivelyExpired();
            } elseif (in_array($this->quotationStatus, array_column(QuotationStatus::cases(), 'value'), true)) {
                $quotationQuery->where('status', $this->quotationStatus);
                if (in_array($this->quotationStatus, ['draft', 'sent'], true)) {
                    $quotationQuery->whereDate('valid_until', '>=', today());
                }
            }
            $today = today()->toDateString();
            $quoteCounts = (clone $quotationQuery)->reorder()->toBase()->select([])->selectRaw(
                "COUNT(*) AS total, SUM(CASE WHEN status = 'draft' AND valid_until >= ? THEN 1 ELSE 0 END) AS draft, SUM(CASE WHEN status = 'sent' AND valid_until >= ? THEN 1 ELSE 0 END) AS sent, SUM(CASE WHEN status = 'accepted' THEN 1 ELSE 0 END) AS accepted, SUM(CASE WHEN status IN ('draft','sent') AND valid_until < ? THEN 1 ELSE 0 END) AS expired",
                [$today, $today, $today],
            )->first();
            foreach ([['Total Quotations', 'total', '', 'blue'], ['Draft', 'draft', 'draft', 'amber'], ['Sent', 'sent', 'sent', 'blue'], ['Accepted', 'accepted', 'accepted', 'green'], ['Expired', 'expired', 'expired', 'danger']] as [$label, $key, $filter, $tone]) {
                $quotationMetrics[] = compact('label', 'filter', 'tone') + ['value' => number_format($quoteCounts->{$key} ?? 0)];
            }
            $quotations = $quotationQuery->latest('created_at')->orderByDesc('id')->paginate(10, pageName: 'quotation-page');
        }

        $salesCounts = [];
        $salesReservations = null;
        if ($this->activeTab === 'overview' && $canOrders && app(InventoryAuthorization::class)->allows($user, InventoryPermission::View)) {
            $salesReservations = app(InventoryReadService::class)->salesReservations($user);
            $salesCounts['reservations'] = (clone $salesReservations)->where('status', InventoryReservationStatus::Active)->count()
                + app(SalesReservationService::class)->visible($user)->inStockStatus(InventoryReservationStatus::Active)->count();
        }
        if ($canOrders) {
            $salesCounts['orders'] = $orders instanceof LengthAwarePaginator
                ? $orders->total() : ($ordersQuery?->count() ?? 0);
        }
        if ($canWebSales) {
            $salesCounts['webSales'] = $webSales instanceof LengthAwarePaginator
                ? $webSales->total() : ($webSalesQuery?->count() ?? 0);
        }
        if ($canQuotations) {
            $query = QuotationResource::getEloquentQuery();
            if ($this->activeTab === 'overview') {
                $this->applyOverviewDates($query, 'quotation_date');
            }
            $salesCounts['quotations'] = $query->count();
        }
        if (TaxInvoiceResource::canViewAny()) {
            $query = TaxInvoiceResource::getEloquentQuery();
            if ($this->activeTab === 'overview') {
                $this->applyOverviewDates($query, 'invoice_date');
            }
            $salesCounts['taxInvoices'] = $query->count();
        }

        $salesTrends = [];
        $salesTrendSeries = [];
        if ($this->activeTab === 'overview' && $this->validOverviewDates() && $this->from !== '' && $this->to !== '') {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $this->from);
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $this->to);
            $days = (int) $start->diffInDays($end) + 1;
            $previousStart = $start->subDays($days)->toDateString();
            $previousEnd = $start->subDay()->toDateString();
            $comparison = [
                'orders' => [$previousOrders, 'orders.order_date'],
                'webSales' => [$previousWebSales, 'orders.order_date'],
                'quotations' => [$canQuotations ? QuotationResource::getEloquentQuery() : null, 'quotation_date'],
                'taxInvoices' => [TaxInvoiceResource::canViewAny() ? TaxInvoiceResource::getEloquentQuery() : null, 'invoice_date'],
            ];
            foreach ($comparison as $key => [$query, $column]) {
                if ($query === null || ! isset($salesCounts[$key])) {
                    continue;
                }

                $summary = app(DashboardTrendSeries::class)->summarize($query, $column, $start, $end->addDay(), dateOnly: true);
                $salesTrends[$key] = $summary['trend']['label'];
                $salesTrendSeries[$key] = $summary;
            }
            if ($overviewSalesValue !== null && $previousOrders !== null && $previousWebSales !== null) {
                $previous = bcadd(
                    (string) (clone $previousOrders)->whereDate('orders.order_date', '>=', $previousStart)->whereDate('orders.order_date', '<=', $previousEnd)->where('orders.status', OrderStatus::Fulfilled)->sum('orders.grand_total'),
                    (string) (clone $previousWebSales)->whereDate('orders.order_date', '>=', $previousStart)->whereDate('orders.order_date', '<=', $previousEnd)->where('orders.status', OrderStatus::Fulfilled)->sum('orders.grand_total'),
                    2,
                );
                $salesTrends['value'] = $this->overviewTrend((float) $overviewSalesValue, (float) $previous);
            }
        }

        // Reference-style overview panels use only already authorized
        // read-service records. Financial values remain separately gated.
        $salesAttention = collect();
        $salesRecentUpdates = collect();
        $salesActivity = collect();
        if ($this->activeTab === 'overview') {
            $salesAttention = app(ErpDashboardService::class)
                ->forUser($user, widgetKeys: ['attention'])['attention']
                ->filter(fn (array $alert): bool => preg_match(
                    '/order|sales|shipment|dispatch|invoice|payment|customer/i',
                    (string) ($alert['label'] ?? '')
                ) === 1)
                ->take(8)->values();

            // Sales-only, truthful operational alerts. Each query retains
            // the exact existing Order / Web Sales responsibility scope.
            if ($canOrders) {
                foreach ([
                    OrderStatus::PendingReview->value => 'Sales orders pending review',
                    OrderStatus::Processing->value => 'Sales orders processing',
                ] as $status => $label) {
                    $count = app(OrderReadService::class)->standardOrders($user)
                        ->where('orders.status', $status)->count();
                    if ($count > 0) {
                        $salesAttention->prepend([
                            'label' => $label, 'count' => $count,
                            'url' => static::getUrl(['tab' => 'orders', 'status' => $status]), 'priority' => 10,
                        ]);
                    }
                }
            }
            if ($canWebSales) {
                $count = app(WebSalesReadService::class)->orders($user)
                    ->where('orders.status', OrderStatus::PendingReview->value)->count();
                if ($count > 0) {
                    $salesAttention->prepend([
                        'label' => 'Web Sales awaiting review',
                        'count' => $count,
                        'url' => static::getUrl(['tab' => 'webSales', 'status' => OrderStatus::PendingReview->value]),
                        'priority' => 10,
                    ]);
                }
            }
            $salesAttention = $salesAttention->take(8)->values();

            $salesRecentUpdates = collect();
            if ($canOrders) {
                $salesRecentUpdates = $salesRecentUpdates->concat(
                    $orders->getCollection()->take(5)->map(fn ($order): array => [
                        'id' => $order->id,
                        'reference' => $order->reference,
                        'external_order_id' => $order->external_order_number ?: '—',
                        'date' => $order->order_date?->format('d M Y') ?? '—',
                        'timestamp' => $order->created_at?->timestamp ?? 0,
                        'activity_timestamp' => $order->updated_at?->timestamp ?? 0,
                        'source' => 'Sales Order',
                        'type' => 'orders',
                        'can_edit' => EmbeddedViewOrder::canEditWorkspaceRecord($order),
                        'platform' => $order->platform?->name ?? 'Manual',
                        'product' => $order->items->first(),
                        'item_count' => $order->items->count(),
                        'amount' => $user->employee?->role === EmployeeRole::Owner && array_key_exists('grand_total', $order->getAttributes()) ? $order->grand_total : null,
                        'handler' => $order->handledBy?->name ?? '—',
                        'customer' => '—',
                        'status' => $order->status?->getLabel() ?? 'Unknown',
                        'units' => (int) ($order->total_units ?? 0),
                        'url' => OrderResource::getUrl('view', ['record' => $order]),
                    ])
                );
            }
            if ($canWebSales) {
                $salesRecentUpdates = $salesRecentUpdates->concat(
                    $webSales->getCollection()->take(5)->map(fn ($order): array => [
                        'id' => $order->id,
                        'reference' => $order->reference,
                        'external_order_id' => $order->external_order_number ?: '—',
                        'date' => $order->order_date?->format('d M Y') ?? '—',
                        'timestamp' => $order->created_at?->timestamp ?? 0,
                        'activity_timestamp' => $order->updated_at?->timestamp ?? 0,
                        'source' => $order->web_sales_channel?->getLabel() ?? 'Web Sales',
                        'type' => 'webSales',
                        'can_edit' => EmbeddedViewWebSalesOrder::canEditWorkspaceRecord($order),
                        'platform' => $order->platform?->name ?? $order->web_sales_channel?->getLabel() ?? 'Web Sales',
                        'product' => $order->items->first(),
                        'item_count' => $order->items->count(),
                        'amount' => $user->employee?->role === EmployeeRole::Owner && array_key_exists('grand_total', $order->getAttributes()) ? $order->grand_total : null,
                        'handler' => $order->handledBy?->name ?? '—',
                        'customer' => $order->customer_name ?? '—',
                        'status' => $order->status?->getLabel() ?? 'Unknown',
                        'units' => (int) ($order->units ?? 0),
                        'url' => WebSalesOrderResource::getUrl('view', ['record' => $order]),
                    ])
                );
            }
            $salesRecentUpdates = $salesRecentUpdates
                ->sortBy([['timestamp', 'desc'], ['id', 'desc']])->take(5)->values();
            $salesActivity = $salesRecentUpdates->map(fn (array $row): array => [
                'reference' => $row['reference'], 'status' => $row['status'], 'source' => $row['source'],
                'date' => $row['date'], 'timestamp' => $row['activity_timestamp'], 'url' => $row['url'],
                'id' => $row['id'], 'type' => $row['type'],
                'product' => $row['product'], 'handler' => $row['handler'], 'platform' => $row['platform'],
                'detail' => number_format($row['units']).' unit(s)', 'icon' => 'heroicon-o-shopping-bag',
            ]);
            if ($salesReservations !== null && InventoryReservationResource::canViewAny()) {
                $salesActivity = $salesActivity->concat((clone $salesReservations)->latest('updated_at')->orderByDesc('id')->limit(5)->get()
                    ->map(fn (InventoryReservation $reservation): array => [
                        'reference' => $reservation->reference, 'status' => ucfirst($reservation->status->value),
                        'source' => 'Stock Reservation', 'date' => $reservation->updated_at?->format('d M Y') ?? '—',
                        'timestamp' => $reservation->updated_at?->timestamp ?? 0,
                        'id' => $reservation->id, 'type' => 'reservations',
                        'url' => InventoryReservationResource::getUrl('view', ['record' => $reservation]),
                        'detail' => number_format($reservation->quantity).' unit(s)', 'icon' => 'heroicon-o-bookmark',
                    ]));
            }
            if ($canQuotations) {
                $query = QuotationResource::getEloquentQuery();
                $this->applyOverviewDates($query, 'quotation_date');
                $salesActivity = $salesActivity->concat($query->latest('updated_at')->orderByDesc('id')->limit(5)->get()
                    ->map(fn (Quotation $quotation): array => [
                        'reference' => $quotation->reference, 'status' => ucfirst($quotation->status->value),
                        'source' => 'Quotation / Proforma', 'date' => $quotation->updated_at?->format('d M Y') ?? '—',
                        'timestamp' => $quotation->updated_at?->timestamp ?? 0,
                        'id' => $quotation->id, 'type' => 'quotations',
                        'url' => QuotationResource::getUrl('view', ['record' => $quotation]),
                        'detail' => '', 'icon' => 'heroicon-o-document-text',
                    ]));
            }
            $salesActivity = $salesActivity->sortByDesc('timestamp')->take(5)->values();
        }

        $selectedExtra = $this->activeTab === 'extra' && $this->activeExtraModule !== null
            ? $this->extraModules()->get($this->activeExtraModule)
            : null;
        $extraPreview = is_array($selectedExtra)
            ? app(WorkspaceRecordPreviewService::class)->forLink($selectedExtra)
            : null;

        $quickViewOrder = $this->loadQuickViewOrder($user);
        $overviewCharts = $this->activeTab === 'overview' && $this->validOverviewDates()
            ? app(SalesOverviewCharts::class)->build([$ordersQuery, $webSalesQuery], $this->from, $this->to, $overviewSalesValue !== null)
            : null;

        return [
            'quickViewOrder' => $quickViewOrder,
            'orderFilterOptions' => $canOrders ? app(SalesOrderQueryService::class)->options($user) : [],
            'canViewReservations' => app(InventoryAuthorization::class)->allows($user, InventoryPermission::View)
                && app(OrderAuthorization::class)->allows($user, OrderPermission::View),
            'extraPreview' => $extraPreview,
            'salesCounts' => $salesCounts,
            'canReserveStock' => $canReserveStock,
            'salesTrends' => $salesTrends,
            'salesTrendSeries' => $salesTrendSeries,
            'salesActivity' => $salesActivity,
            'salesModuleMetrics' => $salesModuleMetrics,
            'overviewDatesValid' => $this->validOverviewDates(),
            'overviewSalesValue' => $overviewSalesValue,
            'overviewCharts' => $overviewCharts,
            'canSeeOverviewAmounts' => $user->employee?->role === EmployeeRole::Owner && ($canOrders && app(OrderAuthorization::class)->allows($user, OrderPermission::ViewSellingPrice) || $canWebSales && app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::ViewRevenue)),
            'salesAttention' => $salesAttention,
            'salesRecentUpdates' => $salesRecentUpdates,
            'quotations' => $quotations,
            'quotationMetrics' => $quotationMetrics,
            'quotationCustomers' => $quotationCustomers,
            'orders' => $orders,
            'webSales' => $webSales,
            'canSeeOrderValues' => $canOrders && app(OrderAuthorization::class)->allows($user, OrderPermission::ViewSellingPrice),
            'canSeeWebSalesValues' => $canWebSales && app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::ViewRevenue),
            'extraModules' => $this->extraModules(),
            'selectedExtra' => $selectedExtra,
            'links' => array_filter([
                'orders' => $canOrders ? static::getUrl(['tab' => 'orders', 'from' => $this->from, 'to' => $this->to, 'status' => $this->status, 'search' => $this->search, 'platformFilter' => $this->platformFilter, 'handlerFilter' => $this->handlerFilter]) : null,
                'createOrder' => OrderResource::canCreate() ? OrderResource::getUrl('create') : null,
                'createWebSale' => WebSalesOrderResource::canCreate() ? WebSalesOrderResource::getUrl('create') : null,
                'createQuotation' => QuotationResource::canCreate() ? QuotationResource::getUrl('create') : null,
                'webSales' => $canWebSales ? static::getUrl(['tab' => 'webSales', 'from' => $this->from, 'to' => $this->to, 'status' => $this->status, 'search' => $this->search]) : null,
                'quotations' => $canQuotations ? static::getUrl(['tab' => 'quotations', 'from' => $this->from, 'to' => $this->to]) : null,
                'dashboard' => $canDashboard ? WebSalesDashboard::getUrl() : null,
            ]),
        ];
    }

    /**
     * Open a read-only record preview without leaving the current workspace.
     * Both the initial action and subsequent renders reauthorize by role,
     * permission and responsibility scope. Not a fulfillment action.
     */
    public function openOrderQuickView(string $type, int $id): void
    {
        abort_unless(static::canAccess() && in_array($type, ['orders', 'webSales'], true) && $id > 0, 403);

        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        // Do not use Order::find(): existing read services enforce record
        // visibility and select only permitted commercial fields.
        $query = $type === 'orders'
            ? app(OrderReadService::class)->standardOrders($user)
            : app(WebSalesReadService::class)->orders($user);

        abort_unless($query->whereKey($id)->exists(), 404);

        $this->quickViewOrderId = $id;
        $this->quickViewOrderType = $type;
        $this->confirmQuickViewReserve = false;
        $this->pendingWebSaleOperation = null;
        $this->webSaleCancellationReason = '';
        $this->webSaleQcOverrideReason = '';
        $this->webSaleQcOverrideKey = null;
    }

    #[On('sales-workspace-linked-order')]
    public function openLinkedReservationOrder(int $id): void
    {
        $this->openSalesRecord('orders', $id);
    }

    public function openSalesRecord(string $type, int $id, bool $edit = false): void
    {
        abort_unless(in_array($type, ['orders', 'webSales'], true), 403);
        $this->closeOrderQuickView();
        $this->openWorkspaceRecordDialog($type === 'orders' ? 'orders' : 'web-sales-orders', 'process', $id, edit: $edit);
    }

    #[On('sales-workspace-reservation-detail')]
    public function openReservationDetails(int $id): void
    {
        abort_unless(static::canAccess() && InventoryReservationResource::canViewAny(), 403);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        app(OrderAuthorization::class)->authorize($user, OrderPermission::View);
        abort_unless(app(InventoryAuthorization::class)->allows($user, InventoryPermission::View), 403);
        $reservation = app(InventoryReadService::class)->salesReservations($user)->whereKey($id)->firstOrFail();
        abort_unless(InventoryReservationResource::canView($reservation), 403);
        $this->openWorkspaceRecordDialog('sales-reservations', 'process', $id);
    }

    public function openSelectedOrderDetails(): void
    {
        abort_unless($this->quickViewOrderId !== null && in_array($this->quickViewOrderType, ['orders', 'webSales'], true), 403);

        $id = $this->quickViewOrderId;
        $module = $this->quickViewOrderType === 'orders' ? 'orders' : 'web-sales-orders';
        $this->closeOrderQuickView();
        $this->openWorkspaceRecordDialog($module, 'process', $id);
    }

    public function closeOrderQuickView(): void
    {
        $this->quickViewOrderId = null;
        $this->quickViewOrderType = null;
        $this->confirmQuickViewReserve = false;
        $this->pendingWebSaleOperation = null;
        $this->webSaleCancellationReason = '';
        $this->webSaleQcOverrideReason = '';
        $this->webSaleQcOverrideKey = null;
    }

    /**
     * Two explicit clicks are required before reserving stock. The operation
     * re-resolves the record under responsibility scope and relies on the
     * existing transactional ReserveDraftOrder service for all stock checks.
     */
    public function prepareQuickViewReserve(): void
    {
        $this->authorizedQuickViewDraft();
        $this->confirmQuickViewReserve = true;
    }

    public function reserveQuickViewDraft(): void
    {
        abort_unless($this->confirmQuickViewReserve, 403);
        $order = $this->authorizedQuickViewDraft();
        // A failed attempt must require fresh explicit confirmation.
        $this->confirmQuickViewReserve = false;

        try {
            app(ReserveDraftOrder::class)->handle($order, auth()->user());
            Notification::make()->success()->title('Sales Order reserved successfully')->send();
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (ValidationException $e) {
            Notification::make()->warning()->title('Cannot reserve Sales Order')
                ->body(collect($e->errors())->flatten()->first() ?? 'Review stock allocation and try again.')->send();
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->danger()->title('Reservation was not completed')
                ->body('Use the full order workflow to review the issue.')->send();
        }
    }

    private function authorizedQuickViewDraft(): Order
    {
        abort_unless(static::canAccess()
            && $this->quickViewOrderType === 'orders'
            && $this->quickViewOrderId !== null
            && $this->quickViewOrderId > 0, 403);
        $user = auth()->user();
        abort_unless($user instanceof User
            && app(OrderAuthorization::class)->allows($user, OrderPermission::View), 403);
        $order = app(OrderReadService::class)->standardOrders($user)
            ->whereKey($this->quickViewOrderId)->firstOrFail();
        abort_unless($order->status === OrderStatus::Draft
            && app(OrderAuthorization::class)->allows($user, OrderPermission::Reserve, $order), 403);

        return $order;
    }

    /**
     * Web Sales fulfillment stays inside the original WebSalesService, including
     * manual sourcing, reservation, invoice and stock movement controls.
     * Renewed QC readiness is independently checked before every shipment.
     */
    public function prepareQuickViewWebSale(string $operation): void
    {
        abort_unless(in_array($operation, ['ship', 'direct_ship_qc_override', 'deliver', 'cancel'], true), 403);
        $this->authorizedWebSaleOperation($operation);
        $this->webSaleCancellationReason = '';
        $this->webSaleQcOverrideReason = '';
        $this->webSaleQcOverrideKey = $operation === 'direct_ship_qc_override' ? (string) str()->uuid() : null;
        $this->pendingWebSaleOperation = $operation;
    }

    public function cancelQuickViewWebSale(): void
    {
        $this->pendingWebSaleOperation = null;
        $this->webSaleCancellationReason = '';
        $this->webSaleQcOverrideReason = '';
        $this->webSaleQcOverrideKey = null;
    }

    public function submitQuickViewWebSale(): void
    {
        abort_unless(in_array($this->pendingWebSaleOperation, ['ship', 'direct_ship_qc_override', 'deliver', 'cancel'], true), 403);
        $operation = $this->pendingWebSaleOperation;
        $order = $this->authorizedWebSaleOperation($operation);
        $reason = $operation === 'direct_ship_qc_override' ? $this->webSaleQcOverrideReason : $this->webSaleCancellationReason;
        $overrideKey = $this->webSaleQcOverrideKey;
        if ($operation === 'cancel') {
            $this->validate(['webSaleCancellationReason' => ['required', 'string', 'max:2000']]);
        }
        if ($operation === 'direct_ship_qc_override') {
            $this->validate([
                'webSaleQcOverrideReason' => ['required', 'string', 'min:5', 'max:2000'],
                'webSaleQcOverrideKey' => ['required', 'uuid'],
            ]);
        }
        $this->pendingWebSaleOperation = null;
        $this->webSaleCancellationReason = '';
        $this->webSaleQcOverrideReason = '';
        $this->webSaleQcOverrideKey = null;

        try {
            if ($operation === 'ship') {
                app(WebSalesService::class)->ship($order, (string) str()->uuid(), auth()->user());
            } elseif ($operation === 'direct_ship_qc_override') {
                $order = $order->web_sales_channel !== null
                    ? app(WebSalesService::class)->directShipRenewed($order, $overrideKey, $reason, auth()->user())
                    : app(OrderService::class)->fulfillRenewedDirect($order, $overrideKey, auth()->user(), $reason, 'web');
            } elseif ($operation === 'deliver') {
                app(WebSalesService::class)->deliver($order, auth()->user());
            } else {
                app(WebSalesService::class)->cancel($order, $reason, (string) str()->uuid(), auth()->user());
            }
            Notification::make()->success()->body($order->reference)->title(match ($operation) {
                'ship' => 'Web Sale marked Shipped',
                'direct_ship_qc_override' => 'Shipped (QC Override)',
                'deliver' => 'Web Sale marked Delivered',
                'cancel' => 'Web Sale cancelled',
            })->send();
        } catch (SupplierDirectShippingAuthorizationException $e) {
            Notification::make()->warning()->title('Cannot ship Web Sale')->body($e->getMessage())->send();
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (ValidationException|InvalidOrderTransitionException $e) {
            Notification::make()->warning()->title('Web Sale processing was not completed')
                ->body($e instanceof ValidationException
                    ? (collect($e->errors())->flatten()->first() ?? 'Review order status.')
                    : $e->getMessage())->send();
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->danger()->title('Web Sale processing failed')
                ->body('Open the full Web Sale to review fulfillment requirements.')->send();
        }
    }

    private function authorizedWebSaleOperation(string $operation): Order
    {
        $web = $this->quickViewOrderType === 'webSales';
        abort_unless(static::canAccess() && ($web || ($this->quickViewOrderType === 'orders' && $operation === 'direct_ship_qc_override'))
            && $this->quickViewOrderId !== null && $this->quickViewOrderId > 0, 403);
        $user = auth()->user();
        abort_unless($user instanceof User
            && ($web ? app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::View)
                : app(OrderAuthorization::class)->allows($user, OrderPermission::View)), 403);

        $order = ($web ? app(WebSalesReadService::class)->orders($user) : app(OrderReadService::class)->standardOrders($user))
            ->whereKey($this->quickViewOrderId)->first();
        abort_unless($order instanceof Order, 404);

        if ($operation === 'ship') {
            abort_unless($this->webSaleCanShip($order, $user), 403);
        } elseif ($operation === 'direct_ship_qc_override') {
            abort_unless($web ? app(WebSalesService::class)->canDirectShipRenewed($order, $user)
                : app(OrderService::class)->canDirectShipRenewedPlatform($order, $user), 403);
        } elseif ($operation === 'deliver') {
            abort_unless($this->webSaleCanDeliver($order, $user), 403);
        } elseif ($operation === 'cancel') {
            abort_unless(app(WebSalesService::class)->canCancel($order, $user), 403);
        } else {
            abort(403);
        }

        return $order;
    }

    private function webSaleQcReady(Order $order, User $user): bool
    {
        $readiness = app(RenewedQcDispatchService::class)->readiness($order);

        return $readiness['status'] === 'not_required' || (
            $readiness['status'] === 'ready'
            && app(QcAuthorization::class)->allows($user, QcPermission::ShipDispatch)
        );
    }

    private function webSaleCanShip(Order $order, User $user): bool
    {
        return in_array($order->status, [OrderStatus::Reserved, OrderStatus::PendingReview], true)
            && app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::Update, $order)
            && app(OrderAuthorization::class)->allows($user, OrderPermission::Fulfill, $order)
            && $this->webSaleQcReady($order, $user);
    }

    private function webSaleCanDeliver(Order $order, User $user): bool
    {
        return $order->status === OrderStatus::Fulfilled && $order->delivered_at === null
            && app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::Update, $order);
    }

    private function loadQuickViewOrder(User $user): ?array
    {
        if ($this->quickViewOrderId === null || $this->quickViewOrderType === null) {
            return null;
        }

        if (! in_array($this->quickViewOrderType, ['orders', 'webSales'], true)
            || $this->quickViewOrderId < 1 || ! static::canAccess()) {
            $this->closeOrderQuickView();

            return null;
        }

        $type = $this->quickViewOrderType;
        $authorized = $type === 'orders'
            ? app(OrderAuthorization::class)->allows($user, OrderPermission::View)
            : app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::View);

        if (! $authorized) {
            $this->closeOrderQuickView();

            return null;
        }

        $query = $type === 'orders'
            ? app(OrderReadService::class)->standardOrders($user)
            : app(WebSalesReadService::class)->orders($user);

        $order = $query->with([
            'warehouse:id,name',
            // Restrict items to operational fields only; no selling price,
            // cost, line totals or margin is loaded by this preview.
            'items:id,order_id,line_number,sku,product_name,ordered_quantity',
        ])->whereKey($this->quickViewOrderId)->first();

        if ($order === null) {
            // A record may become inaccessible after an assignment change.
            $this->closeOrderQuickView();

            return null;
        }

        return [
            'type' => $type,
            'qcPresentation' => app(RenewedQcDispatchService::class)->presentation($order->fresh(), $user),
            'orderId' => $order->id,
            'marketplaceInvoice' => $type === 'orders' ? app(MarketplaceOrderInvoiceService::class)->summary($order, $user) : null,
            'canRelease' => $type === 'orders' && app(OrderReservationReleaseService::class)->allows($user, $order->fresh()),
            'canCorrectShipped' => $type === 'orders' && $this->workspaceCanCorrectShipped($order),
            'canShip' => $type === 'webSales' && $this->webSaleCanShip($order, $user),
            'canDirectShipRenewed' => $type === 'webSales'
                ? app(WebSalesService::class)->canDirectShipRenewed($order, $user)
                : app(OrderService::class)->canDirectShipRenewedPlatform($order, $user),
            'canDeliver' => $type === 'webSales' && $this->webSaleCanDeliver($order, $user),
            'canCancel' => $type === 'webSales' && app(WebSalesService::class)->canCancel($order, $user),
            'qcReady' => $type !== 'webSales' || ! in_array($order->status, [OrderStatus::Reserved, OrderStatus::PendingReview], true) || $this->webSaleQcReady($order, $user),
            'showQcWarning' => $type === 'webSales'
                && in_array($order->status, [OrderStatus::Reserved, OrderStatus::PendingReview], true)
                && app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::Update, $order)
                && app(OrderAuthorization::class)->allows($user, OrderPermission::Fulfill, $order)
                && ! $this->webSaleQcReady($order, $user),
            'canReserve' => $type === 'orders'
                && $order->status === OrderStatus::Draft
                && app(OrderAuthorization::class)->allows($user, OrderPermission::Reserve, $order),
            'reference' => $order->reference,
            'status' => $type === 'webSales' ? $order->webSalesStatusLabel() : ($order->status?->getLabel() ?? 'Unknown'),
            'deliveredAt' => $type === 'webSales' ? $order->delivered_at?->format('d M Y, h:i A') : null,
            'date' => $order->order_date?->format('d M Y') ?? '—',
            'warehouse' => $type === 'webSales'
                ? ($order->warehouse?->name ?? '—')
                : app(OrderShipmentStockCorrectionService::class)->effectiveWarehouse($order)->name,
            'customer' => $type === 'webSales' ? ($order->customer_name ?? '—') : null,
            'channel' => $type === 'webSales' ? ($order->web_sales_channel?->getLabel() ?? '—') : null,
            'items' => $order->items->map(fn ($item): array => [
                'sku' => $item->sku,
                'name' => $item->product_name,
                'quantity' => (int) $item->ordered_quantity,
            ])->all(),
            'url' => $type === 'orders'
                ? OrderResource::getUrl('view', ['record' => $order])
                : WebSalesOrderResource::getUrl('view', ['record' => $order]),
        ];
    }

    public static function extraDestinationLinks(): array
    {
        $links = (new static)->extraModules();

        return $links->mapWithKeys(fn (array $tab, int $index): array => [
            rtrim((string) parse_url($tab['url'], PHP_URL_PATH), '/') => static::getUrl(['module' => basename((string) parse_url($tab['url'], PHP_URL_PATH))]),
        ])->all();
    }

    private function extraModules(): Collection
    {
        return collect(app(NavigationPreferenceService::class)->workspaceModuleLinks(auth()->user(), 'Sales'))
            ->reject(fn (array $item): bool => in_array($item['label'], [
                'Sales Orders', 'Web Sales Orders', 'Quotations', 'Web Sales Dashboard', 'Products',
            ], true))
            ->values();
    }

    #[On('workspace-stock-changed')]
    public function refreshReservationActions(): void {}

    public function selectExtraModule(int $index): void
    {
        abort_unless(static::canAccess() && $this->extraModules()->has($index), 403);
        $this->activeTab = 'extra';
        $this->activeExtraModule = $index;
        $this->selectedModule = basename((string) parse_url($this->extraModules()->get($index)['url'], PHP_URL_PATH));
    }

    public function setTab(string $tab): void
    {
        /** @var User $user */
        $user = auth()->user();
        abort_unless(static::canAccess(), 403);

        $permitted = match ($tab) {
            'overview' => true,
            'orders' => app(OrderAuthorization::class)->allows($user, OrderPermission::View),
            'reservations' => app(OrderAuthorization::class)->allows($user, OrderPermission::View)
                && app(InventoryAuthorization::class)->allows($user, InventoryPermission::View),
            'webSales' => app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::View),
            'quotations' => app(QuotationAuthorization::class)->allows($user, QuotationPermission::View),
            default => false,
        };
        abort_unless($permitted, 403);
        $this->activeTab = $tab;
        $this->activeExtraModule = null;
        $this->selectedModule = '';
        $this->resetPage('sales-page');
        $this->resetPage('web-sales-page');
        $this->resetPage('quotation-page');
    }

    private function validOverviewDates(): bool
    {
        return validator(
            ['from' => $this->from, 'to' => $this->to],
            ['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']],
        )->passes() && ($this->from === '' || $this->to === '' || $this->from <= $this->to);
    }

    private function overviewTrend(float $current, float $previous): string
    {
        if ($previous == 0) {
            return $current == 0 ? '0%' : 'New activity';
        }

        return sprintf('%+.1f%%', 100 * ($current - $previous) / $previous);
    }

    private function applyOverviewDates(Builder $query, string $column): void
    {
        if (! $this->validOverviewDates()) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($this->from !== '' && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $this->from)) {
            $query->whereDate($column, '>=', $this->from);
        }
        if ($this->to !== '' && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $this->to)) {
            $query->whereDate($column, '<=', $this->to);
        }
    }

    public function setOverviewPeriod(string $period): void
    {
        abort_unless(static::canAccess() && $this->activeTab === 'overview' && in_array($period, ['today', 'week', 'month', 'all'], true), 403);
        $today = now(app(BusinessTimezone::class)->name());
        $this->from = match ($period) {
            'today' => $today->toDateString(),
            'week' => $today->copy()->startOfWeek()->toDateString(),
            'month' => $today->copy()->startOfMonth()->toDateString(),
            default => '',
        };
        $this->to = $period === 'all' ? '' : $today->toDateString();
        $this->resetPage('sales-page');
        $this->resetPage('web-sales-page');
    }

    public function clearFilters(): void
    {
        $this->reset(['status', 'search', 'customer', 'channel', 'from', 'to', 'platformFilter', 'handlerFilter', 'brandFilter', 'conditionFilter', 'qcFilter', 'quotationSearch', 'quotationType', 'quotationStatus', 'quotationCustomer']);
        $this->resetPage('sales-page');
        $this->resetPage('web-sales-page');
        $this->resetPage('quotation-page');
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'search', 'customer', 'channel', 'from', 'to', 'platformFilter', 'handlerFilter', 'brandFilter', 'conditionFilter', 'qcFilter', 'quotationSearch', 'quotationType', 'quotationStatus', 'quotationCustomer'], true)) {
            $this->resetPage('sales-page');
            $this->resetPage('web-sales-page');
            $this->resetPage('quotation-page');
        }
    }
}
