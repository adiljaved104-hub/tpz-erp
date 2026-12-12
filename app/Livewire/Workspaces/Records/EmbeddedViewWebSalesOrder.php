<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Filament\Resources\WebSalesOrders\Pages\ViewWebSalesOrder;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use App\Livewire\Workspaces\Concerns\PresentsNativeSalesRecord;
use App\Support\NativeSalesRecordLayout;
use Filament\Actions\Action;
use Filament\Schemas\Schema;

/** Reuses the authorized record view and its existing operational actions. */
class EmbeddedViewWebSalesOrder extends ViewWebSalesOrder
{
    use AuthorizesWorkspaceRecordPage;
    use PresentsNativeSalesRecord;

    public function infolist(Schema $schema): Schema
    {
        return NativeSalesRecordLayout::configure(parent::infolist($schema), webSale: true);
    }

    protected function nativeSalesActions(): array
    {
        return array_map(function ($action) {
            if ($action->getName() === 'createReturn') {
                return $action->url(null)->action(fn () => $this->dispatch(
                    'workspace-record-page-open', module: 'customer-returns', operation: 'create', sourceOrderId: $this->record->id,
                ));
            }
            if ($action->getName() === 'taxInvoice' && TaxInvoiceResource::canViewAny()) {
                $invoice = TaxInvoiceResource::getEloquentQuery()->where('source_order_id', $this->record->id)->oldest('id')->first();
                if ($invoice && TaxInvoiceResource::canView($invoice)) {
                    return Action::make('taxInvoice')->label('View Tax Invoice')->icon('heroicon-o-document-text')
                        ->authorize(fn (): bool => TaxInvoiceResource::canView($invoice))
                        ->action(fn () => $this->dispatch('workspace-record-page-open', module: 'tax-invoices', operation: 'process', recordId: $invoice->id));
                }
            }

            return $action;
        }, parent::getHeaderActions());
    }
}
