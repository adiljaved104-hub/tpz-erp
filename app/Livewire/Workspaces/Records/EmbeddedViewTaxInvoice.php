<?php

namespace App\Livewire\Workspaces\Records;

use App\Enums\InvoicePermission;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\TaxInvoices\Pages\ViewTaxInvoice;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use App\Livewire\Workspaces\Concerns\PresentsSalesDocument;
use App\Models\TaxInvoiceItem;
use App\Services\Authorization\InvoiceAuthorization;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;

class EmbeddedViewTaxInvoice extends ViewTaxInvoice
{
    use AuthorizesWorkspaceRecordPage;
    use PresentsSalesDocument;

    public function infolist(Schema $schema): Schema
    {
        $schema = parent::infolist($schema);
        $identity = $customer = $totals = $remaining = $information = [];
        $items = null;
        foreach ($schema->getComponents(withHidden: true) as $component) {
            if ($component instanceof Section && $component->getHeading() === 'Tax Invoice') {
                foreach ($component->getChildSchema()->getComponents(withHidden: true) as $entry) {
                    $name = $entry instanceof TextEntry ? $entry->getName() : '';
                    if (str_starts_with($name, 'customer_')) {
                        $customer[] = $entry->columnSpan(1)->inlineLabel();
                    } elseif (in_array($name, ['subtotal_excluding_vat', 'vat_amount', 'grand_total'], true)) {
                        $totals[] = $entry->inlineLabel()->extraAttributes(['class' => $name === 'grand_total' ? 'tpz-record-total-highlight' : 'tpz-record-total-row']);
                    } elseif ($name === 'title_mode') {
                        $information[] = $entry;
                    } else {
                        if ($name === 'invoice_number') {
                            $entry->extraAttributes(['class' => 'tpz-record-reference']);
                        }
                        $identity[] = $entry;
                    }
                }
            } elseif ($component instanceof RepeatableEntry && $component->getName() === 'items') {
                // Render only the immutable invoice descriptions and recorded
                // prices. Never enrich an issued invoice from today's catalog.
                foreach ($component->getChildSchema()->getComponents(withHidden: true) as $entry) {
                    if ($entry instanceof TextEntry && $entry->getName() === 'description') {
                        $entry->formatStateUsing(fn (TaxInvoiceItem $record): HtmlString => new HtmlString(view('filament.pages.partials.native-invoice-product', ['item' => $record])->render()));
                    }
                }
                $items = $component->hiddenLabel()->table([
                    TableColumn::make('Description'), TableColumn::make('Qty'),
                    TableColumn::make('Unit Price Incl. VAT (AED)'), TableColumn::make('Total (AED)'),
                ]);
            } else {
                $remaining[] = $component->columnSpanFull();
            }
        }

        $invoice = $this->getRecord();
        $related = [];
        if ($invoice->source_order_id) {
            foreach (['orders' => OrderResource::class, 'web-sales-orders' => WebSalesOrderResource::class] as $module => $resource) {
                $order = $resource::canViewAny() ? $resource::getEloquentQuery()->whereKey($invoice->source_order_id)->first() : null;
                if ($order && $resource::canView($order)) {
                    $related[] = TextEntry::make('related_order')->label('Sales Order')->state($order->reference)
                        ->afterContent([Action::make('viewInvoiceOrder')->label('View Order')->link()->action(fn () => $this->dispatch('workspace-record-page-open', module: $module, operation: 'process', recordId: $order->id))]);
                    break;
                }
            }
        }

        return $schema->columns(['default' => 1, 'lg' => 3])->components([
            Section::make('Tax Invoice')->schema($identity)->columns(['default' => 2, 'md' => 3, 'xl' => 6])->compact()->columnSpanFull()->extraAttributes(['class' => 'tpz-record-identity']),
            Grid::make(['default' => 1, 'md' => 2])->columnSpan(['default' => 1, 'lg' => 2])->schema([
                Section::make('Customer & Billing Details')->icon('heroicon-o-user')->schema($customer)->columns(1),
                Section::make('Invoice Information')->icon('heroicon-o-document-text')->schema([
                    ...$information,
                    TextEntry::make('supply_date')->label('Supply Date')->placeholder('Not recorded'),
                    TextEntry::make('terms_profile')->label('Terms Profile')->formatStateUsing(fn ($state) => $state?->label() ?? 'Not recorded'),
                ]),
                ...($items ? [Section::make('Invoice Items')->icon('heroicon-o-cube')->schema([$items])->columnSpanFull()] : []),
                Section::make('Notes')->schema([TextEntry::make('notes')->hiddenLabel()->placeholder('Not recorded')]),
                Section::make('Totals Summary')->icon('heroicon-o-calculator')->schema($totals),
            ]),
            Grid::make(1)->schema([
                Section::make('Status & Payment')->icon('heroicon-o-credit-card')->schema([
                    TextEntry::make('status')->label('Invoice Status')->badge(),
                    TextEntry::make('payment_status')->label('Payment Status')->badge()->color(fn ($state) => match ($state) {
                        'paid' => 'success', 'unpaid' => 'warning', default => 'gray'
                    }),
                    TextEntry::make('grand_total')->label('Grand Total (AED)')->money('AED')->weight('bold')->inlineLabel()->extraAttributes(['class' => 'tpz-record-total-highlight']),
                ]),
                Section::make('Related Records')->icon('heroicon-o-link')->schema($related ?: [TextEntry::make('related_record_notice')->hiddenLabel()->state('No authorized related order available.')]),
                Section::make('Activity & History')->icon('heroicon-o-clock')->schema([
                    View::make('filament.pages.partials.native-invoice-history')->viewData([
                        'invoice' => $invoice,
                        'payments' => $invoice->paymentEvents()->with('changedBy:id,name')->latest('id')->limit(30)->get(['id', 'tax_invoice_id', 'status', 'changed_by_user_id', 'created_at']),
                    ]),
                ]),
            ]),
            ...$remaining,
        ]);
    }

    protected function getHeaderActions(): array
    {
        return $this->presentDocumentActions([
            ...array_values(array_filter(parent::getHeaderActions(), fn ($action): bool => $action->getName() !== 'back')),
            Action::make('copyWhatsApp')->label('Copy WhatsApp')->icon('heroicon-o-clipboard')
                ->visible(fn (): bool => app(InvoiceAuthorization::class)->allows(auth()->user(), InvoicePermission::Export, $this->record))
                ->action(function (): void {
                    abort_unless(app(InvoiceAuthorization::class)->allows(auth()->user(), InvoicePermission::Export, $this->record), 403);
                    $invoice = $this->getRecord();
                    $message = "Invoice {$invoice->invoice_number}\nCustomer: {$invoice->customer_name}\nTotal: AED ".number_format((float) $invoice->grand_total, 2);
                    $this->js('navigator.clipboard.writeText('.Js::from($message).')');
                }),
        ]);
    }
}
