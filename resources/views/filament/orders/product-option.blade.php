<span class="tpz-b74-product-option{{ $outOfStock ? ' tpz-b74-product-option--unavailable' : '' }}" title="{{ $product->name }}">
    <span class="tpz-b74-image-fallback tpz-b74-image-fallback--option" aria-hidden="true"><x-filament::icon icon="heroicon-o-photo" class="size-5" />@if($hasImage)<img src="{{ route('product-images.show', $product->id) }}" alt="" width="52" height="40" loading="lazy" onerror="this.style.display='none'" />@endif</span>
    <span class="tpz-b74-option-copy"><strong>{{ $product->sku }}</strong><b>{{ $formatted['heading'] }}</b>
        @foreach(['specifications', 'details', 'identifiers'] as $part)@if($formatted[$part] !== '')<small>{{ $formatted[$part] }}</small>@endif @endforeach
        @if($suffix !== '')<small>{{ $suffix }}</small>@endif
        <span class="tpz-b74-option-stock">Available: {{ max(0, (int) $inventory?->available_quantity - (int) $inventory?->reserved_quantity) }} | Reserved: {{ (int) $inventory?->reserved_quantity }}@if((int) $inventory?->qc_pending_quantity > 0) | QC Pending: {{ (int) $inventory?->qc_pending_quantity }}@endif @if($outOfStock)<em>{{ str_contains($stock, 'Awaiting QC') ? 'Awaiting QC' : 'Out of stock' }}</em>@endif</span>
    </span>
</span>
