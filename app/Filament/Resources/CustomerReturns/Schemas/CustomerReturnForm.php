<?php

namespace App\Filament\Resources\CustomerReturns\Schemas;

use App\Enums\CustomerReturnPermission;
use App\Enums\CustomerReturnReason;
use App\Enums\InventoryLocationType;
use App\Enums\MarketplaceReturnHandlingMode;
use App\Enums\OrderStatus;
use App\Models\CustomerReturnItem;
use App\Models\Order;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Orders\AfterSalesOrderReferenceService;
use App\Services\Orders\OrderShipmentStockCorrectionService;
use App\Services\Returns\CustomerReturnReadService;
use App\Services\UserTimezoneResolver;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class CustomerReturnForm
{
    public static function configure(Schema $schema, bool $workspace = false): Schema
    {
        return $schema->components([
            Section::make('Sales Order')->columns(2)->schema([
                Select::make('order_id')->label('Order ID / Marketplace Order ID')
                    ->default(fn (): ?int => request()->integer('order_id') ?: null)
                    ->getSearchResultsUsing(fn (string $search): array => self::fulfilledOrderSearch($search))
                    ->getOptionLabelUsing(fn ($value): ?string => self::fulfilledOrderLabel($value))
                    ->searchPrompt('Search by TPZ ONE Order Number or Marketplace Order ID.')
                    ->noSearchResultsMessage('No eligible fulfilled Orders found.')
                    ->searchable()->required()->live()
                    ->afterStateUpdated(function ($state, Set $set): void {
                        $marketplace = self::requiresMarketplaceDisposition($state);
                        $set('receiving_warehouse_id', $marketplace ? null : (self::fulfillmentWarehouse($state)?->marketplacePlatform?->default_return_receiving_warehouse_id ?? Warehouse::query()->where('is_default', true)->value('id')));
                        $set('physical_received', false);
                        $set('received_date', CarbonImmutable::now(app(UserTimezoneResolver::class)->resolve())->toDateString());
                        $itemId = self::singleFulfillmentItemId($state);
                        $set('items', $itemId === null ? [['quantity' => 1]] : [[
                            'order_fulfillment_item_id' => $itemId,
                            'quantity' => 1,
                        ]]);
                    }),
                Text::make(fn (Get $get): string => self::orderContext($get('order_id')))
                    ->visible(fn (Get $get): bool => filled($get('order_id'))),
            ]),
            Section::make('Return items')->description($workspace ? 'Select eligible quantities. Initial condition does not replace company QC.' : 'Select each product and quantity. Use Save Pending if any inspection is unfinished.')->schema([
                Repeater::make('items')->minItems(1)->defaultItems(1)->reorderable(false)->schema([
                    Select::make('order_fulfillment_item_id')->label('Product · SKU and returnable units')->options(function ($get): array {
                        return self::eligibleProductOptions($get('../../order_id'));
                    })->getOptionLabelUsing(fn ($value, Get $get) => self::eligibleProductOptions($get('../../order_id'))[(int) $value] ?? null)->required()->distinct()->searchable()->live(),
                    TextInput::make('quantity')->live(onBlur: true)->label('Return Qty')->integer()->minValue(1)->default(1)->required(),
                    ToggleButtons::make('condition')->label('Reported condition · company QC still required')->inline()->live()->options(['sellable' => 'Sellable', 'non_sellable' => 'Non-Sellable', 'mixed' => 'Mixed'])->visible($workspace)->required($workspace),
                    Text::make(fn (Get $get): string => self::destinationSummary($get('../../order_id'), $get('condition'), $get('../../receiving_warehouse_id')))->visible($workspace)->columnSpanFull(),
                    TextInput::make('initial_sellable')->live(onBlur: true)->label('Sellable units · remaining units non-sellable')->integer()->minValue(1)->maxValue(fn (Get $get) => max(0, (int) $get('quantity') - 1))->required()->visible(fn (Get $get) => $workspace && $get('condition') === 'mixed'),
                    Select::make('return_reason')->options(collect(CustomerReturnReason::cases())->mapWithKeys(fn ($r) => [$r->value => $r->label()])->all())->required(),
                    Textarea::make('reason_notes')->maxLength(2000),
                    Select::make('qc_outcome')->label('QC result')->options([
                        'pending' => 'Pending inspection', 'pass' => 'PASS — return to sellable',
                        'fail' => 'FAIL — move to damaged stock',
                        'mixed' => 'Mixed — split PASS and FAIL quantities',
                        'quarantine' => 'Wrong / Different Item, serial mismatch or empty package — hold for review',
                    ])->default('pending')->required()->live()
                        ->visible(fn (Get $get): bool => ! $workspace && (bool) $get('../../physical_received') && app(CustomerReturnAuthorization::class)->allows(auth()->user(), CustomerReturnPermission::Inspect)),
                    Select::make('problem_type')->label('Actual problem')->options(fn (Get $get): array => match ($get('qc_outcome')) {
                        'fail', 'mixed' => ['damaged' => 'Damaged', 'defective' => 'Defective', 'missing_accessories' => 'Missing accessories', 'other' => 'Other problem'],
                        'quarantine' => ['wrong_item' => 'Different product', 'serial_mismatch' => 'Serial number does not match', 'empty_package' => 'Empty package'],
                        default => [],
                    })->required(fn (Get $get): bool => in_array($get('qc_outcome'), ['fail', 'mixed', 'quarantine'], true))
                        ->visible(fn (Get $get): bool => in_array($get('qc_outcome'), ['fail', 'mixed', 'quarantine'], true)),
                    TextInput::make('sellable_quantity')->label('PASS quantity')->integer()->minValue(1)
                        ->required(fn (Get $get): bool => $get('qc_outcome') === 'mixed')
                        ->visible(fn (Get $get): bool => $get('qc_outcome') === 'mixed'),
                    TextInput::make('damaged_quantity')->label('FAIL quantity')->integer()->minValue(1)
                        ->required(fn (Get $get): bool => $get('qc_outcome') === 'mixed')
                        ->visible(fn (Get $get): bool => $get('qc_outcome') === 'mixed'),
                    TextInput::make('actual_custody_quantity')->label('Actual Items Received')
                        ->integer()->minValue(0)->helperText('Use 0 for an empty package. These items are not added to the original product inventory.')
                        ->required(fn (Get $get): bool => $get('qc_outcome') === 'quarantine')
                        ->visible(fn (Get $get): bool => $get('qc_outcome') === 'quarantine'),
                    TextInput::make('actual_product_name')->label('Actual item description')->maxLength(255)
                        ->visible(fn (Get $get): bool => $get('qc_outcome') === 'quarantine'),
                    TextInput::make('actual_serial_number')->label('Actual serial number, if present')->maxLength(255)
                        ->visible(fn (Get $get): bool => $get('qc_outcome') === 'quarantine'),
                    Textarea::make('qc_remarks')->label('QC remarks')->maxLength(5000)
                        ->visible(fn (Get $get): bool => in_array($get('qc_outcome'), ['fail', 'mixed', 'quarantine'], true)),
                ])->columns(2),
            ]),
            Text::make(fn (Get $get): string => ($warehouse = self::fulfillmentWarehouse($get('order_id'))) === null ? '' : app(CustomerReturnReadService::class)->returnHandlingGuidance($warehouse))
                ->visible(fn (Get $get): bool => filled($get('order_id'))),
            Text::make($workspace ? 'Save Pending posts no stock. Confirm only the marketplace’s actual disposition.' : 'This order was fulfilled by the marketplace. Save Pending to create its customer return, then record Marketplace Disposition on that return. Request removal only when stock must return from the marketplace to the company.')
                ->visible(fn (Get $get): bool => self::requiresMarketplaceDisposition($get('order_id'))),
            Section::make('Destination and dates')->columns(2)->schema([
                Select::make('receiving_warehouse_id')->label('Returned To')->options(fn () => Warehouse::query()->active()->whereNotIn('location_type', [InventoryLocationType::Transit, InventoryLocationType::MarketplaceFulfilment])->orderByDesc('is_default')->orderBy('name')->pluck('name', 'id')->all())->default(fn () => Warehouse::query()->where('is_default', true)->value('id'))->required(fn (Get $get): bool => ! self::requiresMarketplaceDisposition($get('order_id')))->visible(fn (Get $get): bool => ! self::requiresMarketplaceDisposition($get('order_id')))->searchable(),
                DatePicker::make('return_date')->label('Return Date')->required()->live()
                    ->default(fn (): string => CarbonImmutable::now(app(UserTimezoneResolver::class)->resolve())->toDateString())
                    ->maxDate(fn (): string => CarbonImmutable::now(app(UserTimezoneResolver::class)->resolve())->toDateString())
                    ->helperText('Date the customer/platform return was reported. Physical arrival is recorded separately.'),
                Toggle::make('physical_received')->label('Package physically received at this warehouse')
                    ->helperText('Leave off to save the return as a draft. Turn on only after the package arrives.')
                    ->default(false)->live()->columnSpanFull()
                    ->visible(fn (Get $get): bool => ! self::requiresMarketplaceDisposition($get('order_id')) && auth()->check() && app(CustomerReturnAuthorization::class)
                        ->allows(auth()->user(), CustomerReturnPermission::Receive)),
                DatePicker::make('received_date')->label('Received Date')->required()
                    ->default(fn (): string => CarbonImmutable::now(app(UserTimezoneResolver::class)->resolve())->toDateString())
                    ->minDate(fn (Get $get): ?string => $get('return_date'))
                    ->maxDate(fn (): string => CarbonImmutable::now(app(UserTimezoneResolver::class)->resolve())->toDateString())
                    ->visible(fn (Get $get): bool => (bool) $get('physical_received') && ! self::requiresMarketplaceDisposition($get('order_id')))
                    ->helperText('Actual date the package arrived at the selected company warehouse. This does not backdate stock postings.'),
                Textarea::make('notes')->maxLength(5000)->columnSpanFull(),
                DatePicker::make('disposition_date')->label('Marketplace disposition date')->helperText('Only for Confirm Marketplace Return. No company receipt.')->minDate(fn (Get $get) => $get('return_date'))->maxDate(fn () => now(app(UserTimezoneResolver::class)->resolve())->toDateString())->visible(fn (Get $get) => $workspace && self::requiresMarketplaceDisposition($get('order_id'))),
            ]),
        ]);
    }

    public static function requiresMarketplaceDisposition(mixed $orderId): bool
    {
        $warehouse = self::fulfillmentWarehouse($orderId);

        return $warehouse !== null && app(CustomerReturnReadService::class)->usesMarketplaceDisposition($warehouse);
    }

    public static function orderContext(mixed $orderId): string
    {
        $order = $orderId === null ? null : self::authorizedOrderQuery()->with('platform')->whereKey($orderId)->first();
        if ($order === null) {
            return '';
        }

        $warehouse = app(OrderShipmentStockCorrectionService::class)->effectiveWarehouse($order);

        return 'Customer · '.($order->customer_name ?: 'Not recorded').' · Sales platform: '.($order->platform?->name ?? 'None').' · Original fulfillment warehouse: '.($warehouse?->name ?? 'Unavailable');
    }

    public static function fulfillmentWarehouse(mixed $orderId): ?Warehouse
    {
        $order = $orderId === null ? null : self::authorizedOrderQuery()->whereKey($orderId)->first();

        return $order === null ? null : app(OrderShipmentStockCorrectionService::class)->effectiveWarehouse($order);
    }

    /** @return array<int, string> */
    private static function fulfilledOrderSearch(string $search): array
    {
        $user = auth()->user();

        return $user instanceof User
            ? app(AfterSalesOrderReferenceService::class)->options($user, $search, [OrderStatus::Fulfilled])
            : [];
    }

    private static function fulfilledOrderLabel(mixed $orderId): ?string
    {
        $user = auth()->user();
        if (! $user instanceof User || ! filled($orderId)) {
            return null;
        }

        $order = app(AfterSalesOrderReferenceService::class)
            ->findAuthorized($user, (int) $orderId, [OrderStatus::Fulfilled]);

        return $order ? app(AfterSalesOrderReferenceService::class)->label($order) : null;
    }

    private static function singleFulfillmentItemId(mixed $orderId): ?int
    {
        if (! filled($orderId) || ! self::authorizedOrderQuery()->whereKey((int) $orderId)->exists()) {
            return null;
        }
        $ids = collect(array_keys(self::eligibleProductOptions($orderId)));

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    public static function eligibleProductOptions(mixed $orderId): array
    {
        $order = filled($orderId) ? self::authorizedOrderQuery()->find($orderId) : null;
        if (! $order) {
            return [];
        }

        return app(AfterSalesOrderReferenceService::class)->fulfillmentItems($order, auth()->user())->select('order_fulfillment_items.*')->with('orderItem:id,sku,product_name')
            ->addSelect(['already_returned' => CustomerReturnItem::query()->selectRaw('coalesce(sum(return_quantity),0)')->whereColumn('order_fulfillment_item_id', 'order_fulfillment_items.id')->whereHas('customerReturn', fn ($q) => $q->where('status', '!=', 'cancelled'))])
            ->get()->filter(fn ($i) => $i->quantity > $i->already_returned)->mapWithKeys(fn ($i) => [$i->id => ($i->orderItem->product_name ?: 'Product').' · '.$i->orderItem->sku.' · sold '.$i->quantity.' · returnable '.($i->quantity - $i->already_returned)])->all();
    }

    public static function destinationSummary(mixed $orderId, ?string $condition, mixed $companyId): string
    {
        $w = self::fulfillmentWarehouse($orderId);
        if (! $w) {
            return 'Select an order to see its saved return route.';
        }
        if (! self::requiresMarketplaceDisposition($orderId)) {
            return 'Company receipt → '.(Warehouse::active()->whereKey($companyId)->value('name') ?? 'Select company warehouse').' · required QC before availability';
        }
        $mode = $w->marketplacePlatform?->return_handling_mode;
        $dest = $w->marketplacePlatform?->default_return_receiving_warehouse_id;
        $company = Warehouse::active()->whereKey($dest)->value('name') ?? 'Configured company destination on removal';

        return ($condition !== 'non_sellable' ? 'Sellable → '.$w->name.' · after confirmed disposition. ' : '')
            .($condition !== 'sellable' ? 'Non-Sellable → '.($mode === MarketplaceReturnHandlingMode::AutoReturnNonSellableToCompany ? $company.' via removal, actual receipt and QC' : $w->name.' · held until removal and actual receipt') : '');
    }

    private static function authorizedOrderQuery(): Builder
    {
        $user = auth()->user();

        return $user instanceof User
            ? app(AfterSalesOrderReferenceService::class)->query($user)
            : Order::query()->whereRaw('1 = 0');
    }
}
