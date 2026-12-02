<?php

namespace App\Filament\Resources\Orders\Schemas;

use App\Enums\OrderPermission;
use App\Enums\WebSalesPermission;
use App\Models\Order;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\WebSalesAuthorization;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;

class QcOrderAssignmentSection
{
    public static function make(): Section
    {
        return Section::make('QC Unit Traceability')
            ->description('Certified device identity only — separate from stock ownership and reservations.')
            ->visible(fn (?Order $record): bool => $record !== null && auth()->user() !== null
                && ($record->web_sales_channel !== null
                    ? app(WebSalesAuthorization::class)->allows(auth()->user(), WebSalesPermission::View, $record)
                    : app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::View, $record)))
            ->schema([View::make('qc.order-assignments')])->columnSpanFull();
    }
}
