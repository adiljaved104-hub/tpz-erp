<div class="overflow-x-auto">
    <table class="tpz-workspace-table tpz-stock-table tpz-stock-product-table">
        <thead>
            <tr>
                <th class="tpz-stock-product">Product / SKU / Locations</th>
                <th>Authorized Stock</th><th>My Stock</th><th>Reserved</th><th>Sellable</th>
                @if($financial)<th>Avg. Cost</th><th>Inventory Value</th>@endif
                @if($costHistory)<th>Latest Cost</th>@endif
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $productLocations)
                @php
                    $row = $productLocations->first();
                    $held = $productLocations->sum(fn ($place) => (int) $place->available_quantity);
                    $mine = $productLocations->sum(fn ($place) => (int) $own->get($place->id)?->allocated_quantity);
                    $reserved = $productLocations->sum(fn ($place) => (int) $place->reserved_quantity);
                    $reservationLocation = $productLocations->first(fn ($place) => (int) $place->reserved_quantity > 0) ?? $row;
                    $value = '0';
                    $knownCosts = true;
                    if ($financial) {
                        foreach ($productLocations as $place) {
                            if ((int) $place->available_quantity === 0) {
                                continue;
                            }
                            $cost = $averageCosts->get($place->id);
                            if ($cost === null) {
                                $knownCosts = false;
                                break;
                            }
                            $value = bcadd($value, bcmul((string) $cost, (string) $place->available_quantity, 4), 4);
                        }
                    }
                @endphp
                <tr wire:key="stock-product-{{ $row->product_id }}">
                    <td>
                        <button type="button" wire:click="details({{ $row->id }})" class="block w-full whitespace-normal break-words text-left font-semibold">{{ $row->product?->name }}</button>
                        <small class="text-gray-500">{{ $row->product?->sku }}</small>
                        <div class="tpz-stock-location-badges" aria-label="Authorized location quantities">
                            @foreach($productLocations as $place)
                                <button type="button" wire:key="product-location-{{ $place->id }}" wire:click="details({{ $place->id }})" class="tpz-stock-location-badge" title="{{ $place->warehouse?->name }} — authorized quantity{{ $place->authorized_stock_visible !== null && ! $place->authorized_stock_visible ? ' (own stock only)' : '' }}">
                                    {{ $place->warehouse?->name ?? 'Location' }}: <strong>{{ number_format((int) $place->available_quantity) }}</strong>@if($place->authorized_stock_visible !== null && ! $place->authorized_stock_visible)<small> (own)</small>@endif
                                </button>
                            @endforeach
                        </div>
                    </td>
                    <td><button type="button" wire:click="details({{ $row->id }})">{{ number_format($held) }}</button></td>
                    <td><button type="button" wire:click="details({{ $row->id }})" title="Your allocation across the displayed locations">{{ number_format($mine) }}</button></td>
                    <td><button type="button" wire:click="details({{ $reservationLocation->id }}, 'reservations')">{{ number_format($reserved) }}</button></td>
                    <td><button type="button" wire:click="details({{ $row->id }})">{{ number_format($held - $reserved) }}</button></td>
                    @if($financial)
                        <td title="Quantity-weighted cost across displayed locations">{{ $knownCosts && $held > 0 ? \App\Support\AedMoney::format(bcdiv($value, (string) $held, 4)) : '—' }}</td>
                        <td title="Authorized on-hand value, including reserved units">{{ $knownCosts ? \App\Support\AedMoney::format($value) : '—' }}</td>
                    @endif
                    @if($costHistory)
                        <td><button type="button" wire:click="purchaseHistory({{ $row->id }})">{{ $latest->get($row->id)?->latest_purchase_cost === null ? 'History' : \App\Support\AedMoney::format($latest->get($row->id)->latest_purchase_cost) }}</button></td>
                    @endif
                    <td>
                        <details class="tpz-stock-action-menu">
                            <summary class="tpz-stock-view" aria-label="Actions for {{ $row->product?->sku }}">Actions ⋮</summary>
                            <div class="tpz-stock-action-items">
                                <button type="button" wire:click="details({{ $row->id }})">View product</button>
                                @if(\App\Filament\Resources\Orders\OrderResource::canCreate() && $productLocations->contains(fn ($place) => (int) $place->available_quantity > (int) $place->reserved_quantity))
                                    <a href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl('create') }}" title="Select product and warehouse in Sales Order and use Save &amp; Reserve">Reserve stock</a>
                                @endif
                                <button type="button" wire:click="details({{ $reservationLocation->id }}, 'reservations')">View reservations</button>
                                @if($costHistory)<button type="button" wire:click="purchaseHistory({{ $row->id }})">Purchase history</button>@endif
                            </div>
                        </details>
                    </td>
                </tr>
            @empty
                <tr><td colspan="9">No products match your authorized stock scope and filters.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
