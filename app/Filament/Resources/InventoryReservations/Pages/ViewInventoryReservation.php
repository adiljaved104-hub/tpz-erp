<?php

namespace App\Filament\Resources\InventoryReservations\Pages;

use App\Enums\OrderPermission;
use App\Filament\Actions\ConvertManualReservationAction;
use App\Filament\Resources\InventoryReservations\InventoryReservationResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Services\Authorization\OrderAuthorization;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewInventoryReservation extends ViewRecord
{
    protected static string $resource = InventoryReservationResource::class;

    protected function getHeaderActions(): array
    {
        return [ConvertManualReservationAction::make(),
            Action::make('openSalesOrder')->label('Open Sales Order')
                ->visible(fn () => $this->record->convertedOrder !== null && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::View, $this->record->convertedOrder))
                ->url(fn () => $this->record->convertedOrder ? OrderResource::getUrl('view', ['record' => $this->record->convertedOrder]) : null),
        ];
    }
}
