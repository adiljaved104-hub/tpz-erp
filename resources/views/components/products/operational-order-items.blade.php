@props(['items', 'showImages' => false])

<span class="block space-y-2">
    @forelse($items->take(2) as $item)
        <span class="{{ $showImages ? 'flex items-start gap-2' : 'block' }}">
            @if($showImages)
                <span class="tpz-b74-image-fallback tpz-b74-image-fallback--option shrink-0" aria-hidden="true"><x-filament::icon icon="heroicon-o-photo" class="size-5" />@if($item->product_id)<img src="{{ route('product-images.show', $item->product_id) }}" alt="" width="52" height="40" loading="lazy" onerror="this.style.display='none'" />@endif</span>
            @endif
            <span class="min-w-0">
            {{-- Saved order descriptions must never be replaced with today's catalog configuration. --}}
            <x-products.operational-snapshot :original-title="$item->product_name ?: 'Product'" />
            @if($item->sku)<span class="block text-xs text-gray-500 dark:text-gray-400">SKU: {{ $item->sku }}</span>@endif
            </span>
        </span>
    @empty
        <span aria-label="No saved product description">—</span>
    @endforelse
    @if($items->count() > 2)
        <span class="text-xs text-primary-600 dark:text-primary-400">+{{ $items->count() - 2 }} more — Quick View</span>
    @endif
</span>
