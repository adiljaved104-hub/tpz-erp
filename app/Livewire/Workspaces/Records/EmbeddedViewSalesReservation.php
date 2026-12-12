<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\InventoryReservations\Pages\ViewInventoryReservation;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use App\Livewire\Workspaces\Concerns\PresentsSalesDocument;
use App\Models\InventoryReservation;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class EmbeddedViewSalesReservation extends ViewInventoryReservation
{
    use AuthorizesWorkspaceRecordPage;
    use PresentsSalesDocument;

    public function infolist(Schema $schema): Schema
    {
        $record = $this->getRecord();
        $orderId = $record->orderItem?->order_id ?? $record->converted_order_id;
        $order = $orderId && OrderResource::canViewAny() ? OrderResource::getEloquentQuery()->whereKey($orderId)->first() : null;
        $order = $order && OrderResource::canView($order) ? $order : null;
        $invoice = $order && TaxInvoiceResource::canViewAny()
            ? TaxInvoiceResource::getEloquentQuery()->where('source_order_id', $order->id)->latest('id')->first() : null;
        $invoice = $invoice && TaxInvoiceResource::canView($invoice) ? $invoice : null;
        $schema = parent::infolist($schema);
        $identity = $items = $information = $notes = [];
        foreach ($schema->getComponents(withHidden: true) as $section) {
            $entries = $section->getChildSchema()->getComponents(withHidden: true);
            foreach ($entries as $entry) {
                if ($entry instanceof TextEntry && $entry->getName() === 'product.name') {
                    $items[] = TextEntry::make('workspace_product')->label('Product')->state(
                        fn (InventoryReservation $record): HtmlString => new HtmlString(view('filament.pages.partials.native-reservation-product', ['reservation' => $record])->render()),
                    )->columnSpanFull();
                } elseif ($entry instanceof TextEntry) {
                    $name = $entry->getName();
                    if (in_array($name, ['reference', 'status', 'reserved_at'], true)) {
                        if ($name === 'reference') {
                            $entry->extraAttributes(['class' => 'tpz-record-reference']);
                        }
                        $identity[] = $entry;
                    } elseif (in_array($name, ['product.sku', 'quantity', 'selling_price'], true)) {
                        $items[] = $entry;
                    } elseif ($name === 'reason') {
                        $notes[] = $entry;
                    } elseif ($name === 'convertedOrder.reference') {
                        continue;
                    } else {
                        if ($name === 'platform.name') {
                            $entry->state($order?->platform?->name ?? $record->platform?->name)->placeholder('Not recorded');
                        }
                        $information[] = $entry;
                    }
                }
            }
        }
        if ($order) {
            $information[] = TextEntry::make('related_sales_order')->label('Related Sales Order')->state($order->reference)
                ->afterContent([Action::make('viewRelatedOrder')->label('View Order')->link()
                    ->action(fn () => $this->dispatch('workspace-record-page-open', module: 'orders', operation: 'process', recordId: $order->id))]);
            $information[] = TextEntry::make('handled_by')->label('Handled By')->state($order->handledBy?->name)->placeholder('Not recorded');
        }

        return $schema->columns(['default' => 1, 'lg' => 2])->components([
            Section::make('Reservation')->schema($identity)->columns(['default' => 2, 'md' => 3])->compact()->columnSpanFull()->extraAttributes(['class' => 'tpz-record-identity']),
            View::make('filament.pages.partials.native-reservation-metrics')->viewData(['reservation' => $record])->columnSpanFull(),
            Section::make('Customer Information')->icon('heroicon-o-user')->schema([
                TextEntry::make('reservation_customer')->label('Customer')->state($invoice?->customer_name)->placeholder('Not recorded / unavailable')->inlineLabel(),
                TextEntry::make('reservation_phone')->label('Phone / WhatsApp')->state($invoice?->customer_phone)->placeholder('Not recorded / unavailable')->inlineLabel(),
                TextEntry::make('reservation_address')->label('Billing Address')->state($invoice?->customer_address)->placeholder('Not recorded / unavailable')->inlineLabel(),
            ]),
            Section::make('Delivery & Order Information')->icon('heroicon-o-truck')->schema($information)->columns(2),
            Section::make('Reserved Items')->icon('heroicon-o-cube')->schema($items)->columns(3)->columnSpanFull(),
            Section::make('Notes / Reference')->icon('heroicon-o-document-text')->schema($notes)->columnSpanFull(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return array_map(function ($action) {
            if ($action->getName() === 'openSalesOrder') {
                $action->url(null)->action(fn () => $this->dispatch('workspace-record-page-open',
                    module: 'orders', operation: 'process', recordId: $this->record->convertedOrder->getKey()));
            }

            return $action;
        }, parent::getHeaderActions());
    }
}
