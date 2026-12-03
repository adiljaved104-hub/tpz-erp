@props(['items'])
<span class="block space-y-2">
    @foreach($items->take(2) as $item)
        <x-products.operational-display :product="$item->product" />
    @endforeach
    @if($items->count() > 2)<small class="block text-gray-500">+{{ $items->count() - 2 }} more lines</small>@endif
</span>
