<span class="tpz-b74-product-option{{ $outOfStock ? ' tpz-b74-product-option--unavailable' : '' }}" title="{{ $product->name }}">
    @if($hasImage)<img src="{{ route('product-images.show', $product->id) }}" alt="" width="52" height="40" loading="lazy" />@endif
    <span class="tpz-b74-option-copy"><strong>{{ $product->sku }}</strong><b>{{ $formatted['heading'] }}</b>
        @foreach(['specifications', 'details', 'identifiers'] as $part)@if($formatted[$part] !== '')<small>{{ $formatted[$part] }}</small>@endif @endforeach
        @if($suffix !== '')<small>{{ $suffix }}</small>@endif
        <span class="tpz-b74-option-stock">Available: {{ max(0, (int) $inventory?->available_quantity - (int) $inventory?->reserved_quantity) }} | Reserved: {{ (int) $inventory?->reserved_quantity }}@if($outOfStock)<em>{{ str_contains($stock, 'Awaiting QC') ? 'Awaiting QC' : 'Out of stock' }}</em>@endif</span>
    </span>
</span>
