<?php

namespace App\Filament\Resources\MarketplaceReturnRemovals\Pages;

use App\DTOs\Returns\InspectCustomerReturnItemData;
use App\Enums\MarketplaceReturnRemovalStatus;
use App\Exceptions\CustomerReturnException;
use App\Filament\Resources\MarketplaceReturnRemovals\MarketplaceReturnRemovalResource;
use App\Services\Returns\MarketplaceReturnService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;

class ViewMarketplaceReturnRemoval extends ViewRecord
{
    protected static string $resource = MarketplaceReturnRemovalResource::class;

    public function infolist(Schema $s): Schema
    {
        return $s->components([Section::make('Marketplace Removal')->columns(2)->schema([TextEntry::make('reference'), TextEntry::make('status')->badge(), TextEntry::make('platform.name')->label('Platform'), TextEntry::make('sourceWarehouse.name')->label('From'), TextEntry::make('destinationWarehouse.name')->label('To'), TextEntry::make('external_removal_reference')->label('External Reference')->placeholder('—')]), Section::make('Items')->schema([RepeatableEntry::make('displayItems')->schema([
            TextEntry::make('product.sku')->label('SKU'),
            TextEntry::make('product.name')->label('Product'),
            TextEntry::make('source_stock_type')->label('Source'),
            TextEntry::make('quantity')->label('Requested'),
            TextEntry::make('dispatched_quantity')->label('Dispatched'),
            TextEntry::make('received_quantity')->label('Received'),
            TextEntry::make('pending_dispatch_quantity')->label('Pending Dispatch')->state(fn ($record): int => max(0, (int) $record->quantity - (int) $record->dispatched_quantity)),
            TextEntry::make('in_transit_quantity')->label('In Transit')->state(fn ($record): int => max(0, (int) $record->dispatched_quantity - (int) $record->received_quantity)),
            TextEntry::make('qc_completed_quantity')->label('QC Completed')->state(fn ($record): int => max(0, (int) $record->received_quantity - app(MarketplaceReturnService::class)->pendingRemovalQcQuantity($record))),
            TextEntry::make('pending_qc_quantity')->label('Pending QC')->state(fn ($record): int => app(MarketplaceReturnService::class)->pendingRemovalQcQuantity($record)),
        ])])]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('dispatch')->label('Mark Dispatched')->requiresConfirmation()->visible(fn () => $this->record->status === MarketplaceReturnRemovalStatus::Requested && auth()->user()->can('marketplace_return.dispatch_to_company', $this->record))->action(fn () => $this->run('Cannot dispatch removal', fn () => app(MarketplaceReturnService::class)->dispatch($this->record, (string) str()->uuid(), auth()->user()))),
            Action::make('receive')->label('Receive at Company')->color('success')->requiresConfirmation()->visible(fn () => $this->record->status === MarketplaceReturnRemovalStatus::Dispatched && auth()->user()->can('marketplace_return.receive_company', $this->record))->action(fn () => $this->run('Cannot receive removal', fn () => app(MarketplaceReturnService::class)->receive($this->record, (string) str()->uuid(), auth()->user()))),
            Action::make('inspect')->label('QC Marketplace Removal')->color('success')->schema([
                Select::make('item_id')->label('Product awaiting QC')->searchable()->options(fn (): array => $this->eligibleQcOptions())->required(),
                TextInput::make('sellable_quantity')->label('Sellable Qty')->integer()->minValue(0)->default(0)->required(),
                TextInput::make('damaged_quantity')->label('Damaged Qty')->integer()->minValue(0)->default(0)->required(),
                Textarea::make('notes')->maxLength(2000),
            ])->visible(fn () => $this->record->status === MarketplaceReturnRemovalStatus::Received && auth()->user()->can('return.inspect') && $this->eligibleQcOptions() !== [])->action(fn (array $data) => $this->run('Cannot inspect Marketplace Removal', fn () => $this->inspectEligibleItem($data))),
        ];
    }

    /** @return array<int, string> */
    private function eligibleQcOptions(): array
    {
        return $this->record->items()->with('product')->get()
            ->mapWithKeys(function ($item): array {
                $pending = app(MarketplaceReturnService::class)->pendingRemovalQcQuantity($item);
                if ($pending < 1 || $item->destination_product_inventory_id === null) {
                    return [];
                }

                $product = $item->product;
                $specifications = collect([
                    $product->model,
                    $product->processor_model ?: $product->processor,
                    $product->ram,
                    $product->storage,
                    $product->screen_size,
                ])->filter()->implode(' · ');
                $label = trim(($product->model ? $product->model.' · ' : '').$product->sku.' · '.$product->name);
                if ($specifications !== '') {
                    $label .= ' · '.$specifications;
                }

                return [$item->id => $label.' · Pending QC: '.$pending];
            })->all();
    }

    private function inspectEligibleItem(array $data): void
    {
        $item = $this->record->items()->findOrFail($data['item_id']);
        if (! array_key_exists($item->id, $this->eligibleQcOptions())) {
            throw new CustomerReturnException('This Marketplace Removal item has no quantity remaining for QC. Refresh the record and select an eligible item.');
        }

        app(MarketplaceReturnService::class)->inspectRemovalItem($item, new InspectCustomerReturnItemData((int) $data['sellable_quantity'], (int) $data['damaged_quantity'], (string) str()->uuid(), $data['notes'] ?? null), auth()->user());
    }

    private function run(string $t, callable $o): void
    {
        try {
            $o();
            $this->record->refresh();
        } catch (CustomerReturnException$e) {
            Notification::make()->danger()->title($t)->body($e->getMessage())->send();
            throw new Halt;
        }
    }
}
