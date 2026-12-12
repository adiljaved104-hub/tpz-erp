<?php

namespace App\Filament\Resources\WebSalesOrders\Schemas;

use App\Enums\WebSalesPermission;
use App\Filament\Resources\Orders\Schemas\QcOrderAssignmentSection;
use App\Models\InventoryAllocationAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductInventory;
use App\Models\User;
use App\Services\Authorization\WebSalesAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Orders\WebSalesFinancialSummaryService;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class WebSalesOrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Web Sale')->schema([
                TextEntry::make('reference')->label('Order Ref'),
                TextEntry::make('web_sales_status')->label('Status')->state(fn (Order $record): string => $record->webSalesStatusLabel())->badge(),
                TextEntry::make('order_date')->date('d M Y'),
                TextEntry::make('handledBy.name')->label('Sales Employee'),
                TextEntry::make('customer_name')->label('Customer'),
                TextEntry::make('customer_phone')->label('WhatsApp / Phone'),
                TextEntry::make('customer_address')->label('Address')->placeholder('—')->columnSpan(2),
                TextEntry::make('web_sales_channel')->label('Channel')->badge(),
                TextEntry::make('warehouse.name')->label('Inventory Source'),
            ])->columns(4),
            Section::make('Delivery')->schema([
                TextEntry::make('delivery_type')->label('Delivery')->badge(),
                TextEntry::make('courier_name')->placeholder('—'),
                TextEntry::make('tracking_number')->label('Tracking / AWB')->placeholder('—'),
                TextEntry::make('delivered_at')->dateTime('d M Y, h:i A')->placeholder('Not delivered'),
            ])->columns(4),
            Section::make('Products')->schema([
                RepeatableEntry::make('items')->state(fn (Order $record) => $record->items()->with([
                    'upgradeSelection' => fn ($query) => $query->select(['id', 'order_item_id', 'configuration_snapshot']),
                    'reservation.allocationLines.account:id,name',
                    'manualSourcingLine',
                    'allocationConsumptionEvents',
                ])->orderBy('line_number')->get())->schema([
                    TextEntry::make('line_number')->label('Line'), TextEntry::make('sku'), TextEntry::make('product_name')->label('Product'),
                    TextEntry::make('configuration')->state(fn (OrderItem $record): string => $record->upgradeSelection?->description() ?? 'Base Configuration'),
                    TextEntry::make('stock_sources')->label('Stock Source')->state(fn (OrderItem $record): string => self::stockSourceLabel($record)),
                    TextEntry::make('ordered_quantity')->label('Qty'), TextEntry::make('selling_price')->money('AED')->visible(fn (): bool => self::allowed(WebSalesPermission::ViewRevenue)),
                    TextEntry::make('line_total')->label('Line Total')->money('AED')->visible(fn (): bool => self::allowed(WebSalesPermission::ViewRevenue)),
                ])->columns(['default' => 1, 'md' => 4]),
            ]),
            QcOrderAssignmentSection::make(),
            Section::make('Financial Summary')->schema([
                TextEntry::make('grand_total')->label('Revenue')->money('AED')->visible(fn (): bool => self::allowed(WebSalesPermission::ViewRevenue)),
                TextEntry::make('cogs_total')->label('COGS')->money('AED')->placeholder('Cost Pending')
                    ->state(function (Order $record): ?string {
                        $summary = app(WebSalesFinancialSummaryService::class)->summarize($record);

                        return $summary['status'] === 'pending' ? null : $summary['cogs'];
                    })->helperText(function (Order $record): ?string {
                        $status = app(WebSalesFinancialSummaryService::class)->summarize($record)['status'];

                        return $status === 'estimated' ? 'Estimated from recorded sourcing or authorized inventory cost.' : ($status === 'actual' ? 'Actual posted fulfillment cost.' : null);
                    })->visible(fn (): bool => self::allowed(WebSalesPermission::ViewCost)),
                TextEntry::make('cost_basis')->label('Cost Basis')->state(fn (Order $record): string => match (app(WebSalesFinancialSummaryService::class)->summarize($record)['status']) {
                    'actual' => 'Actual', 'estimated' => 'Estimated', default => 'Cost Pending',
                })->visible(fn (): bool => self::allowed(WebSalesPermission::ViewCost)),
                TextEntry::make('gross_profit')->label('Gross Profit')->money('AED')->placeholder('Cost Pending')
                    ->state(fn (Order $record): ?string => app(WebSalesFinancialSummaryService::class)->summarize($record)['gross_profit'])
                    ->visible(fn (): bool => self::allowed(WebSalesPermission::ViewGrossProfit)),
            ])->columns(3)->visible(fn (): bool => self::allowed(WebSalesPermission::ViewRevenue) || self::allowed(WebSalesPermission::ViewCost) || self::allowed(WebSalesPermission::ViewGrossProfit)),
        ]);
    }

    public static function stockSourceLabel(OrderItem $item): string
    {
        if ($line = $item->manualSourcingLine) {
            return ($line->source_mode === 'supplier_direct' ? 'Supplier direct' : 'Manual warehouse receipt').' — '.str($line->status->value)->headline();
        }
        $sources = $item->reservation?->allocationLines->mapWithKeys(fn ($line): array => [$line->account_id => $line->quantity])->all()
            ?: $item->allocationConsumptionEvents->groupBy('from_account_id')->map->sum('quantity')->all()
            ?: ($item->stock_source_snapshot['accounts'] ?? []);
        if ($sources === []) {
            return 'Source missing — Owner reconciliation required';
        }
        $actor = auth()->user();
        $inventory = ProductInventory::query()->where('product_id', $item->product_id)->where('warehouse_id', $item->order->warehouse_id)->first();
        $accounts = InventoryAllocationAccount::query()->whereKey(array_keys($sources))->get();
        if (! $actor instanceof User || $accounts->count() !== count($sources)
            || $accounts->contains(fn ($account): bool => ! app(InventoryAllocationService::class)->canConsumeFromAccount($actor, $account, $inventory))) {
            return 'Recorded source (restricted)';
        }

        return ($item->reservation === null && $item->allocationConsumptionEvents->isEmpty() ? 'Selected, not reserved: ' : '').$accounts
            ->map(fn ($account): string => $account->name.' × '.$sources[$account->id])->join(', ');
    }

    private static function allowed(WebSalesPermission $permission): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(WebSalesAuthorization::class)->allows($user, $permission);
    }
}
