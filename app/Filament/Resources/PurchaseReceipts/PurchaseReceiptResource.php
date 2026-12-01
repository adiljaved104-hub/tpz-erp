<?php

namespace App\Filament\Resources\PurchaseReceipts;

use App\Enums\PurchasePermission;
use App\Filament\Resources\PurchaseReceipts\Pages\ListPurchaseReceipts;
use App\Filament\Resources\PurchaseReceipts\Pages\ViewPurchaseReceipt;
use App\Filament\Resources\PurchaseReceipts\Schemas\PurchaseReceiptInfolist;
use App\Filament\Resources\PurchaseReceipts\Tables\PurchaseReceiptsTable;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Services\Authorization\PurchaseAuthorization;
use App\Services\Orders\OrderResponsibilityScopeService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PurchaseReceiptResource extends Resource
{
    protected static ?string $model = PurchaseReceipt::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBoxArrowDown;

    protected static string|\UnitEnum|null $navigationGroup = 'Purchasing';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Goods Received Notes';

    protected static ?string $modelLabel = 'Goods Receipt (GRN)';

    protected static ?string $pluralModelLabel = 'Goods Receipts (GRNs)';

    public static function infolist(Schema $schema): Schema
    {
        return PurchaseReceiptInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PurchaseReceiptsTable::configure($table);
    }

    public static function getPages(): array
    {
        return ['index' => ListPurchaseReceipts::route('/'), 'view' => ViewPurchaseReceipt::route('/{record}')];
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();
        if (! $user instanceof User || ! app(PurchaseAuthorization::class)->allows($user, PurchasePermission::ViewReceipts)) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        return app(OrderResponsibilityScopeService::class)->applyPurchaseReceipts(parent::getEloquentQuery(), $user);
    }
}
