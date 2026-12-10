<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\TaxInvoices\Pages\ViewTaxInvoice;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class EmbeddedViewTaxInvoice extends ViewTaxInvoice
{
    use AuthorizesWorkspaceRecordPage;

    public function infolist(Schema $schema): Schema
    {
        $schema = parent::infolist($schema);
        $identity = $customer = $totals = $remaining = [];
        $items = null;
        foreach ($schema->getComponents(withHidden: true) as $component) {
            if ($component instanceof Section && $component->getHeading() === 'Tax Invoice') {
                foreach ($component->getChildSchema()->getComponents(withHidden: true) as $entry) {
                    $name = $entry instanceof TextEntry ? $entry->getName() : '';
                    if (str_starts_with($name, 'customer_')) {
                        $customer[] = $entry;
                    } elseif (in_array($name, ['subtotal_excluding_vat', 'vat_amount', 'grand_total'], true)) {
                        $totals[] = $entry;
                    } else {
                        $identity[] = $entry;
                    }
                }
            } elseif ($component instanceof RepeatableEntry && $component->getName() === 'items') {
                // Render only the immutable invoice descriptions and recorded
                // prices. Never enrich an issued invoice from today's catalog.
                $items = $component->hiddenLabel()->table([
                    TableColumn::make('Description'), TableColumn::make('Qty'),
                    TableColumn::make('Unit Price Incl. VAT (AED)'), TableColumn::make('Total (AED)'),
                ]);
            } else {
                $remaining[] = $component->columnSpanFull();
            }
        }

        return $schema->columns(['default' => 1, 'lg' => 3])->components([
            Section::make('Tax Invoice')->schema($identity)->columns(['default' => 1, 'md' => 3])->columnSpanFull(),
            Section::make('Customer & Billing Details')->schema($customer)->columns(2)->columnSpan(['default' => 1, 'lg' => 2]),
            Section::make('Totals Summary')->schema($totals)->columnSpan(1),
            ...($items ? [Section::make('Invoice Items')->schema([$items])->columnSpanFull()] : []),
            ...$remaining,
        ]);
    }

    protected function getHeaderActions(): array
    {
        return array_values(array_filter(parent::getHeaderActions(), fn ($action): bool => $action->getName() !== 'back'));
    }
}
