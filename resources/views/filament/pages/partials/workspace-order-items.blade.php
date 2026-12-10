<div class="overflow-x-auto">
    <table class="tpz-workspace-table w-full">
        <thead><tr><th>#</th><th>Product / Description</th><th>SKU</th><th class="text-right">Qty</th>@if($showPrices)<th class="text-right">Unit price (AED)</th><th class="text-right">Total (AED)</th>@endif</tr></thead>
        <tbody>
            @forelse($items as $item)
                <tr wire:key="native-order-item-{{ $item->id }}">
                    <td>{{ $item->line_number }}</td>
                    <td class="min-w-56">
                        {{-- All descriptions and configurations remain saved order snapshots. --}}
                        <x-products.operational-order-items :items="collect([$item])" :show-images="true" />
                        @if($item->upgradeSelection)<small class="block text-gray-500">{{ $item->upgradeSelection->description() }}</small>@endif
                        @if($showStockSources && $item->reservation?->allocationLines->isNotEmpty())<small class="block text-gray-500">Stock consumption: {{ $item->reservation->allocationLines->map(fn ($line) => ($line->account?->name ?? 'Unavailable source').' × '.$line->quantity)->join(', ') }}</small>@endif
                    </td>
                    <td>{{ $item->sku ?: '—' }}</td>
                    <td class="text-right">{{ number_format($item->ordered_quantity) }}</td>
                    @if($showPrices)<td class="text-right">{{ number_format((float) $item->selling_price, 2) }}</td><td class="text-right font-semibold">{{ number_format((float) $item->line_total, 2) }}</td>@endif
                </tr>
            @empty
                <tr><td colspan="{{ $showPrices ? 6 : 4 }}" class="text-center text-gray-500">No saved order items.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
