<?php

namespace App\Filament\Actions;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\InventoryReservation;
use App\Services\Inventory\ManualReservationOrderConversion;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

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
            ])->requiresConfirmation()->modalDescription('Adopt this existing stock hold into one Reserved Sales Order. No new stock hold, movement or allocation transfer is made.')
            ->action(function (InventoryReservation $record, array $data): void {
                $order = app(ManualReservationOrderConversion::class)->convert($record->id, auth()->user(), array_key_exists('external_order_number', $data) ? ($data['external_order_number'] ?? '') : null, $data['selling_price'] ?? null);
                Notification::make()->success()->title('Converted to '.$order->reference)
                    ->actions([Action::make('open')->label('Open Sales Order')->url(OrderResource::getUrl('view', ['record' => $order]))])->send();
            });
    }
}
