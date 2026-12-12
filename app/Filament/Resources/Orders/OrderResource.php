<?php

namespace App\Filament\Resources\Orders;

use App\Enums\CustomerReturnPermission;
use App\Enums\SafetClaimStatus;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Filament\Resources\Orders\Schemas\OrderInfolist;
use App\Filament\Resources\Orders\Tables\OrdersTable;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;
use App\Models\Order;
use App\Models\SafetClaim;
use App\Models\User;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Orders\OrderReadService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Sales Orders';

    public static function canView(Model $record): bool
    {
        return $record->web_sales_channel === null && parent::canView($record);
    }

    /** Existing shared-document links must reach the correct channel resource. */
    public static function getUrl(?string $name = null, array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        if ($name === 'view' && isset($parameters['record'])) {
            $record = $parameters['record'] instanceof Order ? $parameters['record']
                : Order::query()->select(['id', 'web_sales_channel'])->find($parameters['record']);
            if ($record?->web_sales_channel !== null) {
                // URL selection is not authorization: the Web resource still
                // enforces its own module, financial and responsibility checks.
                return WebSalesOrderResource::getUrl($name, $parameters, $isAbsolute, $panel, $tenant, $shouldGuessMissingParameters, $configuration);
            }
        }

        return parent::getUrl($name, $parameters, $isAbsolute, $panel, $tenant, $shouldGuessMissingParameters, $configuration);
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        $query = app(OrderReadService::class)->standardOrders($user)
            ->with(['platform:id,name,code,status,automatic_tax_invoice_enabled', 'warehouse:id,name,code', 'handledBy:id,name'])
            ->withCount(['customerReturns as returns_count', 'warrantyRepairs as warranty_cases_count'])
            ->withExists(['customerReturns as is_refunded' => fn ($returns) => $returns->whereHas('refund')]);

        if (app(CustomerReturnAuthorization::class)->allows($user, CustomerReturnPermission::ViewRefundAmount)) {
            $query->addSelect(['claim_recovery' => SafetClaim::query()
                ->selectRaw('COALESCE(SUM(reimbursed_amount), 0)')
                ->whereColumn('safet_claims.order_id', 'orders.id')
                ->whereNotNull('paid_at')->whereNotNull('reimbursed_amount')
                ->whereIn('status', [SafetClaimStatus::Paid->value, SafetClaimStatus::Closed->value])]);
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return OrderForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return OrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return OrdersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'create' => CreateOrder::route('/create'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }
}
