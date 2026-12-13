<div class="flex items-center gap-3 min-w-0">
    <span class="tpz-b74-image-fallback shrink-0" aria-hidden="true"><x-filament::icon icon="heroicon-o-photo" class="size-6"/><img src="{{ route('product-images.show', $reservation->product_id) }}" alt="" loading="lazy" width="64" height="48" onerror="this.style.display='none'"/></span>
    <div class="min-w-0">@if($reservation->orderItem)<x-products.operational-snapshot :original-title="$reservation->orderItem->product_name ?: 'Product'"/>@elseif($reservation->product)<x-products.operational-display :product="$reservation->product"/>@endif</div>
</div>
