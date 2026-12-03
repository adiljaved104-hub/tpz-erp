<?php

namespace App\Filament\Resources\MarketplaceReturnRemovals\Pages;

use App\DTOs\Returns\InspectCustomerReturnItemData;
use App\Exceptions\CustomerReturnException;
use App\Filament\Resources\MarketplaceReturnRemovals\MarketplaceReturnRemovalResource;
use App\Services\Returns\MarketplaceReturnService;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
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
            TextEntry::make('cancelled_quantity')->label('Cancelled')->state(fn ($record): int => (int) $record->quantityEvents()->where('event_type', 'cancel')->sum('quantity')),
            TextEntry::make('net_requested_quantity')->label('Net Requested')->state(fn ($record): int => max(0, (int) $record->quantity - (int) $record->quantityEvents()->where('event_type', 'cancel')->sum('quantity'))),
            TextEntry::make('pending_dispatch_quantity')->label('Pending Dispatch')->state(fn ($record): int => max(0, (int) $record->quantity - (int) $record->dispatched_quantity - (int) $record->quantityEvents()->where('event_type', 'cancel')->sum('quantity'))),
            TextEntry::make('in_transit_quantity')->label('In Transit')->state(fn ($record): int => max(0, (int) $record->dispatched_quantity - (int) $record->received_quantity)),
            TextEntry::make('qc_completed_quantity')->label('QC Completed')->state(fn ($record): int => max(0, (int) $record->received_quantity - app(MarketplaceReturnService::class)->pendingRemovalQcQuantity($record))),
            TextEntry::make('pending_qc_quantity')->label('Pending QC')->state(fn ($record): int => app(MarketplaceReturnService::class)->pendingRemovalQcQuantity($record)),
            RepeatableEntry::make('quantityEvents')->label('Quantity History')->schema([
                TextEntry::make('event_type')->label('Event'),
                TextEntry::make('quantity')->label('Qty'),
                TextEntry::make('actor.name')->label('Recorded by'),
                TextEntry::make('stockMovement.reference')->label('Movement reference')->placeholder('—'),
                TextEntry::make('stockMovement.warehouse.name')->label('Movement location')->placeholder('Outstanding request'),
                TextEntry::make('external_reference')->label('Shipment reference')->placeholder('—'),
                TextEntry::make('reason')->label('Reason')->placeholder('—'),
                TextEntry::make('occurred_at')->label('Recorded at')->dateTime(),
            ])->columns(4)->columnSpanFull(),
        ])])]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('dispatch')->label('Record Partial Dispatch')->schema([$this->quantityRepeater('dispatch'), TextInput::make('external_reference')->label('Shipment / Carrier Reference')->maxLength(255), Hidden::make('idempotency_key')->default(fn (): string => (string) str()->uuid())->required()])->requiresConfirmation()->visible(fn () => $this->hasOutstandingDispatch() && auth()->user()->can('marketplace_return.dispatch_to_company', $this->record))->action(fn (array $data) => $this->run('Cannot dispatch removal', fn () => app(MarketplaceReturnService::class)->dispatch($this->record, $data['idempotency_key'], auth()->user(), $this->quantityMap($data), $data['external_reference'] ?? null))),
            Action::make('receive')->label('Record Partial Receiving')->color('success')->schema([$this->quantityRepeater('receive'), TextInput::make('external_reference')->label('Delivery / Receiving Reference')->maxLength(255), Hidden::make('idempotency_key')->default(fn (): string => (string) str()->uuid())->required()])->requiresConfirmation()->visible(fn () => $this->hasInTransitQuantity() && auth()->user()->can('marketplace_return.receive_company', $this->record))->action(fn (array $data) => $this->run('Cannot receive removal', fn () => app(MarketplaceReturnService::class)->receive($this->record, $data['idempotency_key'], auth()->user(), $this->quantityMap($data), $data['external_reference'] ?? null))),
            Action::make('cancelOutstanding')->label('Cancel Outstanding Qty')->color('danger')->schema([$this->quantityRepeater('cancel'), Textarea::make('reason')->label('Cancellation reason')->required()->maxLength(2000), Hidden::make('idempotency_key')->default(fn (): string => (string) str()->uuid())->required()])->requiresConfirmation()->visible(fn () => $this->hasOutstandingDispatch() && auth()->user()->can('marketplace_return.cancel_undispatched', $this->record))->action(fn (array $data) => $this->run('Cannot cancel outstanding quantity', fn () => app(MarketplaceReturnService::class)->cancelOutstanding($this->record, $data['idempotency_key'], auth()->user(), $data['reason'], $this->quantityMap($data)))),
            Action::make('inspect')->label('QC Marketplace Removal')->color('success')->schema([
                Select::make('item_id')->label('Product awaiting QC')->searchable()->options(fn (): array => $this->eligibleQcOptions())->required(),
                TextInput::make('sellable_quantity')->label('Sellable Qty')->integer()->minValue(0)->default(0)->required(),
                TextInput::make('damaged_quantity')->label('Damaged Qty')->integer()->minValue(0)->default(0)->required(),
                Textarea::make('notes')->maxLength(2000),
                Hidden::make('idempotency_key')->default(fn (): string => (string) str()->uuid())->required(),
            ])->visible(fn () => auth()->user()->can('return.inspect') && $this->eligibleQcOptions() !== [])->action(fn (array $data) => $this->run('Cannot inspect Marketplace Removal', fn () => $this->inspectEligibleItem($data))),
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

        app(MarketplaceReturnService::class)->inspectRemovalItem($item, new InspectCustomerReturnItemData((int) $data['sellable_quantity'], (int) $data['damaged_quantity'], $data['idempotency_key'], $data['notes'] ?? null), auth()->user());
    }

    private function quantityRepeater(string $type): Repeater
    {
        return Repeater::make('quantities')
            ->label(match ($type) {
                'dispatch' => 'Shipment quantities', 'receive' => 'Received quantities', default => 'Cancellation quantities'
            })
            ->default(fn (): array => $this->record->items()->with('product')->get()->map(function ($item) use ($type): array {
                $cancelled = (int) $item->quantityEvents()->where('event_type', 'cancel')->sum('quantity');
                $remaining = match ($type) {
                    'dispatch', 'cancel' => max(0, (int) $item->quantity - (int) $item->dispatched_quantity - $cancelled),
                    'receive' => max(0, (int) $item->dispatched_quantity - (int) $item->received_quantity),
                };

                return ['item_id' => $item->id, 'product_label' => $item->product->sku.' · '.$item->product->name, 'quantity' => $remaining];
            })->filter(fn (array $line): bool => $line['quantity'] > 0)->values()->all())
            ->minItems(0)
            ->addable(false)
            ->deletable(false)
            ->reorderable(false)
            ->schema([
                Hidden::make('item_id')->required(),
                TextInput::make('product_label')->label('Product')->disabled()->dehydrated(false),
                TextInput::make('quantity')->label('Qty')->integer()->minValue(0)->required(),
            ])->columns(2);
    }

    /** @return array<int, int> */
    private function quantityMap(array $data): array
    {
        return collect($data['quantities'] ?? [])->mapWithKeys(fn (array $line): array => [(int) $line['item_id'] => (int) $line['quantity']])->all();
    }

    private function hasOutstandingDispatch(): bool
    {
        return $this->record->items()->get()->contains(fn ($item): bool => (int) $item->quantity - (int) $item->dispatched_quantity - (int) $item->quantityEvents()->where('event_type', 'cancel')->sum('quantity') > 0);
    }

    private function hasInTransitQuantity(): bool
    {
        return $this->record->items()->get()->contains(fn ($item): bool => (int) $item->dispatched_quantity > (int) $item->received_quantity);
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
