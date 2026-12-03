{{-- Scoped workspace preview and processing entry points; service methods re-authorize and recheck quantities. --}}
<div class="space-y-4">
    <div class="grid gap-3 sm:grid-cols-2">
        <div>
            <p class="text-xs text-gray-500 dark:text-gray-400">Reference</p>
            <p class="font-semibold text-gray-950 dark:text-white">{{ $record->reference ?? '—' }}</p>
        </div>
        <div>
            <p class="text-xs text-gray-500 dark:text-gray-400">Status</p>
            <p class="font-semibold text-gray-950 dark:text-white">{{ $record->status?->label() ?? '—' }}</p>
        </div>
        <div>
            <p class="text-xs text-gray-500 dark:text-gray-400">Marketplace</p>
            <p class="text-sm text-gray-900 dark:text-gray-100">{{ $record->platform?->name ?? '—' }}</p>
        </div>
        <div>
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $isCustomer ? 'Receiving warehouse' : 'Destination warehouse' }}</p>
            <p class="text-sm text-gray-900 dark:text-gray-100">{{ $isCustomer ? ($record->receivingWarehouse?->name ?? '—') : ($record->destinationWarehouse?->name ?? '—') }}</p>
        </div>
        @unless($isCustomer)
            <div>
                <p class="text-xs text-gray-500 dark:text-gray-400">Source marketplace location</p>
                <p class="text-sm text-gray-900 dark:text-gray-100">{{ $record->sourceWarehouse?->name ?? '—' }}</p>
            </div>
        @endunless
    </div>
    @unless($isCustomer)
        <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
            @foreach([
                'Requested' => $removalSummary['requested'], 'Cancelled' => $removalSummary['cancelled'],
                'Net requested' => $removalSummary['net_requested'], 'Dispatched' => $removalSummary['dispatched'],
                'Received' => $removalSummary['received'], 'Pending dispatch' => $removalSummary['pending_dispatch'],
                'In transit' => $removalSummary['in_transit'], 'QC completed' => $removalSummary['qc_completed'],
                'Pending QC' => $removalSummary['pending_qc'],
            ] as $label => $quantity)
                <div class="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-700 dark:bg-gray-800">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</p>
                    <p class="text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($quantity) }}</p>
                </div>
            @endforeach
        </div>
    @endunless
    <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-700">
        <table class="w-full text-left text-sm">
            <thead class="bg-gray-50 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                <tr>
                    <th class="px-3 py-2">Product / SKU</th>
                    <th class="px-3 py-2 text-right">Quantity</th>
                    @unless($isCustomer)
                        <th class="px-3 py-2 text-right">Cancelled</th>
                        <th class="px-3 py-2 text-right">Net requested</th>
                        <th class="px-3 py-2 text-right">Dispatched</th>
                        <th class="px-3 py-2 text-right">Received</th>
                        <th class="px-3 py-2 text-right">Pending dispatch</th>
                        <th class="px-3 py-2 text-right">In transit</th>
                        <th class="px-3 py-2 text-right">Pending QC</th>
                    @endunless
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse($record->displayItems as $item)
                    <tr>
                        <td class="px-3 py-2">
                            @if($isCustomer)
                                <div class="font-semibold whitespace-normal break-words text-gray-950 dark:text-white">{{ $item->product_name_snapshot ?? '—' }}</div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $item->sku_snapshot ?? '—' }}</div>
                            @else
                                <x-products.operational-display :product="$item->product" />
                            @endif
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ number_format($isCustomer ? $item->return_quantity : $item->quantity) }}</td>
                        @unless($isCustomer)
                            @php
                                $cancelled = (int) $item->quantityEvents->where('event_type', 'cancel')->sum('quantity');
                                $pendingDispatch = max(0, (int) $item->quantity - (int) $item->dispatched_quantity - $cancelled);
                                $inTransit = max(0, (int) $item->dispatched_quantity - (int) $item->received_quantity);
                                $pendingQc = app(\App\Services\Returns\MarketplaceReturnService::class)->pendingRemovalQcQuantity($item);
                            @endphp
                            <td class="px-3 py-2 text-right tabular-nums">{{ number_format($cancelled) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ number_format(max(0, (int) $item->quantity - $cancelled)) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ number_format($item->dispatched_quantity) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ number_format($item->received_quantity) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ number_format($pendingDispatch) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ number_format($inTransit) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ number_format($pendingQc) }}</td>
                        @endunless
                    </tr>
                @empty
                    <tr><td class="px-3 py-4 text-gray-500" colspan="{{ $isCustomer ? 2 : 9 }}">No authorized line items to display.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @unless($isCustomer)
        <section class="space-y-2" aria-label="Marketplace Removal quantity history">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Quantity movement history</h3>
            <ol class="space-y-2">
                @foreach($record->displayItems as $item)
                    @foreach($item->quantityEvents as $event)
                        <li class="rounded-lg border border-gray-200 px-3 py-2 text-sm dark:border-gray-700">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span class="font-semibold capitalize text-gray-950 dark:text-white">{{ $event->event_type }}</span>
                                <span class="tabular-nums text-gray-800 dark:text-gray-200">{{ number_format($event->quantity) }} units</span>
                                <span class="text-gray-700 dark:text-gray-300">{{ $event->occurred_at?->format('d M Y H:i') ?? '—' }}</span>
                                <span class="text-gray-700 dark:text-gray-300">by {{ $event->actor?->name ?? '—' }}</span>
                                <span class="text-gray-700 dark:text-gray-300">Location: {{ $event->stockMovement?->warehouse?->name ?? ($event->event_type === 'cancel' ? 'Outstanding request' : '—') }}</span>
                                @if($event->stockMovement?->reference)
                                    <span class="font-mono text-xs text-gray-600 dark:text-gray-400">Movement {{ $event->stockMovement->reference }}</span>
                                @endif
                                @if($event->external_reference)
                                    <span class="text-gray-700 dark:text-gray-300">External ref: {{ $event->external_reference }}</span>
                                @endif
                                @if($event->reason)
                                    <span class="text-gray-700 dark:text-gray-300">Reason: {{ $event->reason }}</span>
                                @endif
                            </div>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $item->product?->sku ?? '—' }} · {{ $item->product?->name ?? '—' }}</p>
                        </li>
                    @endforeach
                @endforeach
            </ol>
            @if($record->displayItems->every(fn ($item) => $item->quantityEvents->isEmpty()))
                <p class="text-sm text-gray-500 dark:text-gray-400">No quantity events recorded yet.</p>
            @endif
        </section>
    @endunless
    <div class="flex flex-wrap items-center justify-between gap-3">
        @unless($isCustomer)
            <div class="flex flex-wrap gap-2">
                @if($canDispatch)<x-filament::button type="button" size="sm" wire:click="mountRemovalAction('dispatch')">Partial dispatch</x-filament::button>@endif
                @if($canReceive)<x-filament::button type="button" color="success" size="sm" wire:click="mountRemovalAction('receive')">Partial receiving</x-filament::button>@endif
                @if($canCancel)<x-filament::button type="button" color="danger" size="sm" wire:click="mountRemovalAction('cancel')">Cancel outstanding</x-filament::button>@endif
                @if($canInspect)<x-filament::button type="button" color="success" size="sm" wire:click="mountRemovalAction('inspect')">QC received stock</x-filament::button>@endif
            </div>
        @endunless
        <x-filament::button tag="a" :href="$fullUrl" size="sm">{{ $actionLabel }}</x-filament::button>
    </div>
</div>
