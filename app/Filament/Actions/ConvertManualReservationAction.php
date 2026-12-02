<?php

namespace App\Filament\Actions;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\InventoryReservation;
use App\Services\Inventory\ManualReservationOrderConversion;
use App\Services\Invoices\MarketplaceInvoiceMetadata;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Facades\Validator;

class ConvertManualReservationAction
{
    public static function make(): Action
    {
        return Action::make('convertToOrder')->label('Convert to Order')->icon('heroicon-o-shopping-cart')
            ->visible(fn (InventoryReservation $record) => app(ManualReservationOrderConversion::class)->eligible(auth()->user(), $record))
            ->schema([
                TextInput::make('external_order_number')->label('External / Marketplace Order ID')->maxLength(255)
                    ->default(fn (InventoryReservation $record) => $record->external_order_number)
                    ->helperText('Existing Sales Order identity and platform validation applies.'),
                TextInput::make('selling_price')->label('Selling price per unit (AED)')->required()->regex('/^\d{1,13}(?:\.\d{1,2})?$/')
                    ->visible(fn (InventoryReservation $record) => $record->selling_price === null),
                Checkbox::make('confirm_shipment')->label('I confirm physical stock will be deducted immediately when using Mark Shipped. Mandatory QC still applies.')->default(false)
                    ->visible(fn (InventoryReservation $record) => app(ManualReservationOrderConversion::class)->eligibleForShipment(auth()->user(), $record)),
                Grid::make(3)->schema([
                    TextInput::make('invoice_customer_name')->label('Customer Name (optional)')->maxLength(255),
                    TextInput::make('invoice_customer_address')->label('Customer Address (optional)')->maxLength(2000),
                    TextInput::make('invoice_description')->label('Product Title for Tax Invoice')->maxLength(2000)
                        ->default(fn (InventoryReservation $record): ?string => $record->product?->name),
                ])->visible(fn (InventoryReservation $record): bool => app(MarketplaceInvoiceMetadata::class)->enabled($record->marketplace_platform_id)),
            ])->requiresConfirmation()->modalDescription('Convert to Order keeps the existing stock hold reserved. Mark Shipped immediately fulfills it and deducts physical stock, subject to permissions and mandatory QC. Conversion alone never issues an invoice. After shipment, configured marketplace invoices require complete details and the scoped permission; no bank receipt is recorded.')
            ->modalFooterActionsAlignment('start')
            ->extraModalFooterActions(fn (Action $action, InventoryReservation $record): array => app(ManualReservationOrderConversion::class)->eligibleForShipment(auth()->user(), $record)
                ? [$action->makeModalSubmitAction('convertAndShip', arguments: ['ship' => true])->label('Convert to Order & Mark Shipped')->color('warning')->icon('heroicon-o-truck')] : [])
            ->action(function (InventoryReservation $record, array $data, array $arguments): void {
                $ship = ($arguments['ship'] ?? false) === true;
                if ($ship) {
                    Validator::make($data, ['confirm_shipment' => ['required', 'accepted']])->validate();
                }
                $order = app(ManualReservationOrderConversion::class)->convert($record->id, auth()->user(), array_key_exists('external_order_number', $data) ? ($data['external_order_number'] ?? '') : null, $data['selling_price'] ?? null, ship: $ship,
                    invoiceMetadata: array_intersect_key($data, array_flip(['invoice_customer_name', 'invoice_customer_address', 'invoice_description'])));
                Notification::make()->success()->title(($ship ? 'Converted and shipped: ' : 'Converted to ').$order->reference)
                    ->actions([Action::make('open')->label('Open Sales Order')->url(OrderResource::getUrl('view', ['record' => $order]))])->send();
            });
    }
}
