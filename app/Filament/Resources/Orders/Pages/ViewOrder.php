<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Actions\Orders\CancelOrder;
use App\Actions\Orders\FulfillOrder;
use App\Actions\Orders\ReserveDraftOrder;
use App\DTOs\Orders\CancelOrderData;
use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Enums\TaskLinkedType;
use App\Filament\Actions\CreateTaskFromSourceAction;
use App\Filament\Actions\GenerateMarketplaceInvoiceAction;
use App\Filament\Actions\OpenChatDiscussionAction;
use App\Filament\Concerns\InteractsWithQcOrderAssignments;
use App\Filament\Resources\Orders\OrderResource;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Invoices\MarketplaceOrderInvoiceService;
use App\Services\Orders\OrderAmendmentService;
use App\Services\Orders\OrderFulfillmentLocationService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderShipmentStockCorrectionService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ViewOrder extends ViewRecord
{
    use InteractsWithQcOrderAssignments;

    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            GenerateMarketplaceInvoiceAction::make(),
            Action::make('downloadMarketplaceInvoice')->label('Download Tax Invoice')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => app(MarketplaceOrderInvoiceService::class)->summary($this->record, auth()->user())['can_download'])
                ->url(fn (): ?string => app(MarketplaceOrderInvoiceService::class)->summary($this->record, auth()->user())['pdf_url']),
            ...$this->qcOrderActions(),
            OpenChatDiscussionAction::make($this->record),
            CreateTaskFromSourceAction::make(TaskLinkedType::Order, $this->record),
            Action::make('amendOrder')
                ->label('Amend Order')
                ->visible(fn (): bool => app(OrderAmendmentService::class)->canAmend($this->record, auth()->user()))
                ->modalHeading('Controlled Order Amendment')
                ->modalDescription(function (): string {
                    $expires = app(OrderAmendmentService::class)->expiresAt($this->record);

                    return 'Normal window expires '.($expires?->format('d M Y h:i A') ?? 'unknown').'. '
                        .($expires !== null && now()->greaterThan($expires)
                            ? 'You are using an authorized after-window override; it will be recorded.'
                            : 'No override is currently required.');
                })
                ->fillForm(function (): array {
                    $canViewPrice = app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $this->record)
                        && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::EditSellingPrice, $this->record);

                    return [
                        'external_order_number' => $this->record->external_order_number,
                        'items' => $this->record->items()->orderBy('line_number')->get()->map(fn ($item): array => [
                            'id' => $item->id, 'product' => $item->sku.' · '.$item->product_name,
                            'product_id' => $item->product_id,
                            'quantity' => $item->ordered_quantity,
                            'allocation_sources' => [],
                            ...($canViewPrice ? ['selling_price' => $item->selling_price] : []),
                        ])->all(),
                        'idempotency_key' => (string) Str::uuid(),
                    ];
                })
                ->schema([
                    Hidden::make('idempotency_key'),
                    TextInput::make('external_order_number')->label('External Order Number')->maxLength(255),
                    Repeater::make('items')->label('Order Items')->schema([
                        Hidden::make('id'),
                        Hidden::make('product_id'),
                        TextInput::make('product')->label('Product')->disabled()->dehydrated(false),
                        TextInput::make('quantity')->label('Quantity')->numeric()->minValue(1)->required(),
                        TextInput::make('selling_price')->label('Selling Price (AED)')->numeric()->minValue(0)
                            ->visible(fn (): bool => app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $this->record)
                                && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::EditSellingPrice, $this->record)),
                        Repeater::make('allocation_sources')->label('Additional Stock Source')
                            ->visible(fn (): bool => app(InventoryAllocationService::class)->canSelectOrderSources(auth()->user()))
                            ->dehydrated(fn (): bool => app(InventoryAllocationService::class)->canSelectOrderSources(auth()->user()))
                            ->helperText('Required only when increasing this line. The split must equal the added quantity.')
                            ->schema([
                                Select::make('account_id')->label('Consume From')
                                    ->options(fn (Get $get): array => app(InventoryAllocationService::class)->orderSourceOptions(
                                        (int) $get('../../product_id'),
                                        (int) $this->record->warehouse_id,
                                        auth()->user(),
                                    ))
                                    ->required()->searchable()->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                                TextInput::make('quantity')->label('Additional Quantity')->numeric()->integer()->minValue(1)->required(),
                            ])->columns(2)->defaultItems(0)->addActionLabel('Add Stock Source')->columnSpanFull(),
                    ])->addable(false)->deletable(false)->reorderable(false),
                    Textarea::make('reason')->label('Reason for amendment')->required()->minLength(5)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(OrderAmendmentService::class)->amend($this->record, $data, auth()->user());
                    $this->record->refresh();
                    Notification::make()->success()->title('Order amendment recorded')->send();
                }),
            Action::make('correctShipmentStockWarehouse')
                ->label('Correct Shipment Stock Warehouse')
                ->modalHeading('Correct Shipment Stock Warehouse')
                ->modalDescription('Choose the warehouse that actually dispatched this order. ERP restores the original deduction and deducts the same units from the correct warehouse. The original shipment, invoice and recorded costs remain in history.')
                ->modalSubmitActionLabel('Apply Paired Stock Correction')
                ->visible(fn (): bool => app(OrderShipmentStockCorrectionService::class)->canPost($this->record, auth()->user()))
                ->fillForm(fn (): array => [
                    'warehouse_id' => app(OrderAmendmentService::class)->correctedWarehouseId($this->record),
                    'idempotency_key' => (string) Str::uuid(),
                ])
                ->schema([
                    Hidden::make('idempotency_key'),
                    Select::make('warehouse_id')->label('Actual Dispatch Warehouse')->required()->searchable()
                        ->options(fn (): array => array_diff_key(
                            app(OrderFulfillmentLocationService::class)->options($this->record->marketplace_platform_id),
                            [$this->record->warehouse_id => true],
                        )),
                    Textarea::make('reason')->label('Reason and dispatch evidence')->required()->minLength(5)->maxLength(1500),
                    Checkbox::make('confirmed_dispatch')
                        ->label('I verified the actual dispatch warehouse and confirm both stock entries.')->accepted(),
                ])
                ->action(function (array $data, Action $action): void {
                    try {
                        app(OrderShipmentStockCorrectionService::class)->post($this->record, $data, auth()->user());
                    } catch (ValidationException $exception) {
                        Notification::make()->warning()->title('Shipment stock correction blocked')
                            ->body(collect($exception->errors())->flatten()->first())->send();
                        $action->halt();
                    }

                    $this->record->refresh();
                    Notification::make()->success()->title('Shipment warehouse stock corrected')->send();
                }),
            Action::make('postShipmentCorrection')
                ->label('Post-Shipment Correction')
                ->visible(fn (): bool => app(OrderAmendmentService::class)->canCorrectShipped($this->record, auth()->user()))
                ->modalHeading('Post-Shipment Correction')
                ->modalDescription(function (): string {
                    $expires = app(OrderAmendmentService::class)->expiresAt($this->record);

                    return 'Only date, selling price, corrected warehouse and external reference may change. Shipment and inventory history remain unchanged. '
                        .'Normal window expires '.($expires?->format('d M Y h:i A') ?? 'unknown').'. '
                        .($expires !== null && now()->greaterThan($expires) ? 'Authorized after-window override will be recorded.' : 'No override is required.');
                })
                ->modalSubmitActionLabel('Confirm Post-Shipment Correction')
                ->fillForm(function (): array {
                    $canEditPrices = app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $this->record)
                        && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::EditSellingPrice, $this->record);

                    return [
                        'order_date' => $this->record->order_date->format('Y-m-d'),
                        'warehouse_id' => app(OrderAmendmentService::class)->correctedWarehouseId($this->record) ?? $this->record->warehouse_id,
                        'external_order_number' => $this->record->external_order_number,
                        'items' => $canEditPrices ? $this->record->items()->orderBy('line_number')->get()->map(fn ($item): array => [
                            'id' => $item->id, 'product' => $item->sku.' · '.$item->product_name, 'selling_price' => $item->selling_price,
                        ])->all() : [],
                        'idempotency_key' => (string) Str::uuid(),
                    ];
                })
                ->schema([
                    Hidden::make('idempotency_key'),
                    DatePicker::make('order_date')->label('Corrected Order Date')->required()->live(),
                    Select::make('warehouse_id')->label('Corrected Warehouse (shipment stays at original location)')
                        ->helperText('For a stock deduction posted at the wrong warehouse, use Correct Shipment Stock Warehouse.')
                        ->options(fn (): array => app(OrderFulfillmentLocationService::class)->options($this->record->marketplace_platform_id))
                        ->required()->searchable()->live(),
                    TextInput::make('external_order_number')->label('External Order Number')->maxLength(255)->live(onBlur: true),
                    Repeater::make('items')->label('Selling Prices · quantities and products are locked')
                        ->visible(fn (): bool => app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $this->record)
                            && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::EditSellingPrice, $this->record))
                        ->schema([
                            Hidden::make('id'),
                            TextInput::make('product')->label('Product')->disabled()->dehydrated(false),
                            TextInput::make('selling_price')->label('Selling Price (AED)')->numeric()->minValue(0)->required()->live(onBlur: true),
                        ])->addable(false)->deletable(false)->reorderable(false),
                    Placeholder::make('change_preview')->label('Review changed fields before confirming')
                        ->content(fn (Get $get): HtmlString => $this->postShipmentChangePreview($get)),
                    Textarea::make('reason')->label('Reason for correction')->required()->minLength(5)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(OrderAmendmentService::class)->correctShipped($this->record, $data, auth()->user());
                    $this->record->refresh();
                    Notification::make()->success()->title('Post-shipment correction recorded')->send();
                }),
            Action::make('amendmentHistory')
                ->label('Amendment History')
                ->visible(fn (): bool => auth()->user()->can('view', $this->record) && $this->record->amendments()->exists())
                ->modalSubmitAction(false)
                ->modalContent(function () {
                    $canViewPrices = app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $this->record);

                    return view('filament.resources.orders.partials.amendment-history', [
                        'amendments' => $this->record->amendments()->with(['amendedBy:id,name', 'lines' => fn ($query) => $query
                            ->whereNotIn('field', $canViewPrices ? ['recipe_snapshot'] : ['recipe_snapshot', 'selling_price'])
                            ->orderBy('id')])->get(),
                    ]);
                }),
            Action::make('saveAndReserve')
                ->label('Reserve Order')->requiresConfirmation()
                ->modalHeading('Reserve saved Sales Order')
                ->modalDescription('Reserve inventory for this existing Draft. This is separate from a temporary stock reservation.')
                ->modalSubmitActionLabel('Reserve Order')
                ->visible(fn (): bool => $this->record->status === OrderStatus::Draft
                    && auth()->user()->can('update', $this->record)
                    && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::Reserve, $this->record))
                ->fillForm(fn (): array => app(InventoryAllocationService::class)->canSelectOrderSources(auth()->user())
                    ? ['reservation_lines' => $this->record->items()->orderBy('line_number')->get()->map(fn ($item): array => [
                        'item_id' => $item->id,
                        'product' => $item->sku.' · '.$item->product_name,
                        'quantity' => $item->ordered_quantity,
                        'sources' => [],
                    ])->all()] : [])
                ->schema([
                    Repeater::make('reservation_lines')
                        ->label('Stock Sources')
                        ->visible(fn (): bool => app(InventoryAllocationService::class)->canSelectOrderSources(auth()->user()))
                        ->dehydrated(fn (): bool => app(InventoryAllocationService::class)->canSelectOrderSources(auth()->user()))
                        ->helperText('Choose an authorized allocation split when necessary. Leave empty to use the existing automatic allocation rules.')
                        ->schema([
                            Hidden::make('item_id'),
                            TextInput::make('product')->disabled()->dehydrated(false),
                            TextInput::make('quantity')->disabled()->dehydrated(false),
                            Repeater::make('sources')->label('Allocation Sources')->defaultItems(0)
                                ->schema([
                                    Select::make('account_id')->label('Allocation Source')
                                        ->options(function (Get $get): array {
                                            $item = $this->record->items()->find((int) $get('../../item_id'));

                                            return $item ? app(InventoryAllocationService::class)->orderSourceOptions(
                                                $item->product_id, $this->record->warehouse_id, auth()->user(),
                                            ) : [];
                                        })
                                        ->required()->searchable()->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                                    TextInput::make('quantity')->label('Source Quantity')->required()->integer()->minValue(1),
                                ])->columns(2)->addActionLabel('Add Stock Source')->columnSpanFull(),
                        ])->addable(false)->deletable(false)->reorderable(false),
                ])
                ->action(function (array $data): void {
                    $sources = [];
                    foreach ($data['reservation_lines'] ?? [] as $line) {
                        $itemId = (int) ($line['item_id'] ?? 0);
                        foreach ($line['sources'] ?? [] as $source) {
                            $accountId = (int) ($source['account_id'] ?? 0);
                            $quantity = (int) ($source['quantity'] ?? 0);
                            if ($itemId < 1 || $accountId < 1 || $quantity < 1 || isset($sources[$itemId][$accountId])) {
                                throw ValidationException::withMessages(['reservation_lines' => 'Choose each valid stock source once per order line.']);
                            }
                            $sources[$itemId][$accountId] = $quantity;
                        }
                    }
                    app(ReserveDraftOrder::class)->handle($this->record, auth()->user(), $sources === [] ? null : $sources);
                    $this->record->refresh();
                    Notification::make()->success()->title('Sales Order reserved')->send();
                }),
            Action::make('saveAsShipped')
                ->label('Save as Shipped')->color('success')->requiresConfirmation()
                ->disabled(fn (): bool => ! $this->qcDispatchReady())
                ->tooltip('Renewed lines require current QC devices and QC Dispatch Ship permission.')
                ->modalDescription('Confirm that every Product on this Order has physically left the Warehouse.')
                ->visible(fn (): bool => $this->record->status === OrderStatus::Reserved && auth()->user()->can('order.fulfill', $this->record))
                ->action(function (): void {
                    $result = $this->runWithActionFeedback(fn () => app(FulfillOrder::class)->handle($this->record, (string) str()->uuid(), auth()->user()), 'Order could not be shipped');
                    if ($result !== null) {
                        $this->record->refresh();
                    }
                }),
            Action::make('directShipRenewed')->label('Ship with QC Override')->color('warning')->requiresConfirmation()
                ->modalHeading('Ship with QC Override')
                ->modalDescription('QC readiness, device assignment and QR scan requirements will be waived for this shipment. Physical stock will be deducted. Failed/rework QC, unavailable stock, reservations and responsibility restrictions remain enforced. Configured marketplace invoices may be issued separately after shipment. No bank receipt or accounting posting is created.')
                ->modalSubmitActionLabel('Confirm Direct Shipment')
                ->schema([
                    Hidden::make('idempotency_key')->default(fn (): string => (string) Str::uuid())->rules(['required', 'uuid']),
                    Textarea::make('reason')->label('QC Override Reason')->required()->minLength(5)->maxLength(2000),
                ])
                ->visible(fn (): bool => app(OrderService::class)->canDirectShipRenewedPlatform($this->record, auth()->user()))
                ->action(function (array $data): void {
                    $result = $this->runWithActionFeedback(fn () => app(OrderService::class)->fulfillRenewedDirect(
                        $this->record, $data['idempotency_key'], auth()->user(), $data['reason'], 'web',
                    ), 'Order could not be direct shipped');
                    if ($result !== null) {
                        $this->record = $result;
                        Notification::make()->success()->title('Shipped (QC Override)')->body($this->record->reference)
                            ->actions([Action::make('openOrder')->label('Open Sales Order')->url(OrderResource::getUrl('view', ['record' => $this->record]))])->send();
                    }
                }),
            Action::make('cancel')
                ->label('Cancel Order')->color('danger')->requiresConfirmation()
                ->schema([Textarea::make('reason')->required()->maxLength(2000)])
                ->visible(fn (): bool => in_array($this->record->status, [OrderStatus::Draft, OrderStatus::Reserved], true) && auth()->user()->can('cancel', $this->record))
                ->action(fn (array $data) => app(CancelOrder::class)->handle(
                    $this->record,
                    new CancelOrderData($data['reason'], (string) str()->uuid()),
                    auth()->user(),
                )),
        ];
    }

    private function postShipmentChangePreview(Get $get): HtmlString
    {
        $changes = [];
        $date = $get('order_date');
        if (filled($date) && $date !== $this->record->order_date->format('Y-m-d')) {
            $changes[] = 'Order Date: '.e($this->record->order_date->format('Y-m-d')).' → '.e($date);
        }
        $currentWarehouseId = app(OrderAmendmentService::class)->correctedWarehouseId($this->record) ?? $this->record->warehouse_id;
        if (filled($get('warehouse_id')) && (int) $get('warehouse_id') !== $currentWarehouseId) {
            $changes[] = 'Corrected Warehouse: '.e((string) $currentWarehouseId).' → '.e((string) $get('warehouse_id'));
        }
        $external = trim((string) $get('external_order_number')) ?: null;
        if ($external !== $this->record->external_order_number) {
            $changes[] = 'External Reference: '.e($this->record->external_order_number ?? '—').' → '.e($external ?? '—');
        }
        if (app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $this->record)) {
            $original = $this->record->items()->pluck('selling_price', 'id');
            foreach ((array) $get('items') as $line) {
                $id = (int) ($line['id'] ?? 0);
                if ($original->has($id) && isset($line['selling_price']) && is_numeric($line['selling_price']) && bccomp((string) $line['selling_price'], (string) $original[$id], 2) !== 0) {
                    $changes[] = 'Line #'.e((string) $id).' Selling Price: '.e((string) $original[$id]).' → '.e((string) $line['selling_price']);
                }
            }
        }

        return new HtmlString($changes === []
            ? '<span class="text-gray-500">No changed fields yet.</span>'
            : '<ul class="list-disc space-y-1 ps-5 font-semibold text-warning-700 dark:text-warning-400"><li>'.implode('</li><li>', $changes).'</li></ul>');
    }
}
