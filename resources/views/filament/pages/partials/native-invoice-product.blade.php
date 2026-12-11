<div class="flex items-center gap-3 min-w-0">
    @if($item->product_id)<span class="tpz-b74-image-fallback shrink-0" aria-hidden="true"><x-filament::icon icon="heroicon-o-photo" class="size-5"/><img src="{{ route('product-images.show', $item->product_id) }}" alt="" width="52" height="40" loading="lazy" onerror="this.style.display='none'"/></span>@endif
    <span class="min-w-0 break-words">{{ $item->description }}</span>
</div>
