<?php

namespace App\Support;

use App\Enums\OrderPermission;
use App\Enums\WebSalesPermission;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Models\Order;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\WebSalesAuthorization;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/** Native presentation of the original infolist; no alternative mutation engine. */
final class NativeSalesRecordLayout
{
    public static function configure(Schema $schema, bool $webSale = false): Schema
    {
        $header = $details = $qc = $timeline = $information = $customer = $notes = $documentSummary = [];
        foreach ($schema->getComponents(withHidden: true) as $component) {
            $heading = $component instanceof Section ? $component->getHeading() : null;
            if (in_array($heading, ['Order', 'Web Sale'], true)) {
                $identity = [];
                foreach ($component->getChildSchema()->getComponents(withHidden: true) as $entry) {
                    $name = $entry instanceof TextEntry ? $entry->getName() : '';
                    if (in_array($name, ['reference', 'status', 'web_sales_status', 'order_date'], true)) {
                        $identity[] = $entry;
                    } elseif (str_starts_with($name, 'customer_')) {
                        $customer[] = $entry;
                    } elseif ($name === 'notes') {
                        $notes[] = $entry;
                    } elseif (str_starts_with($name, 'marketplace_invoice')) {
                        $documentSummary[] = $entry;
                    } else {
                        $information[] = $entry;
                    }
                }
                $header[] = $component->heading(null)->schema($identity)->columns(3)->compact()->columnSpanFull();
            } elseif ($heading === 'QC Unit Traceability') {
                $qc[] = $component;
            } elseif ($heading === 'Timeline') {
                $timeline[] = $component->collapsed(false);
            } else {
                if ($heading === 'Products') {
                    $order = $schema->getRecord();
                    if ($order instanceof Order) {
                        $selling = $webSale
                            ? app(WebSalesAuthorization::class)->allows(auth()->user(), WebSalesPermission::ViewRevenue, $order)
                            : app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $order);
                        $fields = ['id', 'order_id', 'line_number', 'product_id', 'sku', 'product_name', 'ordered_quantity'];
                        if ($selling) {
                            array_push($fields, 'selling_price', 'line_total');
                        }
                        $component->heading('Order Items')->schema([
                            View::make('filament.pages.partials.workspace-order-items')->viewData([
                                'items' => $order->items()->select($fields)->with($webSale
                                    ? ['upgradeSelection', 'reservation.allocationLines.account:id,name'] : ['upgradeSelection'])->orderBy('line_number')->get(),
                                'showPrices' => $selling,
                                'showStockSources' => $webSale,
                            ]),
                        ]);
                    }
                }
                $details[] = $component->columnSpanFull();
            }
        }

        $details = [
            ...($customer ? [Section::make('Customer Information')->schema($customer)->columns(2)->compact()->columnSpanFull()] : []),
            ...$details,
            ...($information ? [Section::make('Order Information')->schema($information)->columns(2)->compact()->columnSpanFull()] : []),
            ...($notes ? [Section::make('Notes')->schema($notes)->compact()->columnSpanFull()] : []),
        ];
        $order = $schema->getRecord();
        if (! $webSale && $order instanceof Order && app(OrderAuthorization::class)->allows(auth()->user(), OrderPermission::ViewSellingPrice, $order)) {
            $details[] = Section::make('Order Summary')->columns(2)->compact()->schema([
                TextEntry::make('subtotal')->label('Items Total')->money('AED')->placeholder('Not recorded'),
                TextEntry::make('discount_total')->label('Discount')->money('AED')->placeholder('Not recorded'),
                TextEntry::make('vat_total')->label('Recorded VAT')->money('AED')->placeholder('Not recorded'),
                TextEntry::make('grand_total')->label('Order Total (AED)')->money('AED')->weight('bold')->placeholder('Not recorded'),
            ]);
        }
        $tabs = [Tab::make('Order Details')->icon('heroicon-o-list-bullet')->schema($details)];
        if ($timeline === [] && $order instanceof Order) {
            $timeline[] = Section::make('Order Timeline')->schema([
                View::make('filament.pages.partials.workspace-order-timeline')->viewData([
                    'events' => $order->statusEvents()->with('actor:id,name')->get(),
                ]),
            ]);
        }
        if ($qc !== []) {
            $tabs[] = Tab::make('QC & Operations')->icon('heroicon-o-shield-check')->schema($qc);
        }
        if ($timeline !== []) {
            $tabs[] = Tab::make('Timeline')->icon('heroicon-o-clock')->schema($timeline);
        }
        if ($order instanceof Order && ($documentSummary || TaxInvoiceResource::canViewAny())) {
            $tabs[] = Tab::make('Documents')->icon('heroicon-o-document-text')->schema([
                ...($documentSummary ? [Section::make('Recorded Document Status')->schema($documentSummary)->columns(2)->compact()] : []),
                ...(TaxInvoiceResource::canViewAny() ? [View::make('filament.pages.partials.workspace-order-documents')->viewData([
                    'invoices' => TaxInvoiceResource::getEloquentQuery()->where('source_order_id', $order->id)
                        ->latest('id')->limit(25)->get()->filter(fn ($invoice): bool => TaxInvoiceResource::canView($invoice)),
                ])] : []),
            ]);
        }
        if ($order instanceof Order && ActivityLogResource::canViewAny()) {
            $tabs[] = Tab::make('Activity Log')->icon('heroicon-o-clipboard-document-list')->schema([
                View::make('filament.pages.partials.workspace-order-activity')->viewData([
                    'events' => ActivityLogResource::getEloquentQuery()->whereMorphedTo('subject', $order)
                        ->with('actor:id,name')->latest('id')->limit(50)->get(['id', 'actor_user_id', 'event', 'created_at']),
                ]),
            ]);
        }

        return $schema->columns(1)->components([
            ...$header,
            Tabs::make('Sales record sections')->tabs($tabs)->columnSpanFull(),
        ]);
    }
}
