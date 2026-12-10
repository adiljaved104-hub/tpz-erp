<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\InventoryReservations\Pages\ViewInventoryReservation;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use App\Models\InventoryReservation;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class EmbeddedViewSalesReservation extends ViewInventoryReservation
{
    use AuthorizesWorkspaceRecordPage;

    public function infolist(Schema $schema): Schema
    {
        $schema = parent::infolist($schema);
        foreach ($schema->getComponents(withHidden: true) as $section) {
            $entries = $section->getChildSchema()->getComponents(withHidden: true);
            $section->schema(array_map(function ($entry) {
                if ($entry instanceof TextEntry && $entry->getName() === 'product.name') {
                    return TextEntry::make('workspace_product')->label('Product')->state(
                        fn (InventoryReservation $record): HtmlString => new HtmlString($record->orderItem
                            ? view('components.products.operational-snapshot', ['originalTitle' => $record->orderItem->product_name ?: 'Product'])->render()
                            : view('components.products.operational-display', ['product' => $record->product])->render()),
                    );
                }

                return $entry;
            }, $entries));
        }

        return $schema;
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
