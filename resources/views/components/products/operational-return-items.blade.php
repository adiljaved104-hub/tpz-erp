@props(['items'])
<span class="block space-y-2">
    @foreach($items->take(2) as $item)
        <x-products.operational-snapshot :original-title="$item->product_name_snapshot ?: 'Product'" />
    @endforeach
    @if($items->count() > 2)<small class="block text-gray-500">+{{ $items->count() - 2 }} more in Quick View</small>@endif
</span>
