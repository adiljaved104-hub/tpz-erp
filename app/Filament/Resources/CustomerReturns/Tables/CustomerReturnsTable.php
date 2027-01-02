<?php

namespace App\Filament\Resources\CustomerReturns\Tables;

use App\Enums\CustomerReturnPermission;
use App\Enums\CustomerReturnStatus;
use App\Enums\InventoryLocationType;
use App\Enums\MarketplaceReturnRemovalStatus;
use App\Enums\ReturnRefundStatus;
use App\Filament\Resources\CustomerReturns\CustomerReturnResource;
use App\Models\CustomerReturn;
use App\Models\Employee;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Warehouse;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Returns\ReturnFinancialReadService;
use App\Services\Search\SearchQuery;
use App\Services\UserTimezoneResolver;
use Carbon\CarbonImmutable;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CustomerReturnsTable
{
    public static function configure(Table $table): Table
    {
        $table->defaultSort(fn (Builder $query) => $query->orderByDesc('reported_at')->orderByDesc('id'));
        $columns = [
            TextColumn::make('reference')->label('Return Ref')->searchable(query: fn (Builder $query, string $search): Builder => self::applySearch($query, $search))->sortable(),
            TextColumn::make('order.reference')->label('Order'),
            TextColumn::make('platform.name')->label('Platform')->placeholder('—'),
            TextColumn::make('displayItems.product_name_snapshot')->label('Product')->limit(48)->tooltip(fn (CustomerReturn $record): string => $record->displayItems->pluck('product_name_snapshot')->join(', '))->limitList(1),
            TextColumn::make('displayItems.sku_snapshot')->label('SKU')->limitList(1)->toggleable(),
            TextColumn::make('unit_total')->label('Units')->state(fn (CustomerReturn $record) => (int) $record->displayItems->sum('return_quantity')),
            TextColumn::make('refund.return_type')->formatStateUsing(fn ($state) => $state instanceof \BackedEnum ? (method_exists($state, 'getLabel') ? $state->getLabel() : str($state->value)->replace('_', ' ')->headline()) : str($state)->replace('_', ' ')->headline())->label('Return Type')->placeholder('Customer Return')->badge()->toggleable(),
            TextColumn::make('refund.status')->formatStateUsing(fn ($state, $record) => $record->refund?->partial_recording ? 'Partially Refunded' : ($state instanceof ReturnRefundStatus ? $state->getLabel() : $state))->label('Refund Status')->placeholder('Not Refunded')->badge(),
            TextColumn::make('refund.refund_date')->label('Refund Date')->date('d M Y')->placeholder('—')->toggleable(),
            TextColumn::make('refund.warrantyRepair.reference')->label('Warranty Ref')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('claims.status')->label('Claim Status')->badge()->placeholder('—')->toggleable(),
            TextColumn::make('receivingWarehouse.name')->label('Returned To')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('status')->label('Physical Status')->badge(),
            TextColumn::make('identity_review_needed')->label('Identity Review')
                ->state(fn (CustomerReturn $record): string => $record->identity_review_needed ? 'Owner/Admin review pending' : '—')
                ->badge(fn (CustomerReturn $record): bool => (bool) $record->identity_review_needed)
                ->color(fn (CustomerReturn $record): string => $record->identity_review_needed ? 'warning' : 'gray'),
            TextColumn::make('qc_exception_needed')->label('QC Exception')
                ->state(fn (CustomerReturn $record): string => $record->qc_exception_needed ? 'Owner/Admin review pending' : '—')
                ->badge(fn (CustomerReturn $record): bool => (bool) $record->qc_exception_needed)
                ->color(fn (CustomerReturn $record): string => $record->qc_exception_needed ? 'danger' : 'gray'),
            TextColumn::make('reported_at')->label('Return Date')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y'))->toggleable(),
            TextColumn::make('received_at')->label('Received Date')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y'))->placeholder('Not received')->toggleable(),
        ];

        if (self::canViewFinancials()) {
            $columns[] = TextColumn::make('refund.refund_amount')->label('Refund Amount')->money('AED', decimalPlaces: 2)->placeholder('—');
            $columns[] = TextColumn::make('claim_recovery')->label('Claim Recovery')
                ->state(fn (CustomerReturn $record): string => app(ReturnFinancialReadService::class)->paidRecovery($record, auth()->user()))
                ->money('AED', decimalPlaces: 2);
            $columns[] = TextColumn::make('net_refund_exposure')->label('Net Refund Exposure')
                ->state(fn (CustomerReturn $record): ?string => app(ReturnFinancialReadService::class)->netExposure($record, auth()->user()))
                ->money('AED', decimalPlaces: 2)->placeholder('—');
        }

        return $table->columns($columns)->filters([
            SelectFilter::make('operational_stage')->label('Queue')->options([
                'company_pending' => 'Company receipt pending',
                'marketplace' => 'Marketplace Returns',
                'needs_disposition' => 'Needs Disposition',
                'awaiting_removal' => 'Awaiting Removal',
                'in_transit' => 'In Transit',
                'awaiting_qc' => 'Awaiting QC',
                'identity_review' => 'Identity Review Pending',
                'qc_exception' => 'QC Exceptions / Needs Review',
                'completed' => 'Completed',
            ])->query(function (Builder $query, array $data): Builder {
                return match ($data['value'] ?? null) {
                    'company_pending' => $query->where('status', CustomerReturnStatus::Draft->value)->whereNotNull('receiving_warehouse_id')->whereNull('received_at'),
                    'marketplace' => $query->where(fn ($q) => $q->whereNull('receiving_warehouse_id')->orWhereHas('items.marketplaceDispositions')),
                    'needs_disposition' => $query->whereNull('receiving_warehouse_id')->where('status', CustomerReturnStatus::Draft->value)
                        ->whereHas('fulfillmentWarehouse', fn (Builder $warehouse) => $warehouse->where('location_type', InventoryLocationType::MarketplaceFulfilment->value))
                        ->whereHas('items', fn (Builder $items) => $items->whereRaw('customer_return_items.return_quantity > (SELECT COALESCE(SUM(disposition.quantity), 0) FROM customer_return_marketplace_dispositions AS disposition WHERE disposition.customer_return_item_id = customer_return_items.id)')),
                    'awaiting_removal' => $query->whereHas('items', fn (Builder $items) => $items->whereRaw("(SELECT COALESCE(SUM(disposition.quantity), 0) FROM customer_return_marketplace_dispositions AS disposition WHERE disposition.customer_return_item_id = customer_return_items.id AND disposition.result = 'non_sellable') > (SELECT COALESCE(SUM(removal_item.quantity), 0) FROM marketplace_return_removal_items AS removal_item INNER JOIN marketplace_return_removals AS removal ON removal.id = removal_item.marketplace_return_removal_id WHERE removal_item.customer_return_item_id = customer_return_items.id AND removal.status <> 'cancelled')")),
                    'in_transit' => $query->whereHas('items.removalItems.removal', fn (Builder $removal) => $removal->where('status', MarketplaceReturnRemovalStatus::Dispatched->value)),
                    'awaiting_qc' => $query->where('status', CustomerReturnStatus::QcPending->value),
                    'identity_review' => $query->whereHas('items', fn (Builder $items) => $items
                        ->withUnresolvedIdentityDiscrepancy()),
                    'qc_exception' => $query->whereHas('items.exceptionCases', fn (Builder $cases) => $cases
                        ->whereNotNull('original_qc_result')->whereNull('resolved_at')),
                    'completed' => $query->where('status', CustomerReturnStatus::Completed->value),
                    default => $query,
                };
            }),
            SelectFilter::make('platform')->label('Platform')->options(fn () => MarketplacePlatform::whereIn('id', CustomerReturnResource::getEloquentQuery()->select('marketplace_platform_id'))->orderBy('name')->pluck('name', 'id'))->query(fn (Builder $q, array $data) => $q->when($data['value'] ?? null, fn ($q, $id) => $q->where('marketplace_platform_id', $id))),
            SelectFilter::make('warehouse')->label('Fulfillment warehouse')->options(fn () => Warehouse::whereIn('id', CustomerReturnResource::getEloquentQuery()->select('fulfillment_warehouse_id'))->orderBy('name')->pluck('name', 'id'))->query(fn (Builder $q, array $data) => $q->when($data['value'] ?? null, fn ($q, $id) => $q->where('fulfillment_warehouse_id', $id))),
            SelectFilter::make('employee')->label('Handled by')->options(fn () => Employee::whereIn('id', Order::whereIn('id', CustomerReturnResource::getEloquentQuery()->select('order_id'))->select('handled_by_employee_id'))->orderBy('name')->pluck('name', 'id'))->query(fn (Builder $q, array $data) => $q->when($data['value'] ?? null, fn ($q, $id) => $q->whereHas('order', fn ($q) => $q->where('handled_by_employee_id', $id)))),
            Filter::make('return_dates')->schema([DatePicker::make('from')->label('Return date from'), DatePicker::make('to')->label('Return date to')->afterOrEqual('from')])->query(function (Builder $q, array $data): Builder {
                $tz = app(UserTimezoneResolver::class)->resolve(auth()->user());
                foreach (['from', 'to'] as $key) {
                    if (! empty($data[$key]) && validator([$key => $data[$key]], [$key => 'date_format:Y-m-d'])->passes()) {
                        $date = CarbonImmutable::parse($data[$key], $tz)->startOfDay();
                        $q->where('reported_at', $key === 'from' ? '>=' : '<', ($key === 'to' ? $date->addDay() : $date)->utc());
                    }
                }

                return $q;
            }),
            SelectFilter::make('refund_status')->label('Refund status')->visible(self::canViewFinancials())->options(['pending' => 'Not refunded', 'partial' => 'Partially refunded', 'refunded' => 'Refunded'])->query(function (Builder $q, array $data): Builder {
                if (! self::canViewFinancials()) {
                    return $q;
                }

                return match ($data['value'] ?? null) {
                    'partial' => $q->whereHas('refund')->whereExists(fn ($s) => $s->selectRaw('1')->from('return_refund_assessments')->whereColumn('customer_return_id', 'customer_returns.id')->where('partial_recording', true)),
                    'refunded' => $q->whereHas('refund', fn ($s) => $s->where('status', 'refunded'))->whereNotExists(fn ($s) => $s->selectRaw('1')->from('return_refund_assessments')->whereColumn('customer_return_id', 'customer_returns.id')->where('partial_recording', true)),
                    'pending' => $q->where(fn ($s) => $s->whereDoesntHave('refund')->orWhereHas('refund', fn ($s) => $s->where('status', 'pending'))),default => $q,
                };
            }),
            SelectFilter::make('status')->options(collect(CustomerReturnStatus::cases())->mapWithKeys(fn ($status) => [$status->value => $status->label()])->all()),
        ])->recordActions([ViewAction::make()])
            ->emptyStateHeading('No Returns found for the selected filters.');
    }

    private static function canViewFinancials(): bool
    {
        return auth()->check() && app(CustomerReturnAuthorization::class)
            ->allows(auth()->user(), CustomerReturnPermission::ViewRefundAmount);
    }

    private static function applySearch(Builder $query, string $search): Builder
    {
        foreach (SearchQuery::tokens($search) as $token) {
            $query->where(fn (Builder $match): Builder => $match
                ->where(fn (Builder $return): Builder => SearchQuery::matchModel($return, ['customer_returns.reference'], $token))
                ->orWhereHas('order', fn (Builder $order): Builder => SearchQuery::matchModel($order, ['orders.reference', 'orders.external_order_number'], $token))
                ->orWhereHas('displayItems', fn (Builder $item): Builder => SearchQuery::matchModel($item, ['customer_return_items.sku_snapshot', 'customer_return_items.product_name_snapshot'], $token)
                    ->orWhereHas('product', fn (Builder $product): Builder => SearchQuery::matchModel($product, ['products.model'], $token))));
        }

        return $query;
    }
}
