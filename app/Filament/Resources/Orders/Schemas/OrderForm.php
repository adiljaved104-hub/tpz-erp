<?php

namespace App\Filament\Resources\Orders\Schemas;

use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\EmployeeRole;
use App\Enums\OrderPermission;
use App\Enums\ProductMatchContext;
use App\Models\Employee;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\SalesConfiguration;
use App\Models\UpgradeRecipe;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Invoices\MarketplaceInvoiceMetadata;
use App\Services\Orders\ExternalOrderIdentityService;
use App\Services\Orders\OrderFulfillmentLocationService;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\ProductIntelligence\ProductSearchOptions;
use App\Services\Products\OperationalProductDisplay;
use App\Services\Qc\RenewedQcRequirement;
use App\Services\Upgrades\UpgradeRecipeValidationService;
use App\Support\AedMoney;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components(self::components());
    }

    /** Shared single source for full-page and in-workspace Order creation. */
    public static function components(bool $reservation = false): array
    {
        return [
            Section::make('Order Details')->icon('heroicon-o-document-text')->extraAttributes(['class' => 'tpz-b6-order-section'])->schema([
                Select::make('marketplace_platform_id')
                    ->label('Platform')->extraAttributes(['class' => 'tpz-operational-select'])
                    ->placeholder('Manual / No Platform')
                    ->options(fn (): array => MarketplacePlatform::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()->live()
                    ->afterStateUpdated(fn ($state, Get $get, Set $set): mixed => self::platformChanged($state, $get, $set)),
                Select::make('warehouse_id')
                    ->label($reservation ? 'Reserve From' : 'Fulfilled From')
                    ->placeholder($reservation ? 'Select a warehouse to reserve from' : 'Select the warehouse that shipped the products')
                    ->helperText($reservation ? 'The stock stays at this warehouse until shipment.' : 'Stock is deducted from this warehouse when you save the shipment.')
                    ->options(fn (Get $get): array => app(OrderFulfillmentLocationService::class)->options(
                        filled($get('marketplace_platform_id')) ? (int) $get('marketplace_platform_id') : null,
                    ))
                    ->default(fn (): int => app(OrderFulfillmentLocationService::class)->defaultId())
                    ->required()
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set) => self::shipmentLocationChanged($get, $set)),
                TextInput::make('external_order_number')->label('External / Marketplace Order Number')->maxLength(255)
                    ->live(debounce: 500)
                    ->rules(fn (Get $get, ?Order $record): array => [function (string $attribute, mixed $value, \Closure $fail) use ($get, $record): void {
                        $warning = app(ExternalOrderIdentityService::class)->warning(
                            filled($get('marketplace_platform_id')) ? (int) $get('marketplace_platform_id') : null,
                            $value, auth()->user(), $record?->id,
                        );
                        if ($warning !== null) {
                            $fail($warning);
                        }
                    }])
                    ->helperText(fn (Get $get, ?Order $record): ?string => app(ExternalOrderIdentityService::class)->warning(
                        filled($get('marketplace_platform_id')) ? (int) $get('marketplace_platform_id') : null,
                        $get('external_order_number'), auth()->user(), $record?->id,
                    )),
                Placeholder::make('duplicate_order_notice')->hiddenLabel()->columnSpanFull()
                    ->extraAttributes(['class' => 'tpz-b61-duplicate-notice'])
                    ->content(fn (Get $get, ?Order $record) => view('filament.orders.duplicate-order-notice', [
                        'notice' => app(ExternalOrderIdentityService::class)->duplicateNotice(
                            filled($get('marketplace_platform_id')) ? (int) $get('marketplace_platform_id') : null,
                            $get('external_order_number'), auth()->user(), $record?->id,
                        ),
                    ])),
                DatePicker::make('order_date')->default(now())->required(),
                Select::make('handled_by_employee_id')
                    ->label('Handled By')
                    ->options(fn (): array => Employee::query()->where('status', true)->orderBy('name')->pluck('name', 'id')->all())
                    ->default(fn (): ?int => auth()->user()?->employee?->id)
                    ->disabled(fn (): bool => ! in_array(auth()->user()?->employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin], true))
                    ->dehydrated()
                    ->required()->searchable(),
                Hidden::make('idempotency_key')->default(fn (): string => (string) str()->uuid()),
            ])->columns(['default' => 1, 'lg' => 3])->compact(),
            Section::make('Products')->icon('heroicon-o-cube')->extraAttributes(['class' => 'tpz-b6-order-section'])->schema([
                Repeater::make('items')
                    ->hiddenLabel()->extraAttributes(['class' => 'tpz-b61-items'])
                    ->schema([
                        Grid::make(['default' => 1, 'lg' => 12])->extraAttributes(['class' => 'tpz-b61-product-row'])->schema([
                            Select::make('product_id')
                                ->label('Product')
                                ->placeholder('Search SKU, title, model or manufacturer identifier')
                                ->extraAttributes(['class' => 'tpz-operational-select tpz-product-select'])
                                ->searchable()
                                ->allowHtml()
                                ->wrapOptionLabels()
                                ->searchPrompt('Type at least 2 characters to search active Products in your authorized scope.')
                                ->noSearchResultsMessage('No active Products found within your authorized Responsibility and fulfilment scope.')
                                ->required()->live()
                                ->getSearchResultsUsing(fn (string $search, Get $get): array => self::productOptions($search, $get))
                                ->getOptionLabelUsing(fn ($value, Get $get): ?string => self::productLabel((int) $value, $get))
                                ->afterStateUpdated(fn ($state, Get $get, Set $set): mixed => self::productChanged($state, $get, $set))
                                ->columnSpan(['default' => 1, 'lg' => 6])
                                ->helperText(function (Get $get): string {
                                    $stockContext = $get->string('stock_context', isNullable: true);

                                    return $stockContext ?? '';
                                }),
                            TextInput::make('quantity')->numeric()->integer()->minValue(1)->default(1)->required()->live(onBlur: true)->columnSpan(['default' => 1, 'lg' => 2]),
                            TextInput::make('selling_price')->label('Selling Price')->prefix('AED')
                                ->rule('regex:/^\d{1,13}(?:\.\d{1,2})?$/')->required()->live(onBlur: true)
                                ->disabled(fn (): bool => ! self::allowed(OrderPermission::EditSellingPrice))->columnSpan(['default' => 1, 'lg' => 2]),
                            Placeholder::make('line_total')->label('Line Total')->extraAttributes(['class' => 'tpz-b61-line-total'])->content(fn (Get $get): string => self::lineTotal($get))->columnSpan(['default' => 1, 'lg' => 2]),
                        ])->columnSpanFull(),
                        Hidden::make('invoice_description')->rules(['nullable', 'string', 'max:2000']),
                        View::make('filament.orders.marketplace-invoice-inputs')->columnSpanFull()
                            ->visible(fn (Get $get): bool => app(MarketplaceInvoiceMetadata::class)->enabled(filled($get('../../marketplace_platform_id')) ? (int) $get('../../marketplace_platform_id') : null))
                            ->viewData(function (Get $get, $component): array {
                                $items = $get('../../items') ?? [];
                                $path = explode('.', $component->getContainer()->getStatePath());
                                $key = end($path);

                                return ['invoiceStatePath' => $component->getContainer()->getParentComponent()->getContainer()->getStatePath(),
                                    'invoiceItems' => [$key => $items[$key] ?? []],
                                    'showCustomerFields' => (string) $key === (string) array_key_first($items),
                                    'invoiceItemNumber' => (int) array_search($key, array_keys($items)) + 1];
                            }),
                        Repeater::make('allocation_sources')
                            ->label('Stock Source / Consume From')
                            ->visible(fn (): bool => auth()->user() instanceof User && app(InventoryAllocationService::class)->canSelectOrderSources(auth()->user()))
                            ->dehydrated(fn (): bool => auth()->user() instanceof User && app(InventoryAllocationService::class)->canSelectOrderSources(auth()->user()))
                            ->helperText($reservation ? 'Select the authorized allocation to hold.' : 'Select the allocation source for shipment.')
                            ->schema([
                                Select::make('account_id')
                                    ->label('Allocation Source')
                                    ->options(fn (Get $get): array => self::allocationSourceOptions(
                                        (int) $get('../../product_id'),
                                        (int) $get('../../../../warehouse_id'),
                                    ))
                                    ->required()
                                    ->searchable()
                                    ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                                TextInput::make('quantity')->label('Source Quantity')->numeric()->integer()->minValue(1)->required(),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('Split Across Another Source')
                            ->addAction(fn ($action) => $action->icon('heroicon-o-share'))
                            ->columnSpan(['default' => 1, 'md' => 1, 'xl' => 3]),
                        Toggle::make('upgraded_configuration')->label('Upgraded Configuration')->live()
                            ->columnSpan(['default' => 1, 'md' => 1, 'xl' => 1])
                            ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                if (! $state) {
                                    $set('target_ram_mb', null);
                                    $set('target_storage_total_gb', null);
                                    $set('sales_configuration_id', null);
                                    $set('upgrade_recipe_id', null);

                                    return;
                                }

                                self::refreshConfigurationSelection($get, $set);
                            }),
                        Select::make('target_ram_mb')->label('Target RAM')->placeholder('Any RAM target')
                            ->options(fn (Get $get): array => self::targetRamOptions((int) $get('product_id')))
                            ->visible(fn (Get $get): bool => (bool) $get('upgraded_configuration'))->live()->dehydrated(false)
                            ->afterStateUpdated(fn (Get $get, Set $set): mixed => self::configurationTargetChanged($get, $set))
                            ->columnSpan(['default' => 1, 'xl' => 2]),
                        Select::make('target_storage_total_gb')->label('Target Storage')->placeholder('Any storage target')
                            ->options(fn (Get $get): array => self::targetStorageOptions((int) $get('product_id')))
                            ->visible(fn (Get $get): bool => (bool) $get('upgraded_configuration'))->live()->dehydrated(false)
                            ->afterStateUpdated(fn (Get $get, Set $set): mixed => self::configurationTargetChanged($get, $set))
                            ->columnSpan(['default' => 1, 'xl' => 2]),
                        Select::make('sales_configuration_id')->label('Valid Configuration')
                            ->placeholder('Select a valid configuration')->searchable()->live()->wrapOptionLabels()
                            ->options(fn (Get $get): array => self::matchingConfigurationOptions($get))
                            ->getSearchResultsUsing(fn (string $search, Get $get): array => self::configurationOptions($search, $get))
                            ->getOptionLabelUsing(fn ($value): ?string => SalesConfiguration::query()->whereKey((int) $value)->value('display_name'))
                            ->required(fn (Get $get): bool => (bool) $get('upgraded_configuration'))
                            ->dehydrated(fn (Get $get): bool => (bool) $get('upgraded_configuration'))
                            ->dehydratedWhenHidden()
                            ->visible(fn (Get $get): bool => (bool) $get('upgraded_configuration') && count(self::matchingConfigurationOptions($get)) !== 1)
                            ->afterStateUpdated(fn ($state, Get $get, Set $set): mixed => self::configurationChanged($state, $get, $set))
                            ->columnSpanFull(),
                        Placeholder::make('selected_configuration_summary')->label('Selected Configuration')
                            ->content(fn (Get $get): string => self::configurationSummary((int) $get('sales_configuration_id')))
                            ->visible(fn (Get $get): bool => (bool) $get('upgraded_configuration') && filled($get('sales_configuration_id')))
                            ->columnSpanFull(),
                        Placeholder::make('suggested_selling_price')->label('Suggested Selling Price')
                            ->content(fn (Get $get): string => self::suggestedPrice((int) $get('product_id'), (int) $get('sales_configuration_id')))
                            ->visible(fn (Get $get): bool => (bool) $get('upgraded_configuration') && self::allowed(OrderPermission::EditSellingPrice))
                            ->columnSpanFull(),
                        Placeholder::make('upgrade_setup_warning')->label('Configuration Status')
                            ->content(fn (Get $get): string => self::configurationWarning($get))
                            ->visible(fn (Get $get): bool => (bool) $get('upgraded_configuration'))
                            ->columnSpanFull(),
                        Section::make('Advanced Configuration')
                            ->description('Build method and technical recipe details.')
                            ->schema([
                                Select::make('upgrade_recipe_id')->label('Build Method')->placeholder('Preferred Build')
                                    ->options(fn (Get $get): array => self::recipeOptions((int) $get('sales_configuration_id')))
                                    ->required(fn (Get $get): bool => (bool) $get('upgraded_configuration')),
                                Placeholder::make('build_summary')->label('Build Details')
                                    ->content(fn (Get $get): string => self::recipeSummary((int) $get('upgrade_recipe_id'))),
                            ])
                            ->columns(['default' => 1, 'lg' => 2])
                            ->collapsible()->collapsed()
                            ->visible(fn (Get $get): bool => (bool) $get('upgraded_configuration'))
                            ->columnSpanFull(),
                        Hidden::make('discount_total')->default('0.00'),
                        Hidden::make('vat_rate')->default('0.0000'),
                        Hidden::make('stock_context')->dehydrated(false),
                    ])
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
                    ->compact()->reorderable(false)->minItems(1)->defaultItems(1)->addActionLabel('Add Product / Configuration')
                    ->addAction(fn ($action) => $action->icon('heroicon-o-plus'))->columnSpanFull()
                    ->live()->afterStateUpdated(fn (Get $get, Set $set) => self::clearIneligibleOverride($get, $set)),
                Hidden::make('invoice_customer_name')->rules(['nullable', 'string', 'max:255']),
                Hidden::make('invoice_customer_address')->rules(['nullable', 'string', 'max:2000']),
                Hidden::make('invoice_customer_trn')->rules(['nullable', 'string', 'regex:/^[0-9]{15}$/']),
            ]),
            Section::make('Notes')->schema([
                Textarea::make('notes')->hiddenLabel()->placeholder('Enter notes (optional)')->maxLength(5000)->rows(2),
            ])->icon('heroicon-o-pencil-square')->extraAttributes(['class' => 'tpz-b6-order-section'])->compact(),
            ...($reservation ? [] : [
                Section::make('QC Override')
                    ->visible(fn (Get $get, Set $set): bool => self::clearIneligibleOverride($get, $set))
                    ->schema([
                        Textarea::make('qc_override_reason')->label('QC Override Reason')->maxLength(2000),
                        Checkbox::make('confirm_qc_override')->label('I confirm QC assignment / QR requirements are waived and physical stock will be deducted'),
                    ]),
                Checkbox::make('confirm_physical_shipment')->label('I confirm the products physically left the selected Fulfilled From warehouse')
                    ->visible(fn (Get $get): bool => ! self::requiresCompanyQc(self::creationState($get))),
                Placeholder::make('normal_qc_route')->hiddenLabel()->content('Renewed stock: use Stock Reservations, then QC Pending Dispatch.')
                    ->visible(fn (Get $get): bool => self::requiresCompanyQc(self::creationState($get)) && ! self::eligibleQcOverride(self::creationState($get), auth()->user())),
            ]),
        ];
    }

    private static function creationState(Get $get): array
    {
        return ['items' => $get('items') ?? [], 'marketplace_platform_id' => $get('marketplace_platform_id'), 'warehouse_id' => $get('warehouse_id')];
    }

    public static function containsRenewed(array $items): bool
    {
        $productIds = collect($items)->pluck('product_id')->filter()->unique();
        if ($productIds->isEmpty()) {
            return false;
        }

        return Product::query()->whereKey($productIds)->get(['condition'])
            ->contains(fn (Product $product): bool => app(RenewedQcRequirement::class)->conditionRequires($product->condition));
    }

    public static function requiresCompanyQc(array $state): bool
    {
        return self::containsRenewed($state['items'] ?? [])
            && ! app(RenewedQcRequirement::class)->isMarketplaceHeldStock(
                Warehouse::query()->find((int) ($state['warehouse_id'] ?? 0)),
                filled($state['marketplace_platform_id'] ?? null) ? (int) $state['marketplace_platform_id'] : null,
                filled($state['web_sales_channel'] ?? null),
            );
    }

    public static function eligibleQcOverride(array $state, ?User $user): bool
    {
        if ($user === null || ! self::canCreateQcOverride($user) || ! self::requiresCompanyQc($state)
            || ! MarketplacePlatform::query()->active()->whereKey((int) ($state['marketplace_platform_id'] ?? 0))->exists()) {
            return false;
        }
        $ids = collect($state['items'] ?? [])->pluck('product_id')->filter()->unique();
        $products = app(OrderResponsibilityScopeService::class)->applyProducts(Product::query()->products()->active()->whereKey($ids), $user,
            (int) $state['marketplace_platform_id'], (int) ($state['warehouse_id'] ?? 0));

        return (int) ($state['warehouse_id'] ?? 0) > 0 && $products->count() === $ids->count();
    }

    private static function clearIneligibleOverride(Get $get, Set $set): bool
    {
        $eligible = self::eligibleQcOverride(self::creationState($get), auth()->user());
        if (! $eligible) {
            $set('qc_override_reason', null);
            $set('confirm_qc_override', false);
        }

        return $eligible;
    }

    public static function canCreateQcOverride(User $user): bool
    {
        return app(OrderAuthorization::class)->allowsCreateRenewedDirectShip($user);
    }

    /** Map domain indexes back to Filament repeater UUIDs, in either form state path. */
    public static function surfaceCreationValidation($component, Schema $schema, ValidationException $exception): void
    {
        $raw = $schema->getRawState();
        $itemKeys = array_keys($raw['items'] ?? []);
        $prefix = $schema->getStatePath();
        foreach ($exception->errors() as $key => $messages) {
            $key = $key === 'external_identity_hash' ? 'external_order_number' : $key;
            $key = $key === 'reason' ? 'qc_override_reason' : ($key === 'confirmed' ? 'confirm_qc_override' : $key);
            if (preg_match('/^items\.(\d+)(.*)$/', $key, $match)) {
                $itemKey = $itemKeys[(int) $match[1]] ?? $match[1];
                $suffix = $match[2];
                if (preg_match('/^\.allocation_sources\.(\d+)(.*)$/', $suffix, $source)) {
                    $sourceKeys = array_keys($raw['items'][$itemKey]['allocation_sources'] ?? []);
                    $suffix = '.allocation_sources.'.($sourceKeys[(int) $source[1]] ?? $source[1]).$source[2];
                }
                $key = 'items.'.$itemKey.$suffix;
            }
            foreach ($messages as $message) {
                $component->addError($prefix.'.'.$key, $message);
            }
        }
        $component->dispatch('form-validation-error', livewireId: $component->getId());
        Notification::make()->danger()->title('Order could not be saved')
            ->body(collect($exception->errors())->flatten()->unique()->implode(' '))->send();
    }

    /** Drafts never persist or consume source choices; the form explains the discard. */
    public static function validateCreationStockSources(SaveAndReserveOrderData $data, User $actor, bool $shipping): void
    {
        $allocations = app(InventoryAllocationService::class);
        foreach ($data->items as $index => $item) {
            if ($shipping && $allocations->canSelectOrderSources($actor)
                && $allocations->orderSourceOptions($item->productId, $data->warehouseId, $actor) !== []
                && $item->allocationSources === null) {
                throw ValidationException::withMessages(["items.{$index}.allocation_sources" => 'Select the Stock Source before saving as Shipped.']);
            }
        }
    }

    private static function productOptions(string $search, Get $get): array
    {
        $search = trim($search);
        $user = auth()->user();
        $warehouseId = (int) $get('../../warehouse_id');
        $platformId = filled($get('../../marketplace_platform_id')) ? (int) $get('../../marketplace_platform_id') : null;

        if (! $user instanceof User || $warehouseId < 1 || mb_strlen($search) < 2) {
            return [];
        }

        $options = app(ProductSearchOptions::class)->search(
            $search,
            ProductMatchContext::OrderDraft,
            $user,
            $warehouseId,
            $platformId,
        );
        $products = Product::query()->whereKey(array_keys($options))
            ->with(['brandRelation:id,name', 'categoryRelation:id,name'])
            ->get(OperationalProductDisplay::COLUMNS)->keyBy('id');
        $inventories = ProductInventory::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', array_keys($options))
            ->get(['product_id', 'available_quantity', 'reserved_quantity', 'qc_pending_quantity'])
            ->keyBy('product_id');

        $imageIds = DB::table('product_images')->whereIn('product_id', array_keys($options))->pluck('product_id')->all();

        return collect($options)->map(function (string $label, int $productId) use ($products, $inventories, $imageIds): string {
            $product = $products->get($productId);
            $firstSeparator = mb_strpos($label, ' · ');
            $secondSeparator = $firstSeparator === false ? false : mb_strpos($label, ' · ', $firstSeparator + 3);
            $suffix = $secondSeparator === false ? '' : trim(mb_substr($label, $secondSeparator + 3));
            $suffix = trim((string) preg_replace('/(?:\s*·\s*)?Sellable:\s*\d+\s*$/u', '', $suffix));

            if (! $product instanceof Product) {
                return $label;
            }

            $inventory = $inventories->get($productId);
            $stock = self::stockContextFromInventory($inventory);

            return view('filament.orders.product-option', [
                'product' => $product,
                'formatted' => app(OperationalProductDisplay::class)->format($product),
                'inventory' => $inventory, 'stock' => $stock, 'suffix' => $suffix,
                'hasImage' => in_array($productId, $imageIds, true),
                'outOfStock' => str_contains($stock, 'Out of stock') || str_contains($stock, 'Awaiting QC'),
            ])->render();
        })->all();
    }

    private static function productLabel(int $id, Get $get): ?string
    {
        $user = auth()->user();
        $warehouseId = (int) $get('../../warehouse_id');
        $platformId = filled($get('../../marketplace_platform_id')) ? (int) $get('../../marketplace_platform_id') : null;

        if (! $user instanceof User || $warehouseId < 1) {
            return null;
        }

        $product = app(OrderResponsibilityScopeService::class)
            ->applyProducts(Product::query()->active()->products()->whereKey($id), $user, $platformId, $warehouseId)
            ->with(['brandRelation:id,name', 'categoryRelation:id,name'])
            ->first(OperationalProductDisplay::COLUMNS);

        if ($product === null) {
            return null;
        }

        // Stock already has its own helper; keep the selected value compact.
        $display = app(OperationalProductDisplay::class)->format($product);

        return e($product->sku.' · '.$display['heading']);
    }

    private static function loadStockContext(mixed $state, Get $get, Set $set): void
    {
        if (! $state) {
            $set('stock_context', null);

            return;
        }

        $set('stock_context', self::stockContext((int) $state, (int) $get('../../warehouse_id')));
    }

    private static function productChanged(mixed $state, Get $get, Set $set): void
    {
        self::loadStockContext($state, $get, $set);
        $set('target_ram_mb', null);
        $set('target_storage_total_gb', null);
        $set('sales_configuration_id', null);
        $set('upgrade_recipe_id', null);
        $set('allocation_sources', []);
        $platformId = filled($get('../../marketplace_platform_id')) ? (int) $get('../../marketplace_platform_id') : null;
        $set('invoice_description', app(MarketplaceInvoiceMetadata::class)->enabled($platformId)
            ? app(OrderResponsibilityScopeService::class)->applyProducts(Product::query()->active()->products()->whereKey((int) $state), auth()->user(), $platformId, (int) $get('../../warehouse_id'))->value('name') : null);

        if ((bool) $get('upgraded_configuration')) {
            self::refreshConfigurationSelection($get, $set);
        }
    }

    /** @return array<int, string> */
    private static function allocationSourceOptions(int $productId, int $warehouseId): array
    {
        $user = auth()->user();

        return $user instanceof User && $productId > 0 && $warehouseId > 0
            ? app(InventoryAllocationService::class)->orderSourceOptions($productId, $warehouseId, $user)
            : [];
    }

    private static function targetRamOptions(int $productId): array
    {
        return SalesConfiguration::query()->current()->where('product_id', $productId)->where('active', true)->whereNotNull('target_ram_mb')
            ->distinct()->orderBy('target_ram_mb')->pluck('target_ram_mb')->mapWithKeys(fn ($mb): array => [(string) $mb => self::capacityLabel((int) $mb, 'MB')])->all();
    }

    private static function targetStorageOptions(int $productId): array
    {
        return SalesConfiguration::query()->current()->where('product_id', $productId)->where('active', true)->whereNotNull('target_storage_total_gb')
            ->distinct()->orderBy('target_storage_total_gb')->pluck('target_storage_total_gb')
            ->mapWithKeys(fn ($gb): array => [(string) $gb => self::capacityLabel((float) $gb, 'GB')])->all();
    }

    private static function configurationOptions(string $search, Get $get): array
    {
        $search = mb_strtolower(trim($search));

        return collect(self::matchingConfigurationOptions($get))
            ->filter(fn (string $label): bool => $search === '' || str_contains(mb_strtolower($label), $search))
            ->all();
    }

    private static function matchingConfigurationOptions(Get $get): array
    {
        $query = SalesConfiguration::query()->current()
            ->where('product_id', (int) $get('product_id'))
            ->where('active', true);
        if (filled($get('target_ram_mb'))) {
            $query->where('target_ram_mb', (int) $get('target_ram_mb'));
        }
        if (filled($get('target_storage_total_gb'))) {
            $query->where('target_storage_total_gb', $get('target_storage_total_gb'));
        }

        return $query->orderBy('display_name')->get(['id', 'display_name'])
            ->filter(fn (SalesConfiguration $configuration): bool => self::recipeOptions($configuration->id) !== [])
            ->mapWithKeys(fn (SalesConfiguration $configuration): array => [$configuration->id => $configuration->display_name])
            ->all();
    }

    private static function configurationTargetChanged(Get $get, Set $set): void
    {
        $set('sales_configuration_id', null);
        $set('upgrade_recipe_id', null);
        self::refreshConfigurationSelection($get, $set);
    }

    private static function refreshConfigurationSelection(Get $get, Set $set): void
    {
        $options = self::matchingConfigurationOptions($get);
        $current = filled($get('sales_configuration_id')) ? (int) $get('sales_configuration_id') : null;

        if (count($options) === 1) {
            $configurationId = (int) array_key_first($options);
            if ($current !== $configurationId) {
                $set('sales_configuration_id', $configurationId);
                self::configurationChanged($configurationId, $get, $set);
            }

            return;
        }

        if ($current !== null && ! array_key_exists($current, $options)) {
            $set('sales_configuration_id', null);
            $set('upgrade_recipe_id', null);
        }
    }

    private static function recipeOptions(int $configurationId): array
    {
        if ($configurationId < 1) {
            return [];
        }

        return UpgradeRecipe::query()->with(['salesConfiguration.product.hardwareProfile', 'lines.installComponent.product', 'lines.recoveredComponent.product'])
            ->where('sales_configuration_id', $configurationId)->where('active', true)
            ->orderByDesc('preferred')->orderBy('priority')->limit(30)->get()
            ->filter(fn (UpgradeRecipe $recipe): bool => app(UpgradeRecipeValidationService::class)->validate($recipe)->valid)
            ->mapWithKeys(fn (UpgradeRecipe $recipe): array => [$recipe->id => $recipe->name.($recipe->preferred ? ' · Preferred' : '')])->all();
    }

    private static function configurationChanged(mixed $state, Get $get, Set $set): void
    {
        $options = self::recipeOptions((int) $state);
        $set('upgrade_recipe_id', array_key_first($options));
        if (self::allowed(OrderPermission::EditSellingPrice)) {
            $suggested = self::suggestedPriceValue((int) $get('product_id'), (int) $state);
            if ($suggested !== null) {
                $set('selling_price', $suggested);
            }
        }
    }

    private static function recipeSummary(int $recipeId): string
    {
        $recipe = UpgradeRecipe::query()->with(['lines.installComponent', 'lines.recoveredComponent'])->find($recipeId);
        if ($recipe === null) {
            return 'Select a valid Build Method.';
        }

        return $recipe->lines->map(function ($line): string {
            $component = $line->installComponent?->specification ?? $line->recoveredComponent?->specification;

            return $line->operation->label().($component ? ": {$component}" : '').($line->target_slot_key ? " → {$line->target_slot_key}" : '');
        })->join('; ');
    }

    private static function configurationSummary(int $configurationId): string
    {
        $configuration = SalesConfiguration::query()->current()->whereKey($configurationId)->first([
            'id', 'display_name', 'target_ram_mb', 'target_storage_total_gb',
        ]);
        if ($configuration === null) {
            return 'Select a valid configuration.';
        }

        $targets = collect([
            $configuration->target_ram_mb === null ? null : 'RAM: '.self::capacityLabel($configuration->target_ram_mb, 'MB'),
            $configuration->target_storage_total_gb === null ? null : 'Storage: '.self::capacityLabel((float) $configuration->target_storage_total_gb, 'GB'),
        ])->filter()->implode(' · ');

        return $configuration->display_name.($targets === '' ? '' : " — {$targets}");
    }

    private static function suggestedPrice(int $productId, int $configurationId): string
    {
        $value = self::suggestedPriceValue($productId, $configurationId);

        return $value === null ? 'Select a valid configuration.' : AedMoney::format($value);
    }

    private static function suggestedPriceValue(int $productId, int $configurationId): ?string
    {
        $product = Product::query()->products()->find($productId, ['id', 'selling_price']);
        $configuration = SalesConfiguration::query()->current()->where('product_id', $productId)->whereKey($configurationId)->where('active', true)->first(['default_selling_price', 'suggested_selling_addon']);
        if ($product === null || $configuration === null) {
            return null;
        }
        if ($configuration->default_selling_price !== null) {
            return (string) $configuration->default_selling_price;
        }
        if ($product->selling_price === null) {
            return null;
        }

        return bcadd((string) $product->selling_price, (string) $configuration->suggested_selling_addon, 2);
    }

    private static function configurationWarning(Get $get): string
    {
        $productId = (int) $get('product_id');
        $product = Product::query()->products()
            ->with('hardwareProfile:id,product_id')
            ->find($productId, ['id']);
        if ($product?->hardwareProfile === null) {
            return 'Hardware profile incomplete.';
        }
        $count = count(self::matchingConfigurationOptions($get));
        if ($count === 0) {
            return 'No valid current configuration and build recipe match the selected targets.';
        }

        return "{$count} valid current configuration(s) match the selected targets. Component availability is validated when the Order is reserved.";
    }

    private static function capacityLabel(float|int $value, string $unit): string
    {
        if ($unit === 'MB' && $value >= 1024 && $value % 1024 === 0) {
            return ((int) $value / 1024).' GB';
        }

        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.').' '.$unit;
    }

    private static function platformChanged(mixed $state, Get $get, Set $set): void
    {
        $platformId = filled($state) ? (int) $state : null;
        $set('invoice_customer_name', null);
        $set('invoice_customer_address', null);
        $set('invoice_customer_trn', null);
        $locations = app(OrderFulfillmentLocationService::class)->options($platformId);
        $currentLocation = (int) $get('warehouse_id');
        if ($platformId !== null || ! array_key_exists($currentLocation, $locations)) {
            $set('warehouse_id', $platformId === null ? app(OrderFulfillmentLocationService::class)->defaultId() : null);
        }

        foreach (array_keys($get('items') ?? []) as $key) {
            $set("items.{$key}.invoice_description", null);
        }

        self::shipmentLocationChanged($get, $set);
    }

    private static function shipmentLocationChanged(Get $get, Set $set): void
    {
        $set('confirm_physical_shipment', false);
        $set('confirm_qc_override', false);
        self::clearIneligibleOverride($get, $set);
        $platformId = filled($get('marketplace_platform_id')) ? (int) $get('marketplace_platform_id') : null;
        $warehouseId = (int) $get('warehouse_id');
        $canPrefillTitle = $warehouseId > 0 && app(MarketplaceInvoiceMetadata::class)->enabled($platformId);
        foreach ($get('items') ?? [] as $key => $item) {
            $set("items.{$key}.allocation_sources", []);
            if ($canPrefillTitle && filled($item['product_id'] ?? null) && blank($item['invoice_description'] ?? null)) {
                $title = app(OrderResponsibilityScopeService::class)->applyProducts(
                    Product::query()->active()->products()->whereKey((int) $item['product_id']), auth()->user(), $platformId, $warehouseId,
                )->value('name');
                $set("items.{$key}.invoice_description", $title);
            }
        }

        self::refreshStockContexts($get, $set);
    }

    private static function refreshStockContexts(Get $get, Set $set): void
    {
        $items = $get('items');

        if (! is_array($items) || $items === []) {
            return;
        }

        $warehouseId = (int) $get('warehouse_id');
        $productIds = collect($items)->pluck('product_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        $inventories = ProductInventory::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->get(['product_id', 'available_quantity', 'reserved_quantity', 'qc_pending_quantity'])
            ->keyBy('product_id');

        foreach ($items as $key => $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $set(
                "items.{$key}.stock_context",
                $productId > 0 && $warehouseId > 0 ? self::stockContextFromInventory($inventories->get($productId)) : null,
            );
        }
    }

    private static function stockContext(int $productId, int $warehouseId): string
    {
        $inventory = ProductInventory::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->first(['available_quantity', 'reserved_quantity', 'qc_pending_quantity']);

        return self::stockContextFromInventory($inventory);
    }

    private static function stockContextFromInventory(?ProductInventory $inventory): string
    {
        $available = $inventory?->available_quantity ?? 0;
        $reserved = $inventory?->reserved_quantity ?? 0;
        $sellable = $available - $reserved;
        $qcPending = $inventory?->qc_pending_quantity ?? 0;
        $warning = $sellable <= 0 && $qcPending > 0
            ? ' — Awaiting QC'
            : ($sellable <= 0 ? ' — Out of stock' : ($sellable <= 2 ? ' — Low stock' : ''));

        return "Available: {$available} | Reserved: {$reserved} | Sellable: {$sellable} | QC Pending: {$qcPending}{$warning}";
    }

    private static function lineTotal(Get $get): string
    {
        $quantity = max(0, (int) $get('quantity'));
        $price = $get->string('selling_price', isNullable: true);

        return $price === null || ! function_exists('bcmul') ? 'AED 0.00' : AedMoney::format(bcmul((string) $quantity, $price, 2));
    }

    private static function allowed(OrderPermission $permission): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(OrderAuthorization::class)->allows($user, $permission);
    }
}
