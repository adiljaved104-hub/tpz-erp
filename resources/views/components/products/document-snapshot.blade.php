@props(['description', 'productId' => null])
<span class="tpz-document-product">
    <span class="tpz-document-product-image" aria-hidden="true"><x-filament::icon icon="heroicon-o-computer-desktop" class="size-6" />@if($productId)<img src="{{ route('product-images.show', $productId) }}" alt="" width="64" height="48" loading="lazy" onerror="this.style.display='none'" />@endif</span>
    <span class="tpz-document-product-description">{{ $description }}</span>
</span>
