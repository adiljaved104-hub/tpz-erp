@props(['product' => null, 'display' => null])
@php($display ??= $product ? app(\App\Services\Products\OperationalProductDisplay::class)->format($product) : null)
@if($display)
    <span class="tpz-product-display" title="{{ $display['original'] }}">
        <strong class="tpz-product-display-heading">{{ $display['heading'] }}</strong>
        @if($display['specifications'] !== '')<span>{{ $display['specifications'] }}</span>@endif
        @if($display['details'] !== '')<span>{{ $display['details'] }}</span>@endif
        @if($display['identifiers'] !== '')<small>{{ $display['identifiers'] }}</small>@endif
    </span>
@endif
