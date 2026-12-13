<?php

namespace App\Livewire\Workspaces\Records;

use App\Enums\QuotationPermission;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\Quotations\Pages\ViewQuotation;
use App\Filament\Resources\Quotations\QuotationResource;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use App\Livewire\Workspaces\Concerns\PresentsSalesDocument;
use App\Models\QuotationItem;
use App\Support\WorkspaceModules;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedViewQuotation extends ViewQuotation
{
    use AuthorizesWorkspaceRecordPage;
    use PresentsSalesDocument;

    public function infolist(Schema $schema): Schema
    {
        $schema = parent::infolist($schema);
        $identity = $customer = $information = $details = $sourcing = $history = [];
        foreach ($schema->getComponents(withHidden: true) as $component) {
            if ($component instanceof Section && $component->getHeading() === 'Quotation') {
                foreach ($component->getChildSchema()->getComponents(withHidden: true) as $entry) {
                    $name = $entry instanceof TextEntry ? $entry->getName() : '';
                    if (str_starts_with($name, 'customer_')) {
                        $customer[] = $entry;
                    } elseif (in_array($name, ['reference', 'document_type', 'status', 'valid_until'], true)) {
                        if ($name === 'reference') {
                            $entry->extraAttributes(['class' => 'tpz-record-reference']);
                        }
                        $identity[] = $entry;
                    } elseif ($name !== 'grand_total') {
                        if (in_array($name, ['order.reference', 'taxInvoice.invoice_number'], true)) {
                            $module = $name === 'order.reference' ? 'orders' : 'tax-invoices';
                            $related = $name === 'order.reference' ? $this->record->order : $this->record->taxInvoice;
                            $entry->url(null);
                            if ($related && (WorkspaceModules::resourceFor($module))::canView($related)) {
                                $entry->afterContent([Action::make('openRelated'.($module === 'orders' ? 'Order' : 'Invoice'))->label('View')->link()
                                    ->action(fn () => $this->dispatch('workspace-record-page-open', module: $module, operation: 'process', recordId: $related->getKey()))]);
                            }
                        }
                        $information[] = $entry;
                    }
                }
            } elseif ($component instanceof Section && $component->getHeading() === 'Internal Sourcing') {
                $sourcing[] = $component;
            } elseif ($component instanceof RepeatableEntry && $component->getName() === 'emailDeliveries') {
                $history[] = $component;
            } elseif ($component instanceof RepeatableEntry && $component->getName() === 'items') {
                $fields = collect($component->getChildSchema()->getComponents(withHidden: true))->keyBy(fn ($field) => $field->getName());
                $fields['description']->formatStateUsing(fn (QuotationItem $record): HtmlString => new HtmlString(view('components.products.document-snapshot', ['description' => $record->description, 'productId' => $record->product_id])->render()));
                $details[] = Section::make('Line Items')->icon('heroicon-o-cube')->columnSpan(['default' => 1, 'lg' => 2])->schema([
                    $component->hiddenLabel()->schema(collect(['description', 'sku', 'quantity', 'unit_price_including_vat', 'total_including_vat'])->map(fn ($name) => $fields[$name])->all())
                        ->table([TableColumn::make('Product / Description'), TableColumn::make('SKU'), TableColumn::make('Qty'), TableColumn::make('Unit Price Incl. VAT (AED)'), TableColumn::make('Total (AED)')]),
                ]);
            } else {
                $details[] = $component->columnSpanFull();
            }
        }

        return $schema->columns(1)->components([
            Section::make('Quotation / Proforma')->schema($identity)->columns(['default' => 2, 'md' => 4])->compact()->extraAttributes(['class' => 'tpz-record-identity']),
            Section::make('Customer Information')->schema($customer)->columns(['default' => 1, 'md' => 3]),
            Tabs::make('Quotation record sections')->tabs([
                Tab::make('Details')->columns(['default' => 1, 'lg' => 3])->schema([
                    Section::make('Quotation Information')->schema($information)->columns(1),
                    Grid::make(1)->columnSpan(['default' => 1, 'lg' => 2])->schema([
                        ...array_map(fn ($detail) => $detail->columnSpanFull(), $details),
                        Section::make('Quotation Summary')->schema([
                            TextEntry::make('subtotal_excluding_vat')->label('Subtotal (Excl. VAT)')->money('AED')->inlineLabel(),
                            TextEntry::make('discount_total')->label('Discount')->money('AED')->inlineLabel(),
                            TextEntry::make('vat_amount')->label('VAT')->money('AED')->inlineLabel(),
                            TextEntry::make('grand_total')->label('Grand Total (AED)')->money('AED')->weight('bold')->inlineLabel()->extraAttributes(['class' => 'tpz-record-total-highlight']),
                        ])->columnSpan(['default' => 1, 'lg' => 2])->columns(1),
                    ]),
                ]),
                Tab::make('Documents & Email History')->schema($history),
                Tab::make('Activity Log')->schema([
                    View::make('filament.pages.partials.workspace-order-activity')->viewData([
                        'events' => ActivityLogResource::canViewAny() ? ActivityLogResource::getEloquentQuery()->whereMorphedTo('subject', $this->record)
                            ->with('actor:id,name')->latest('id')->limit(50)->get(['id', 'actor_user_id', 'event', 'created_at']) : collect(),
                    ]),
                ])->visible(fn (): bool => ActivityLogResource::canViewAny()),
                Tab::make('Internal Sourcing')->schema($sourcing)
                    ->visible(fn (): bool => QuotationResource::allowed(QuotationPermission::ViewSourceCost, $this->record)),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return $this->presentDocumentActions(array_map(function ($action) {
            if ($action->getName() === 'edit') {
                // A plain navigation action must not inherit EditAction's generic
                // model-save form. The destination uses updateDraft unchanged.
                return Action::make('edit')->label('Edit')->icon('heroicon-o-pencil-square')
                    ->visible(fn (): bool => QuotationResource::canEdit($this->record))
                    ->authorize(fn (): bool => QuotationResource::canEdit($this->record))
                    ->action(fn () => $this->dispatch('workspace-record-page-open',
                        module: 'quotations', operation: 'edit', recordId: $this->record->getKey()));
            }

            return $action;
        }, parent::getHeaderActions()));
    }
}
