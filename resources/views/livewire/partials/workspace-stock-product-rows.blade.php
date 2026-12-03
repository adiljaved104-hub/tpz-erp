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
                    $reservableLocation = $productLocations->first(fn ($place) => $reserveOptions->get($place->id, 0) > 0);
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
                        <button type="button" wire:click="details({{ $row->id }})" class="block w-full whitespace-normal break-words text-left"><x-products.operational-display :product="$row->product" /></button>
                        <small class="text-gray-500">{{ $row->product?->sku }}</small>
                        @if($row->product?->condition)<x-filament::badge color="gray" class="inline-flex">{{ $row->product->condition->label() }}</x-filament::badge>@endif
                        <div class="tpz-stock-location-badges" aria-label="Authorized location quantities">
                            @foreach($productLocations as $place)
                                <button type="button" wire:key="product-location-{{ $place->id }}" wire:click="details({{ $place->id }})" class="tpz-stock-location-badge tpz-stock-location-tone-{{ (int) $place->warehouse_id % 4 }}" title="{{ $place->warehouse?->name }} — authorized quantity{{ $place->authorized_stock_visible !== null && ! $place->authorized_stock_visible ? ' (own stock only)' : '' }}">
                                    {{ $place->warehouse?->name ?? 'Location' }}: <strong>{{ number_format((int) $place->available_quantity) }}</strong>@if($place->authorized_stock_visible !== null && ! $place->authorized_stock_visible)<small> (own)</small>@endif
                                </button>
                            @endforeach
                        </div>
                    </td>
                    <td><button type="button" wire:click="details({{ $row->id }})">{{ number_format($held) }}</button></td>
                    <td><button type="button" wire:click="details({{ $row->id }})" class="tpz-stock-qty tpz-stock-qty--mine" title="Your allocation across the displayed locations">{{ number_format($mine) }}</button></td>
                    <td><button type="button" wire:click="details({{ $reservationLocation->id }}, 'reservations')" class="tpz-stock-qty tpz-stock-qty--reserved">{{ number_format($reserved) }}</button></td>
                    <td><button type="button" wire:click="details({{ $row->id }})" class="tpz-stock-qty tpz-stock-qty--sellable">{{ number_format($held - $reserved) }}</button></td>
                    @if($financial)
                        <td title="Quantity-weighted cost across displayed locations">{{ $knownCosts && $held > 0 ? \App\Support\AedMoney::format(bcdiv($value, (string) $held, 4)) : '—' }}</td>
                        <td title="Authorized on-hand value, including reserved units">{{ $knownCosts ? \App\Support\AedMoney::format($value) : '—' }}</td>
                    @endif
                    @if($costHistory)
                        <td><button type="button" wire:click="purchaseHistory({{ $row->id }})">{{ $latest->get($row->id)?->latest_purchase_cost === null ? 'History' : \App\Support\AedMoney::format($latest->get($row->id)->latest_purchase_cost) }}</button></td>
                    @endif
                    <td>
                        <div x-data class="tpz-stock-action-menu">
                            <button type="button" class="tpz-stock-view" x-ref="trigger" popovertarget="stock-actions-{{ $this->getId() }}-{{ $row->product_id }}" aria-label="Actions for {{ $row->product?->sku }}">Actions <x-filament::icon icon="heroicon-o-ellipsis-vertical" class="size-4"/></button>
                            <div popover="auto" id="stock-actions-{{ $this->getId() }}-{{ $row->product_id }}" x-ref="menu" class="tpz-stock-action-items tpz-stock-floating-menu"
                                x-on:toggle="if ($el.matches(':popover-open')) { const r = $refs.trigger.getBoundingClientRect(); $el.style.left = Math.max(8, Math.min(r.right - $el.offsetWidth, window.innerWidth - $el.offsetWidth - 8)) + 'px'; $el.style.top = (r.bottom + $el.offsetHeight + 8 < window.innerHeight ? r.bottom + 4 : Math.max(8, r.top - $el.offsetHeight - 4)) + 'px'; }"
                                x-on:click="if ($event.target.closest('button, a')) $el.hidePopover()">
                                <button type="button" wire:click="details({{ $row->id }})"><x-filament::icon icon="heroicon-o-eye" class="size-4"/> View product</button>
                                @if($reservableLocation)
                                    <button type="button" wire:click="prepareReserve({{ $reservableLocation->id }})"><x-filament::icon icon="heroicon-o-lock-closed" class="size-4"/> Reserve stock</button>
                                @endif
                                <button type="button" wire:click="details({{ $reservationLocation->id }}, 'reservations')"><x-filament::icon icon="heroicon-o-bookmark" class="size-4"/> View / Release</button>
                                @if($costHistory)<button type="button" wire:click="purchaseHistory({{ $row->id }})"><x-filament::icon icon="heroicon-o-clock" class="size-4"/> Purchase history</button>@endif
                            </div>
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="9">No products match your authorized stock scope and filters. @if(($applied['stock'] ?? 'all') !== 'all') <button type="button" class="tpz-ref-link" wire:click="selectMetric('skus')">Show all stock at this location</button>@endif</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
