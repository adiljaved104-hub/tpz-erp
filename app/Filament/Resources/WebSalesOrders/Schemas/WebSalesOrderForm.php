<?php

namespace App\Filament\Resources\WebSalesOrders\Schemas;

use App\Enums\ProductCondition;
use App\Enums\ProductMatchContext;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesDeliveryType;
use App\Enums\WebSalesPermission;
use App\Exceptions\DefaultWarehouseException;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductInventory;
use App\Models\SalesConfiguration;
use App\Models\Supplier;
use App\Models\UpgradeRecipe;
use App\Models\User;
use App\Services\Authorization\WebSalesAuthorization;
use App\Services\DefaultWarehouseService;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Orders\WebSalesCustomerLookupService;
use App\Services\Orders\WebSalesReadService;
use App\Services\ProductIntelligence\ProductSearchOptions;
use App\Services\Products\OperationalProductDisplay;
use App\Services\Qc\RenewedQcRequirement;
use App\Support\AedMoney;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class WebSalesOrderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Customer & Sale')->description('Search a previous Web Sales customer, or enter a new customer. Main Warehouse and the logged-in Sales Employee are selected automatically.')->schema([
                Select::make('existing_customer_order_id')->label('Find Existing Customer')->placeholder('Search by customer name or phone')
                    ->searchable()->dehydrated(false)->searchPrompt('Type at least 2 characters.')
                    ->getSearchResultsUsing(fn (string $search): array => self::customerOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => self::customerLabel((int) $value))
                    ->live()->afterStateUpdated(fn ($state, Set $set) => self::customerSelected($state, $set))
                    ->helperText('Selecting a result copies its latest saved details into this sale. The customer master is not changed.')
                    ->columnSpanFull(),
                TextInput::make('customer_name')->label('Customer Name')->required()->maxLength(255),
                TextInput::make('invoice_customer_trn')->label('Customer TRN Number (optional)')->maxLength(15)
                    ->rules(['nullable', 'string', 'regex:/^[0-9]{15}$/'])->extraInputAttributes(['inputmode' => 'numeric']),
                TextInput::make('customer_phone')->label('WhatsApp / Phone')->required()->maxLength(40)
                    ->placeholder('+971 50 123 4567')->live(onBlur: true)
                    ->afterStateUpdated(fn ($state, Get $get, Set $set) => self::suggestCustomer($state, $get, $set)),
                Select::make('web_sales_channel')->label('Channel')->options(WebSalesChannel::class)
                    ->default(WebSalesChannel::WhatsApp->value)->required()->native(false),
                Textarea::make('customer_address')->label('Address')->rows(3)->maxLength(2000)->columnSpanFull(),
                Hidden::make('idempotency_key')->default(fn (): string => (string) str()->uuid()),
            ])->columns(['default' => 1, 'md' => 2])->compact(),
            Section::make('Products')->description('Select Main Warehouse stock or source a new item for this sale.')->schema([
                Repeater::make('items')->schema([
                    Select::make('source_type')->label('Stock Source')->options(['existing_product' => 'Existing Product', 'manual_sourced' => 'Manual Sourced Product'])->default('existing_product')->required(fn (Get $get): bool => $get('source_type') === 'manual_sourced')->live()
                        ->afterStateUpdated(function ($state, Set $set): void {
                            if ($state !== 'manual_sourced') {
                                $set('product_id', null);
                            }
                            $set('stock_context', null);
                            $set('allocation_sources', []);
                            $set('upgraded_configuration', false);
                            $set('sales_configuration_id', null);
                            $set('upgrade_recipe_id', null);
                        })->columnSpan(['default' => 1, 'md' => 6, 'lg' => 12]),
                    Select::make('product_id')->label(fn (Get $get): string => $get('source_type') === 'manual_sourced' ? 'Find Existing Catalog Product (Optional)' : 'Product')->placeholder('Search by SKU or product name')
                        ->searchable()->searchPrompt('Search the catalog, including products with zero stock.')
                        ->noSearchResultsMessage('No matching catalog products found. Enter a new product below in Manual Sourcing.')
                        ->getSearchResultsUsing(fn (string $search, Get $get): array => self::productOptions($search, $get('source_type') === 'manual_sourced'))
                        ->getOptionLabelUsing(fn ($value): ?string => self::productLabel((int) $value))
                        ->disableOptionWhen(fn ($value, Get $get): bool => $get('source_type') !== 'manual_sourced' && self::sellableQuantity((int) $value) < 1)
                        ->validationMessages(['in' => 'Select an active Product authorized for your Main Warehouse responsibilities.'])
                        ->required(fn (Get $get): bool => $get('source_type') !== 'manual_sourced')->live()->columnSpan(['default' => 1, 'md' => 6, 'lg' => 12])
                        ->afterStateUpdated(fn ($state, Set $set) => self::productChanged($state, $set))
                        ->helperText(fn (Get $get): string => ($get('source_type') === 'manual_sourced'
                            ? 'Search and reuse an existing SKU, including zero-stock items. If not found, leave blank to create a new product. Manual sourcing does not consume existing warehouse stock.'
                            : 'Catalog search shows Main Warehouse sellable stock, including zero-stock items. Use Manual Sourced Product if the required quantity is unavailable.').($get('stock_context') ? ' '.$get('stock_context') : '')),
                    Placeholder::make('selected_product_title')->label('Selected Product')->content(fn (Get $get): ?string => self::selectedProductTitle($get('product_id')))
                        ->visible(fn (Get $get): bool => filled($get('product_id')))
                        ->columnSpanFull()
                        ->extraAttributes(['class' => 'whitespace-normal break-words [overflow-wrap:anywhere]']),
                    Placeholder::make('manual_catalog_reuse_note')->label('Existing Product / SKU')->content('The selected catalog product will be reused for this purchase. No duplicate SKU will be created or existing warehouse stock consumed.')->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && filled($get('product_id')))->columnSpanFull(),
                    TextInput::make('manual_description')->label('New Product Name / Description')->maxLength(255)->required(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('product_id')))->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('product_id')))->columnSpan(['default' => 1, 'md' => 6, 'lg' => 12]),
                    Select::make('manual_brand')->label('Brand')->options(fn (): array => ProductBrand::query()->active()->orderBy('name')->pluck('name', 'name')->all())->searchable()->required(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('product_id')))->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('product_id')))->columnSpan(['default' => 1, 'md' => 3, 'lg' => 3]),
                    Select::make('manual_category')->label('Category')->options(fn (): array => ProductCategory::query()->active()->orderBy('name')->pluck('name', 'name')->all())->searchable()
                        ->required(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('product_id')))
                        ->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('product_id')))->columnSpan(['default' => 1, 'md' => 3, 'lg' => 3]),
                    TextInput::make('manual_model')->label('Model')->maxLength(160)->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('product_id')))->columnSpan(['default' => 1, 'md' => 3, 'lg' => 3]),
                    Select::make('manual_condition')->label('Condition')->options(ProductCondition::class)->default('new')->required(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('product_id')))->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('product_id')))->columnSpan(['default' => 1, 'md' => 3, 'lg' => 3]),
                    Select::make('supplier_id')->label('Supplier (Optional)')->options(fn (): array => Supplier::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()->placeholder('No Supplier')->live()
                        ->afterStateUpdated(fn ($state, Set $set) => filled($state) ? $set('supplier_name', null) : null)
                        ->helperText('Select an existing supplier, enter a supplier name below, or leave both blank like Quick Purchase.')
                        ->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced')->columnSpan(['default' => 1, 'md' => 4, 'lg' => 4]),
                    TextInput::make('supplier_name')->label('Supplier Name (Optional)')->maxLength(255)
                        ->placeholder('Type supplier name if not in the list')
                        ->helperText('Recorded on the sale and purchase notes. Does not create a Supplier master record.')
                        ->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced' && blank($get('supplier_id')))
                        ->columnSpan(['default' => 1, 'md' => 4, 'lg' => 4]),
                    TextInput::make('actual_unit_cost')->label('Actual Purchase Cost')->prefix('AED')->numeric()->required(fn (Get $get): bool => $get('source_type') === 'manual_sourced')->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced')->columnSpan(['default' => 1, 'md' => 4, 'lg' => 4])->rule('regex:/^\d{1,13}(?:\.\d{1,4})?$/'),
                    Hidden::make('purchase_currency')->default('AED')->dehydrated(fn (Get $get): bool => $get('source_type') === 'manual_sourced'),
                    TextInput::make('purchased_on')->label('Purchase Date')->type('date')->default(now()->toDateString())->required(fn (Get $get): bool => $get('source_type') === 'manual_sourced')->visible(fn (Get $get): bool => $get('source_type') === 'manual_sourced')->columnSpan(['default' => 1, 'md' => 4, 'lg' => 4]),
                    Hidden::make('source_mode')->default('supplier_direct')->dehydrated(),
                    TextInput::make('quantity')->numeric()->integer()->minValue(1)->default(1)->required()->live(onBlur: true)->columnSpan(['default' => 1, 'md' => 4, 'lg' => 4]),
                    TextInput::make('selling_price')->label('Selling Price')->prefix('AED')->required()
                        ->rule('regex:/^\d{1,13}(?:\.\d{1,2})?$/')->live(onBlur: true)->columnSpan(['default' => 1, 'md' => 4, 'lg' => 4]),
                    Placeholder::make('line_total')->label('Line Total')->content(fn (Get $get): string => self::lineTotal($get))->columnSpan(['default' => 1, 'md' => 4, 'lg' => 4]),
                    Repeater::make('allocation_sources')->label('Stock Source / Consume From')
                        ->visible(fn (Get $get): bool => $get('source_type') !== 'manual_sourced' && auth()->user() instanceof User && app(InventoryAllocationService::class)->canSelectOrderSources(auth()->user()))
                        ->dehydrated(fn (Get $get): bool => $get('source_type') !== 'manual_sourced' && auth()->user() instanceof User && app(InventoryAllocationService::class)->canSelectOrderSources(auth()->user()))
                        ->helperText('Reserved stock is unavailable. Add rows to split this sale line across authorized Employee, Team, or System sources.')
                        ->schema([
                            Select::make('account_id')->label('Allocation Holder')
                                ->options(fn (Get $get): array => self::allocationSourceOptions((int) $get('../../product_id')))
                                ->required()->searchable()->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                            TextInput::make('quantity')->label('Consume Qty')->numeric()->integer()->minValue(1)->required(),
                        ])->columns(['default' => 1, 'md' => 2])->defaultItems(0)
                        ->required(fn (Get $get): bool => self::allocationSourceOptions((int) $get('product_id')) !== [])
                        ->addActionLabel('Split Across Another Source')->columnSpanFull(),
                    Toggle::make('upgraded_configuration')->label('Upgraded Configuration')->live()->columnSpanFull()->visible(fn (Get $get): bool => $get('source_type') !== 'manual_sourced')
                        ->afterStateUpdated(function ($state, Set $set): void {
                            if (! $state) {
                                $set('sales_configuration_id', null);
                                $set('upgrade_recipe_id', null);
                            }
                        }),
                    Select::make('sales_configuration_id')->label('Valid Configuration')->searchable()->live()->columnSpan(['default' => 1, 'md' => 3, 'lg' => 4])
                        ->getSearchResultsUsing(fn (string $search, Get $get): array => self::configurationOptions((int) $get('product_id'), $search))
                        ->getOptionLabelUsing(fn ($value): ?string => SalesConfiguration::query()->whereKey((int) $value)->value('display_name'))
                        ->required(fn (Get $get): bool => (bool) $get('upgraded_configuration'))
                        ->visible(fn (Get $get): bool => $get('source_type') !== 'manual_sourced' && (bool) $get('upgraded_configuration'))
                        ->afterStateUpdated(function ($state, Set $set): void {
                            $set('upgrade_recipe_id', array_key_first(self::recipeOptions((int) $state)));
                        }),
                    Select::make('upgrade_recipe_id')->label('Build Method')->columnSpan(['default' => 1, 'md' => 3, 'lg' => 4])
                        ->options(fn (Get $get): array => self::recipeOptions((int) $get('sales_configuration_id')))
                        ->required(fn (Get $get): bool => (bool) $get('upgraded_configuration'))
                        ->visible(fn (Get $get): bool => (bool) $get('upgraded_configuration')),
                    Placeholder::make('upgrade_summary')->label('Configuration')->columnSpan(['default' => 1, 'md' => 6, 'lg' => 4])
                        ->content(fn (Get $get): string => self::upgradeSummary((int) $get('sales_configuration_id'), (int) $get('upgrade_recipe_id')))
                        ->visible(fn (Get $get): bool => (bool) $get('upgraded_configuration')),
                    Hidden::make('stock_context')->dehydrated(false),
                ])->columns(['default' => 1, 'md' => 6, 'lg' => 12])->compact()->reorderable(false)->minItems(1)->defaultItems(1)->addActionLabel('Add Product / Configuration')->columnSpanFull()->live(),
            ])->compact()->columnSpanFull(),
            Section::make('Delivery')->schema([
                Select::make('delivery_type')->label('Delivery')->options(WebSalesDeliveryType::class)
                    ->default(WebSalesDeliveryType::Courier->value)->required()->native(false)->live()
                    ->afterStateUpdated(function ($state, Set $set): void {
                        if (self::deliveryValue($state) === WebSalesDeliveryType::ShopPickup->value) {
                            $set('courier_name', null);
                            $set('tracking_number', null);
                        }
                    }),
                TextInput::make('courier_name')->label('Courier Name')->maxLength(100)
                    ->required(fn (Get $get): bool => self::deliveryValue($get('delivery_type')) === WebSalesDeliveryType::Courier->value)
                    ->visible(fn (Get $get): bool => self::deliveryValue($get('delivery_type')) === WebSalesDeliveryType::Courier->value),
                TextInput::make('tracking_number')->label('Tracking / AWB')->maxLength(100)
                    ->visible(fn (Get $get): bool => self::deliveryValue($get('delivery_type')) === WebSalesDeliveryType::Courier->value),
                Textarea::make('notes')->maxLength(5000)->rows(2)->columnSpanFull(),
            ])->columns(3)->compact(),
            Section::make('QC Override')
                ->visible(function (Get $get, Set $set): bool {
                    $eligible = self::eligibleQcOverride(['items' => $get('items') ?? []], auth()->user());
                    if (! $eligible) {
                        $set('qc_override_reason', null);
                        $set('confirm_qc_override', false);
                    }

                    return $eligible;
                })
                ->schema([
                    Textarea::make('qc_override_reason')->label('QC Override Reason')->maxLength(2000),
                    Checkbox::make('confirm_qc_override')->label('I confirm QC assignment / QR requirements are waived and physical stock will be deducted'),
                ]),
            Placeholder::make('normal_qc_route')->hiddenLabel()->content('Save & Confirm reserves stock. Use QC Pending Dispatch for renewed products, or an authorized QC Override.')
                ->visible(fn (Get $get): bool => self::containsRenewed($get('items') ?? [])),
            Section::make('Summary & Actions')->schema([
                Placeholder::make('summary_items')->label('Product Lines')->content(fn (Get $get): int => count((array) $get('items'))),
                Placeholder::make('summary_quantity')->label('Total Quantity')->content(fn (Get $get): int => self::totalQuantity((array) $get('items'))),
                Placeholder::make('summary_total')->label('Sale Total')->content(fn (Get $get): string => AedMoney::format(self::saleTotal((array) $get('items')))),
            ])->columns(['default' => 1, 'md' => 3, 'lg' => 3])->compact(),
        ]);
    }

    public static function containsRenewed(array $items): bool
    {
        return collect($items)->contains(fn (array $item): bool => ($item['source_type'] ?? 'existing_product') === 'manual_sourced'
            && app(RenewedQcRequirement::class)->conditionRequires($item['manual_condition'] ?? null))
            || OrderForm::containsRenewed($items);
    }

    public static function eligibleQcOverride(array $state, ?User $user): bool
    {
        return $user !== null && self::containsRenewed($state['items'] ?? [])
            && ! collect($state['items'] ?? [])->contains(fn (array $item): bool => ($item['source_type'] ?? 'existing_product') === 'manual_sourced')
            && app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::Create)
            && app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::RenewedDirectShip);
    }

    private static function productOptions(string $search, bool $manualSourced = false): array
    {
        $search = trim($search);
        $user = auth()->user();
        if (! $user instanceof User || mb_strlen($search) < 2) {
            return [];
        }
        $warehouse = app(DefaultWarehouseService::class)->operationalDefault();
        if ($warehouse->code !== 'MAIN') {
            return [];
        }

        $matches = app(ProductSearchOptions::class)->search(
            $search,
            ProductMatchContext::WebSales,
            $user,
            $warehouse->id,
        );

        $sellable = ProductInventory::query()->where('warehouse_id', $warehouse->id)
            ->whereIn('product_id', array_keys($matches))->get(['product_id', 'available_quantity', 'reserved_quantity'])->mapWithKeys(function (ProductInventory $inventory): array {
                return [$inventory->product_id => $inventory->sellableQuantity()];
            });
        $products = app(OrderResponsibilityScopeService::class)->applyProducts(
            Product::query()->active()->products()->whereKey(array_keys($matches)), $user, null, $warehouse->id,
        )->with(['brandRelation:id,name', 'categoryRelation:id,name'])->get(OperationalProductDisplay::COLUMNS)->keyBy('id');

        return collect($matches)->mapWithKeys(function (string $compact, int|string $productId) use ($products, $sellable, $manualSourced): array {
            $id = (int) $productId;
            $product = $products->get($id);
            if (! $product instanceof Product) {
                return [];
            }
            $label = self::operationalOptionLabel($product);

            $quantity = (int) ($sellable[$id] ?? 0);
            $availability = $quantity > 0
                ? "Available sellable: {$quantity}"
                : ($manualSourced ? 'Out of Stock · Manual sourcing allowed; no warehouse stock consumed.' : 'Out of Stock · Use Manual Sourced Product.');

            return [$id => $label." — {$availability}"];
        })->all();
    }

    private static function productLabel(int $id): ?string
    {
        $user = auth()->user();
        if (! $user instanceof User || ! app(WebSalesAuthorization::class)->allows($user, WebSalesPermission::Create)) {
            return null;
        }

        try {
            $warehouse = app(DefaultWarehouseService::class)->operationalDefault();
        } catch (DefaultWarehouseException) {
            return null;
        }

        if ($warehouse->code !== 'MAIN') {
            return null;
        }

        $product = Product::query()->active()->products()->with(['brandRelation:id,name', 'categoryRelation:id,name'])
            ->find($id, OperationalProductDisplay::COLUMNS);
        if ($product === null || ! app(OrderResponsibilityScopeService::class)->canAccessProduct($user, $product->id, null, $warehouse->id)) {
            return null;
        }

        return self::operationalOptionLabel($product);
    }

    private static function operationalOptionLabel(Product $product): string
    {
        $display = app(OperationalProductDisplay::class)->format($product);

        return $product->sku.' · '.implode("\n", array_filter([
            $display['heading'], $display['specifications'], $display['details'], $display['identifiers'],
        ]));
    }

    private static function selectedProductTitle(mixed $id): ?string
    {
        $label = filled($id) ? self::productLabel((int) $id) : null;

        return $label === null ? null : str_replace(' · ', "\n", $label);
    }

    private static function productChanged(mixed $state, Set $set): void
    {
        $product = $state ? Product::query()->products()->find((int) $state, ['id', 'selling_price']) : null;
        if ($product === null) {
            $set('stock_context', null);

            return;
        }
        $warehouse = app(DefaultWarehouseService::class)->operationalDefault();
        $inventory = ProductInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->first();
        $sellable = $inventory?->sellableQuantity() ?? 0;
        $set('stock_context', $sellable > 0
            ? "Available: {$sellable} at Main Warehouse."
            : 'Available: 0 at Main Warehouse. This catalog item cannot be reserved; source it through the Manual Sourced Product workflow.');
        $set('sales_configuration_id', null);
        $set('upgrade_recipe_id', null);
        $set('allocation_sources', []);
        if ($product->selling_price !== null) {
            $set('selling_price', $product->selling_price);
        }
    }

    private static function sellableQuantity(int $productId): int
    {
        if ($productId < 1) {
            return 0;
        }

        try {
            $warehouse = app(DefaultWarehouseService::class)->operationalDefault();
        } catch (DefaultWarehouseException) {
            return 0;
        }

        $inventory = ProductInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $productId)->first();

        return $inventory?->sellableQuantity() ?? 0;
    }

    private static function configurationOptions(int $productId, string $search): array
    {
        return SalesConfiguration::query()->current()->where('product_id', $productId)->where('active', true)
            ->where('display_name', 'like', '%'.trim($search).'%')->orderBy('display_name')->limit(30)
            ->pluck('display_name', 'id')->all();
    }

    private static function recipeOptions(int $configurationId): array
    {
        return UpgradeRecipe::query()->where('sales_configuration_id', $configurationId)->where('active', true)
            ->orderByDesc('preferred')->orderBy('priority')->limit(30)->get(['id', 'name', 'preferred'])
            ->mapWithKeys(fn (UpgradeRecipe $recipe): array => [$recipe->id => $recipe->name.($recipe->preferred ? ' · Preferred' : '')])->all();
    }

    private static function upgradeSummary(int $configurationId, int $recipeId): string
    {
        $configuration = SalesConfiguration::query()->find($configurationId, ['display_name']);
        $recipe = UpgradeRecipe::query()->find($recipeId, ['name']);

        return $configuration === null ? 'Select a valid configuration.' : $configuration->display_name.($recipe ? " · {$recipe->name}" : '');
    }

    private static function suggestCustomer(mixed $state, Get $get, Set $set): void
    {
        if (! filled($state) || filled($get('customer_name')) || ! auth()->user() instanceof User) {
            return;
        }
        $normalized = (str_starts_with(trim((string) $state), '+') ? '+' : '').preg_replace('/\D+/', '', (string) $state);
        $order = app(WebSalesReadService::class)->scoped(auth()->user())->where('customer_phone', $normalized)->latest('id')->first(['customer_name', 'customer_address']);
        if ($order?->customer_name) {
            $set('customer_name', $order->customer_name);
            $set('customer_address', $order->customer_address);
        }
    }

    /** @return array<int, string> */
    private static function customerOptions(string $search): array
    {
        $user = auth()->user();

        return $user instanceof User ? app(WebSalesCustomerLookupService::class)->options($user, $search) : [];
    }

    private static function customerLabel(int $orderId): ?string
    {
        $user = auth()->user();
        $details = $user instanceof User ? app(WebSalesCustomerLookupService::class)->details($user, $orderId) : null;

        return $details === null ? null : $details['name'].' · '.$details['phone'];
    }

    private static function customerSelected(mixed $state, Set $set): void
    {
        $user = auth()->user();
        $details = $user instanceof User && filled($state)
            ? app(WebSalesCustomerLookupService::class)->details($user, (int) $state)
            : null;
        if ($details === null) {
            return;
        }

        $set('customer_name', $details['name']);
        $set('customer_phone', $details['phone']);
        $set('customer_address', $details['address']);
    }

    /** @return array<int, string> */
    private static function allocationSourceOptions(int $productId): array
    {
        $user = auth()->user();
        if (! $user instanceof User || $productId < 1) {
            return [];
        }

        return app(InventoryAllocationService::class)->orderSourceOptions(
            $productId,
            app(DefaultWarehouseService::class)->operationalDefault()->id,
            $user,
        );
    }

    /** @param array<int|string, array<string, mixed>> $items */
    private static function totalQuantity(array $items): int
    {
        return collect($items)->sum(fn (array $item): int => max(0, (int) ($item['quantity'] ?? 0)));
    }

    /** @param array<int|string, array<string, mixed>> $items */
    private static function saleTotal(array $items): string
    {
        return collect($items)->reduce(function (string $total, array $item): string {
            if (! is_numeric($item['selling_price'] ?? null)) {
                return $total;
            }

            return bcadd($total, bcmul((string) max(0, (int) ($item['quantity'] ?? 0)), (string) $item['selling_price'], 2), 2);
        }, '0.00');
    }

    private static function lineTotal(Get $get): string
    {
        $price = $get('selling_price');

        return filled($price) && function_exists('bcmul') ? AedMoney::format(bcmul((string) max(0, (int) $get('quantity')), (string) $price, 2)) : 'AED 0.00';
    }

    private static function deliveryValue(mixed $value): mixed
    {
        return $value instanceof WebSalesDeliveryType ? $value->value : $value;
    }
}
