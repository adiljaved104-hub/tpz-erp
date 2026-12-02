<?php

namespace App\Filament\Resources\InventoryReservations\Tables;

use App\Actions\Inventory\ReleaseInventoryReservation;
use App\DTOs\Inventory\ReleaseReservationData;
use App\Enums\InventoryReservationStatus;
use App\Enums\OrderPermission;
use App\Filament\Actions\ConvertManualReservationAction;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\InventoryReservation;
use App\Models\User;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Inventory\ManualStockReservationService;
use App\Services\UserTimezoneResolver;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class InventoryReservationsTable
{
    public static function configure(Table $table): Table
    {
        $table->defaultSort('reserved_at', 'desc');

        return $table->columns([
            TextColumn::make('reference')->searchable()->sortable(),
            TextColumn::make('external_order_number')->label('External Order ID')->searchable()->wrap()->placeholder('—'),
            TextColumn::make('product.sku')->label('SKU')->searchable()->copyable(),
            TextColumn::make('product.name')->label('Product')->searchable()->limit(48)
                ->wrap()->tooltip(fn (InventoryReservation $record): ?string => $record->product?->name),
            TextColumn::make('warehouse.name')->label('Warehouse'),
            TextColumn::make('quantity'),
            TextColumn::make('status')->badge(),
            TextColumn::make('reserved_at')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A'))->sortable(),
            TextColumn::make('released_at')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A'))->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            SelectFilter::make('status')->options([
                InventoryReservationStatus::Active->value => 'Active',
                InventoryReservationStatus::Released->value => 'Released',
            ]),
        ])->recordActions([
            ViewAction::make(),
            ConvertManualReservationAction::make(),
            Action::make('openSalesOrder')->label('Open Sales Order')
                ->visible(fn (InventoryReservation $record) => $record->convertedOrder !== null && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::View, $record->convertedOrder))
                ->url(fn (InventoryReservation $record) => $record->convertedOrder ? OrderResource::getUrl('view', ['record' => $record->convertedOrder]) : null),
            Action::make('release')
                ->label('Release')
                ->requiresConfirmation()
                ->schema([Textarea::make('reason')->required()->maxLength(2000)])
                ->visible(fn (InventoryReservation $record): bool => $record->status === InventoryReservationStatus::Active && self::allowed($record))
                ->authorize(fn (InventoryReservation $record): bool => self::allowed($record))
                ->action(fn (InventoryReservation $record, array $data) => app(ReleaseInventoryReservation::class)->handle(
                    $record,
                    new ReleaseReservationData($data['reason'], (string) Str::uuid()),
                    auth()->user(),
                )),
        ])->toolbarActions([]);
    }

    private static function allowed(InventoryReservation $reservation): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(ManualStockReservationService::class)->allowsRelease($user, $reservation);
    }
}
