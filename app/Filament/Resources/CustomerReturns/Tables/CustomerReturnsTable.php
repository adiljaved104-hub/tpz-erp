<?php

namespace App\Filament\Resources\CustomerReturns\Tables;

use App\Enums\CustomerReturnPermission;
use App\Enums\CustomerReturnStatus;
use App\Enums\InventoryLocationType;
use App\Enums\MarketplaceReturnRemovalStatus;
use App\Enums\ReturnRefundStatus;
use App\Models\CustomerReturn;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Returns\ReturnFinancialReadService;
use App\Services\Search\SearchQuery;
use App\Services\UserTimezoneResolver;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CustomerReturnsTable
{
    public static function configure(Table $table): Table
    {
        $table->defaultSort('reported_at', 'desc');
        $columns = [
            TextColumn::make('reference')->label('Return Ref')->searchable(query: fn (Builder $query, string $search): Builder => self::applySearch($query, $search))->sortable(),
            TextColumn::make('order.reference')->label('Order'),
            TextColumn::make('platform.name')->label('Platform')->placeholder('—'),
            TextColumn::make('displayItems.product_name_snapshot')->label('Product')->limit(48)->tooltip(fn (CustomerReturn $record): string => $record->displayItems->pluck('product_name_snapshot')->join(', '))->limitList(1),
            TextColumn::make('displayItems.sku_snapshot')->label('SKU')->limitList(1)->toggleable(),
            TextColumn::make('displayItems.return_quantity')->label('Qty')->listWithLineBreaks(),
            TextColumn::make('refund.return_type')->label('Return Type')->placeholder('Customer Return')->badge()->toggleable(),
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
