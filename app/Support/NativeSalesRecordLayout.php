<?php

namespace App\Support;

use App\Enums\OrderPermission;
use App\Enums\WebSalesPermission;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Models\Order;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Authorization\WebSalesAuthorization;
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
        $header = $details = $qc = $timeline = [];
        foreach ($schema->getComponents(withHidden: true) as $component) {
            $heading = $component instanceof Section ? $component->getHeading() : null;
            if (in_array($heading, ['Order', 'Web Sale'], true)) {
                $header[] = $component->columns(['default' => 1, 'md' => 3])->columnSpanFull();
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

        $tabs = [Tab::make('Order Details')->icon('heroicon-o-list-bullet')->schema($details)];
        $order = $schema->getRecord();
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
        if ($order instanceof Order && TaxInvoiceResource::canViewAny()) {
            $tabs[] = Tab::make('Documents')->icon('heroicon-o-document-text')->schema([
                View::make('filament.pages.partials.workspace-order-documents')->viewData([
                    'invoices' => TaxInvoiceResource::getEloquentQuery()->where('source_order_id', $order->id)
                        ->latest('id')->limit(25)->get()->filter(fn ($invoice): bool => TaxInvoiceResource::canView($invoice)),
                ]),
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
