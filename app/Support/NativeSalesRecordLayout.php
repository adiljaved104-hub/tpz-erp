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
        $header = $details = $qc = $timeline = $information = $customer = $notes = $documentSummary = $secondary = [];
        foreach ($schema->getComponents(withHidden: true) as $component) {
            $heading = $component instanceof Section ? $component->getHeading() : null;
            if (in_array($heading, ['Order', 'Web Sale'], true)) {
                $identity = [];
                foreach ($component->getChildSchema()->getComponents(withHidden: true) as $entry) {
                    $name = $entry instanceof TextEntry ? $entry->getName() : '';
                    if (in_array($name, ['reference', 'status', 'web_sales_status', 'order_date'], true)) {
                        if ($name === 'reference') {
                            $entry->weight('bold');
                        }
                        $identity[] = $entry->label($name === 'web_sales_status' ? 'Delivery Status' : ($name === 'status' ? 'Order Status' : $entry->getLabel()));
                    } elseif (str_starts_with($name, 'customer_')) {
                        $customer[] = $entry->columnSpan(1);
                    } elseif ($name === 'notes') {
                        $notes[] = $entry;
                    } elseif (str_starts_with($name, 'marketplace_invoice')) {
                        $documentSummary[] = $entry;
                    } else {
                        $information[] = $entry->columnSpan(1);
                    }
                }
                if ($webSale) {
                    $identity[] = TextEntry::make('status')->label('Order Status')->badge();
                }
                $header[] = $component->heading(null)->schema($identity)->columns($webSale ? 4 : 3)->compact()->columnSpanFull();
            } elseif ($heading === 'QC Unit Traceability') {
                $qc[] = $component;
            } elseif ($heading === 'Timeline') {
                $timeline[] = $component->collapsed(false);
            } elseif (in_array($heading, ['Financial Summary', 'Returns / Service'], true)) {
                // Preserve the original permission-controlled entries, away from the customer-facing totals.
                $secondary[] = $component->columns(2)->compact()->collapsed()->columnSpanFull();
            } elseif ($heading === 'Delivery') {
                $secondary[] = $component->columns(2)->compact()->columnSpanFull();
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
                        // The Web Sales read projection includes grand_total only.
                        // Fetch its already-recorded component totals AFTER the same
                        // row and revenue guards, without recalculating or saving.
                        $totals = $selling ? WorkspaceModules::recordQuery($webSale ? 'web-sales-orders' : 'orders')
                            ->whereKey($order->id)->addSelect(['subtotal', 'discount_total', 'vat_total', 'grand_total'])
                            ->first()?->only(['subtotal', 'discount_total', 'vat_total', 'grand_total']) : [];
                        $component->heading('Order Items')->schema([
                            View::make('filament.pages.partials.workspace-order-items')->viewData([
                                'items' => $order->items()->select($fields)->with($webSale
                                    ? ['upgradeSelection', 'reservation.allocationLines.account:id,name'] : ['upgradeSelection'])->orderBy('line_number')->get(),
                                'showPrices' => $selling,
                                'showStockSources' => $webSale,
                            ]),
                            ...($selling ? [View::make('filament.pages.partials.native-order-totals')->viewData([
                                'totals' => $totals ?? [],
                            ])] : []),
                        ]);
                    }
                }
                $details[] = $component->columnSpanFull();
            }
        }

        $details = [
            Section::make('Customer Information')->icon('heroicon-o-user')->schema($customer ?: [
                TextEntry::make('customer_name')->label('Customer')->placeholder('Not recorded'),
            ])->columns(1)->compact()->columnSpan(1),
            ...($information ? [Section::make('Order Information')->icon('heroicon-o-shopping-bag')->schema($information)->columns(1)->compact()->columnSpan(1)] : []),
            ...$details,
            ...($notes ? [Section::make('Notes')->schema($notes)->compact()->columnSpanFull()] : []),
        ];
        $order = $schema->getRecord();
        $invoices = $order instanceof Order && TaxInvoiceResource::canViewAny()
            ? TaxInvoiceResource::getEloquentQuery()->where('source_order_id', $order->id)->latest('id')->limit(25)->get()
                ->filter(fn ($invoice): bool => TaxInvoiceResource::canView($invoice)) : collect();
        $details[] = Section::make('Payment & Status')->icon('heroicon-o-credit-card')->compact()->columnSpanFull()->schema([
            View::make('filament.pages.partials.native-order-payment')->viewData(['invoices' => $invoices]),
        ]);
        $tabs = [Tab::make('Order Details')->icon('heroicon-o-list-bullet')->columns(2)->schema($details)];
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
        if ($secondary !== []) {
            $tabs[] = Tab::make('Delivery & Financials')->schema($secondary);
        }
        if ($order instanceof Order && ($documentSummary || TaxInvoiceResource::canViewAny())) {
            $tabs[] = Tab::make('Documents')->icon('heroicon-o-document-text')->schema([
                ...($documentSummary ? [Section::make('Recorded Document Status')->schema($documentSummary)->columns(2)->compact()] : []),
                ...(TaxInvoiceResource::canViewAny() ? [View::make('filament.pages.partials.workspace-order-documents')->viewData([
                    'invoices' => $invoices,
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
