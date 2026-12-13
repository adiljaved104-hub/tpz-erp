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
        $header = $details = $qc = $timeline = $information = $customer = $notes = $documentSummary = $secondary = $context = $summary = [];
        foreach ($schema->getComponents(withHidden: true) as $component) {
            $heading = $component instanceof Section ? $component->getHeading() : null;
            if (in_array($heading, ['Order', 'Web Sale'], true)) {
                $identity = [];
                foreach ($component->getChildSchema()->getComponents(withHidden: true) as $entry) {
                    $name = $entry instanceof TextEntry ? $entry->getName() : '';
                    if (in_array($name, ['reference', 'status', 'web_sales_status', 'order_date'], true)) {
                        if ($name === 'reference') {
                            $entry->weight('bold')->extraAttributes(['class' => 'tpz-record-reference']);
                        }
                        $identity[] = $entry->label($name === 'web_sales_status' ? 'Delivery Status' : ($name === 'status' ? 'Order Status' : $entry->getLabel()));
                    } elseif (in_array($name, ['platform.name', 'web_sales_channel', 'warehouse.name', 'handledBy.name', 'customer_name'], true)) {
                        if (in_array($name, ['platform.name', 'web_sales_channel'], true)) {
                            $entry->badge()->color('primary');
                        } else {
                            $entry->icon($name === 'warehouse.name' ? 'heroicon-o-building-storefront' : 'heroicon-o-user');
                        }
                        $context[] = $entry->columnSpan(1);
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
                $header[] = $component->heading(null)->schema($identity)->columns(['default' => 2, 'md' => 4])->compact()->columnSpanFull()->extraAttributes(['class' => 'tpz-record-identity']);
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
                        if ($webSale) {
                            $fields[] = 'stock_source_snapshot';
                        }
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
                                    ? ['upgradeSelection', 'reservation.allocationLines.account:id,name', 'manualSourcingLine', 'allocationConsumptionEvents', 'order:id,warehouse_id'] : ['upgradeSelection'])->orderBy('line_number')->get(),
                                'showPrices' => $selling,
                                'showStockSources' => $webSale,
                            ]),
                        ]);
                        if ($selling) {
                            $summary[] = Section::make('Order Summary')->icon('heroicon-o-calculator')->compact()->schema([
                                View::make('filament.pages.partials.native-order-totals')->viewData(['totals' => $totals ?? []]),
                            ])->extraAttributes(['class' => 'tpz-record-summary']);
                        }
                    }
                }
                $details[] = $component->columnSpanFull();
            }
        }

        $details = [
            ...$details,
            ...$summary,
            ...($information || $customer ? [Section::make('Additional Information')->icon('heroicon-o-information-circle')->schema([...$information, ...$customer])->columns(['default' => 1, 'md' => 2])->compact()->columnSpan(1)->extraAttributes(['class' => 'tpz-record-information'])] : []),
            ...($notes ? [Section::make('Notes')->schema($notes)->compact()->columnSpanFull()] : []),
        ];
        $order = $schema->getRecord();
        $invoices = $order instanceof Order && TaxInvoiceResource::canViewAny()
            ? TaxInvoiceResource::getEloquentQuery()->where('source_order_id', $order->id)->latest('id')->limit(25)->get()
                ->filter(fn ($invoice): bool => TaxInvoiceResource::canView($invoice)) : collect();
        $details[] = Section::make('Payment & Fulfillment')->icon('heroicon-o-credit-card')->compact()->columnSpan(1)->schema([
            View::make('filament.pages.partials.native-order-payment')->viewData(['invoices' => $invoices]),
        ]);
        if ($order instanceof Order) {
            $details[] = Section::make('Recorded Order Timeline')->icon('heroicon-o-clock')->compact()->columnSpan(1)->schema([
                View::make('filament.pages.partials.workspace-order-timeline')->viewData([
                    'events' => $order->statusEvents()->with('actor:id,name')->oldest('id')->limit(20)->get(),
                ]),
            ]);
        }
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
            ...($context ? [Section::make()->schema($context)->columns(['default' => 2, 'md' => 4])->compact()->columnSpanFull()->extraAttributes(['class' => 'tpz-record-context'])] : []),
            Tabs::make('Sales record sections')->tabs($tabs)->columnSpanFull(),
        ]);
    }
}
