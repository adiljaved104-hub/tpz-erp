<div class="tpz-b74-holdings-detail">
    <div class="tpz-b74-holdings-filters">
        <label>Search products<x-filament::input.wrapper><x-filament::input wire:model.live.debounce.350ms="search" placeholder="SKU, title, model or manufacturer identifier" /></x-filament::input.wrapper></label>
        <label>Stock<x-filament::input.wrapper><x-filament::input.select wire:model.live="stock"><option value="all">All holdings</option><option value="available">Available stock</option><option value="reserved">Reserved stock</option></x-filament::input.select></x-filament::input.wrapper></label>
    </div>
    <p class="tpz-b74-note">Main Warehouse allocations are included in physical stock. Shared-product visibility does not grant permission to consume or move another employee’s stock.</p>
    <div class="tpz-b74-table-scroll"><table class="tpz-workspace-table">
        <thead><tr><th>Employee</th><th>Product</th><th>Location</th><th>Allocated</th><th>Reserved</th><th>Available</th></tr></thead>
        <tbody>@forelse($holdings as $balance)<tr wire:key="holding-{{ $balance->id }}">
            <td>{{ $balance->account?->employee?->name }}</td>
            <td><div class="tpz-b74-product"><span class="tpz-b74-image-fallback tpz-b74-holding-image" aria-label="Product image"><x-filament::icon icon="heroicon-o-photo" class="size-6" /><img src="{{ route('product-images.show', $balance->inventory->product_id) }}" alt="" width="96" height="72" loading="lazy" onerror="this.style.display='none'" /></span><div><strong>{{ $balance->inventory->product?->sku }}</strong><x-products.operational-display :product="$balance->inventory->product" /></div></div></td>
            <td>{{ $balance->inventory->warehouse?->name }}</td><td>{{ $balance->allocated_quantity }}</td><td>{{ $balance->reserved_quantity }}</td><td>{{ $balance->availableQuantity() }}</td>
        </tr>@empty<tr><td colspan="6">No holdings within your authorized scope.</td></tr>@endforelse</tbody>
    </table></div>{{ $holdings->links() }}
</div>
