@props(['product'])
@if($product)
    @php($display = app(\App\Services\Products\OperationalProductDisplay::class)->format($product))
    <span class="tpz-product-display" title="{{ $display['original'] }}">
        <strong class="tpz-product-display-heading">{{ $display['heading'] }}</strong>
        @if($display['specifications'] !== '')<span>{{ $display['specifications'] }}</span>@endif
        @if($display['details'] !== '')<span>{{ $display['details'] }}</span>@endif
        @if($display['identifiers'] !== '')<small>{{ $display['identifiers'] }}</small>@endif
    </span>
@endif
