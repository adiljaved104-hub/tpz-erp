@props(['items'])

<span class="block space-y-2">
    @forelse($items->take(2) as $item)
        <span class="block">
            {{-- Saved order descriptions must never be replaced with today's catalog configuration. --}}
            <x-products.operational-snapshot :original-title="$item->product_name ?: 'Product'" />
            @if($item->sku)<span class="block text-xs text-gray-500 dark:text-gray-400">SKU: {{ $item->sku }}</span>@endif
        </span>
    @empty
        <span aria-label="No saved product description">—</span>
    @endforelse
    @if($items->count() > 2)
        <span class="text-xs text-primary-600 dark:text-primary-400">+{{ $items->count() - 2 }} more — Quick View</span>
    @endif
</span>
