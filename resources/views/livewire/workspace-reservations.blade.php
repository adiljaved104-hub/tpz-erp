<section class="tpz-native-list-panel tpz-stock-panel" aria-label="Reservation details">
    <div class="tpz-native-panel-title tpz-reservations-heading">
        <div><h2>{{ $this->salesOnly && $this->includeIndependentSalesHolds ? 'Reservations' : 'Stock Reservations' }}</h2><small>{{ $this->salesOnly && $this->includeIndependentSalesHolds ? 'Manage authorized Sales reservations and independent stock holds.' : 'Manual stock holds, Sales reservations and transfer holds. Employee ownership never changes through Release.' }}</small></div>
        <div class="tpz-reservation-legend" aria-label="Reservation legend"><span>● Active</span><span>○ Released</span><span>✓ Fulfilled</span></div>
    </div>
    @if($reservationCounts)
        <div class="tpz-native-overview-metrics grid gap-3 sm:grid-cols-2 xl:grid-cols-4 mb-3" aria-label="Authorized Sales reservation counts">
            @foreach(['total' => ['Total Reservations', 'blue'], 'active' => ['Active', 'amber'], 'fulfilled' => ['Fulfilled', 'green'], 'released' => ['Released', 'violet']] as $key => [$label, $tone])
                <button type="button" wire:click="selectStatus('{{ $key === 'total' ? '' : $key }}')" class="tpz-native-overview-metric tpz-native-overview-metric--{{ $tone }} text-left">
                    <span class="tpz-native-overview-icon"><x-filament::icon icon="heroicon-o-bookmark" class="size-5" /></span>
                    <span class="tpz-native-overview-label">{{ $label }}</span><strong>{{ number_format($reservationCounts->{$key} ?? 0) }}</strong>
                </button>
            @endforeach
        </div>
    @endif
    <form wire:submit="applyFilters" class="tpz-stock-filters"><label class="min-w-48 flex-1 text-xs">Search<x-filament::input.wrapper><x-filament::input placeholder="Order ID, reservation, SKU or product" wire:model="search" /></x-filament::input.wrapper></label>
        <label class="text-xs">Status<x-filament::input.wrapper><x-filament::input.select wire:model="status"><option value="">All statuses</option><option value="active">Active (Reserved)</option><option value="released">Released</option><option value="fulfilled">Fulfilled</option></x-filament::input.select></x-filament::input.wrapper></label>
        <label class="text-xs">Marketplace<x-filament::input.wrapper><x-filament::input.select wire:model="platform"><option value="">All</option>@foreach($platforms as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>
        <label class="text-xs">Location<x-filament::input.wrapper><x-filament::input.select wire:model="location"><option value="">All locations</option>@foreach($locations as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>
        @if($this->salesOnly && $this->includeIndependentSalesHolds)
            <label class="text-xs">From<x-filament::input.wrapper><x-filament::input type="date" wire:model="dateFrom" /></x-filament::input.wrapper>@error('dateFrom')<span class="text-red-600">{{ $message }}</span>@enderror</label>
            <label class="text-xs">To<x-filament::input.wrapper><x-filament::input type="date" wire:model="dateTo" /></x-filament::input.wrapper>@error('dateTo')<span class="text-red-600">{{ $message }}</span>@enderror</label>
        @endif
        <x-filament::button type="submit" size="sm">Apply Filters</x-filament::button><x-filament::button color="gray" size="sm" wire:click="resetFilters">Clear Filters</x-filament::button>
    </form>
    @if($salesGroups)
        <div class="mb-5">
            <h3 class="mb-2 text-base font-semibold">Sales Reservations</h3>
            <div class="overflow-x-auto">
                <table class="tpz-workspace-table">
                    <thead><tr><th>Reservation / Products</th><th>Warehouse</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                        @forelse($salesGroups as $group)
                            <tr wire:key="sales-reservation-{{ $group->id }}">
                                <td>
                                    <strong>{{ $group->reference }}</strong>
                                    @foreach($group->holds as $hold)
                                        <div>{{ $hold->product->sku }} · {{ $hold->product->name }} × {{ $hold->quantity }}</div>
                                    @endforeach
                                </td>
                                <td>{{ $group->holds->first()?->warehouse?->name }}</td>
                                <td>{{ ucfirst($group->stockStatus()->value) }}@if($group->converted_order_id) · Converted @endif</td>
                                <td>
                                    @if($group->convertedOrder && app(\App\Services\Authorization\OrderAuthorization::class)->allows(auth()->user(), \App\Enums\OrderPermission::View, $group->convertedOrder))
                                        <x-filament::button size="sm" color="gray" wire:click="$dispatch('sales-workspace-linked-order', {id: {{ $group->converted_order_id }}})">Open {{ $group->convertedOrder->reference }}</x-filament::button>
                                    @elseif(!$group->converted_order_id && !$group->released_at)
                                        @if($mayConvertSalesGroup)<x-filament::button size="sm" wire:click="prepareSalesReservation({{ $group->id }}, 'convert')">Convert to Order</x-filament::button>@endif
                                        @if($mayReleaseSalesGroup)<x-filament::button size="sm" color="gray" wire:click="prepareSalesReservation({{ $group->id }}, 'release')">Release</x-filament::button>@endif
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4">No Sales Reservations match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $salesGroups->links() }}
        </div>
        @if($pendingSalesGroup)
            <div role="dialog" aria-modal="true" aria-labelledby="sales-reservation-confirm" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-950/50 p-4" x-data x-trap.noscroll="true" x-on:keydown.escape.window="$wire.cancelSalesReservation()">
                <form wire:submit="confirmSalesReservation" class="w-full max-w-lg rounded-xl bg-white p-5 dark:bg-gray-900">
                    <h3 id="sales-reservation-confirm" class="text-lg font-semibold">{{ $salesReservationAction === 'convert' ? 'Convert to Order' : 'Release Sales Reservation' }}</h3>
                    <p class="my-2">{{ $pendingSalesGroup->reference }} · {{ $salesReservationAction === 'convert' ? 'Create one Sales Order using the existing stock holds.' : 'Release all remaining stock holds back to their original allocations.' }}</p>
                    @if($salesReservationAction === 'release')
                        <label class="block">Reason<textarea wire:model="salesReleaseReason" maxlength="2000" required class="mt-1 block w-full rounded-lg border-gray-300 dark:bg-gray-800"></textarea></label>
                    @endif
                    @foreach($errors->all() as $message)<p class="mt-2 text-sm text-red-600" role="alert">{{ $message }}</p>@endforeach
                    <div class="mt-4 flex gap-2">
                        <x-filament::button type="submit" wire:loading.attr="disabled">{{ $salesReservationAction === 'convert' ? 'Convert to Order' : 'Confirm Release' }}</x-filament::button>
                        <x-filament::button type="button" color="gray" wire:click="cancelSalesReservation">Cancel</x-filament::button>
                    </div>
                </form>
            </div>
        @endif
        <h3 class="mb-2 text-base font-semibold">Other Stock Holds</h3>
    @endif
    <x-workspace-table-controls name="reservations" />
    <div class="overflow-x-auto"><table class="tpz-workspace-table tpz-reservation-table"><thead><tr><th>Reservation / Product</th><th>Source</th><th>Location</th><th>Qty</th><th>Related Order</th><th>Reserved On</th><th>Status</th><th>Actions</th></tr></thead><tbody>
        @forelse($rows as $row)
            <tr wire:key="reservation-{{ $row->id }}">
                @php($linkedOrder = $row->orderItem?->order)
                @php($manualHold = ! $linkedOrder && $manualService->isManual($row))
                @php($canViewOrder = $linkedOrder && app(\App\Services\Authorization\OrderAuthorization::class)->allows(auth()->user(), \App\Enums\OrderPermission::View, $linkedOrder))
                <td>
                    <strong class="block text-blue-800 dark:text-blue-300">{{ $row->reference }}</strong>
                    @if($this->salesOnly && $this->includeIndependentSalesHolds && $row->product_id)<span class="tpz-b74-image-fallback tpz-b74-image-fallback--option float-left mr-2 mt-1" aria-hidden="true"><x-filament::icon icon="heroicon-o-photo" class="size-5" /><img src="{{ route('product-images.show', $row->product_id) }}" alt="" loading="lazy" width="52" height="40" onerror="this.style.display='none'" /></span>@endif
                    <span class="mt-1 block">
                        @if($linkedOrder)
                            <x-products.operational-snapshot :original-title="$row->orderItem->product_name ?: 'Product'" />
                        @elseif($row->product)
                            <x-products.operational-display :product="$row->product" />
                        @endif
                    </span>
                    <small class="block text-gray-500">{{ $row->product?->sku }}</small>
                    @if($row->external_order_number)<small class="block break-words text-gray-500">External Order ID: {{ $row->external_order_number }}</small>@endif
                    @if($manualHold)<small class="block text-gray-500 break-words" title="{{ $row->reason }}">{{ $row->reason }}</small>@endif
                </td>
                <td><span class="{{ $linkedOrder ? 'tpz-reservation-source-sales' : 'tpz-reservation-source-hold' }}">{{ $linkedOrder ? 'Sales Order' : ($manualHold ? 'Manual Stock' : (\App\Models\StockTransferReservation::query()->where('inventory_reservation_id', $row->id)->exists() ? 'Transfer Hold' : 'Unclassified Hold')) }}</span></td>
                <td>{{ $row->warehouse?->name ?? '—' }}</td>
                <td class="font-semibold tabular-nums">{{ number_format((int) $row->quantity) }}</td>
                <td>
                    @if($canViewOrder)
                        @if($this->salesOnly && $this->includeIndependentSalesHolds)
                            <button type="button" class="font-semibold text-blue-700 hover:underline dark:text-blue-300" wire:click="$dispatch('sales-workspace-linked-order', { id: {{ $linkedOrder->id }} })">{{ $linkedOrder->reference }}</button>
                        @else
                            <a class="font-semibold text-blue-700 hover:underline dark:text-blue-300" href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl('view', ['record'=>$linkedOrder]) }}">{{ $linkedOrder->reference }}</a>
                        @endif
                    @elseif($linkedOrder)
                        <span class="text-gray-500">Restricted order</span>
                    @else
                        <span class="text-gray-500">No Sales Order</span>
                    @endif
                </td>
                <td><span class="block whitespace-nowrap">{{ app(\App\Services\UserTimezoneResolver::class)->format($row->reserved_at) }}</span><small class="block text-gray-500">{{ $row->reservedBy?->name ?? '—' }}</small></td>
                <td><span class="tpz-reservation-status">{{ $row->status->value === 'active' ? 'Reserved' : ucfirst($row->status->value) }}</span></td>
                <td>
                @if(\App\Filament\Resources\InventoryReservations\InventoryReservationResource::canView($row))@if($this->salesOnly && $this->includeIndependentSalesHolds)<button type="button" class="tpz-stock-view" wire:click="$dispatch('sales-workspace-reservation-detail', { id: {{ $row->id }} })">View</button>@else<a class="tpz-stock-view" href="{{ \App\Filament\Resources\InventoryReservations\InventoryReservationResource::getUrl('view', ['record'=>$row]) }}">View</a>@endif@endif
                @if($releaseAllowed->get($row->id, false))<button type="button" class="tpz-stock-view tpz-stock-release" wire:click="prepareRelease({{ $row->id }})">Release</button>@endif
                @if($conversion->eligible(auth()->user(), $row))<button type="button" class="tpz-stock-view" wire:click="prepareConvert({{ $row->id }})">Convert to Order</button>@endif
                @if($row->converted_order_id && $canViewOrder)
                    @if($this->salesOnly && $this->includeIndependentSalesHolds)
                        <button type="button" class="tpz-stock-view" wire:click="$dispatch('sales-workspace-linked-order', { id: {{ $linkedOrder->id }} })">Open Sales Order</button>
                    @else
                        <a class="tpz-stock-view" href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl('view', ['record'=>$linkedOrder]) }}">Open Sales Order</a>
                    @endif
                @endif
            </td></tr>
        @empty<tr><td colspan="8" class="py-6 text-center text-gray-500">No reservations in your authorized scope.</td></tr>@endforelse
    </tbody></table></div><div class="p-3">{{ $rows->links() }}</div>
    @if($convertPending)
        <div role="dialog" aria-modal="true" aria-label="Convert reservation to Sales Order" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" x-data x-trap.noscroll="true" x-on:keydown.escape.window="$wire.cancelConvert()">
            <form wire:submit="confirmConvert" class="tpz-operational-form-dialog rounded-xl bg-white p-4 text-gray-950 shadow-xl dark:bg-gray-900 dark:text-white">
                <h2 class="tpz-dialog-header text-lg font-bold">Convert {{ $convertPending->reference }} to Order</h2>
                <div class="tpz-dialog-body">
                <p class="my-3 text-sm">{{ $convertPending->product?->name }} · {{ $convertPending->quantity }} units · {{ $convertPending->warehouse?->name }}. Adopt the existing hold without another reservation, movement or allocation transfer.</p>
                <label class="block text-sm">External / Marketplace Order ID<x-filament::input.wrapper><x-filament::input wire:model="convertExternalId" maxlength="255"/></x-filament::input.wrapper></label>
                @if(app(\App\Services\Invoices\MarketplaceInvoiceMetadata::class)->enabled($convertPending->marketplace_platform_id))
                    <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-3">
                        <label class="text-sm">Customer Name (optional)<x-filament::input.wrapper><x-filament::input wire:model="convertInvoiceName" maxlength="255" /></x-filament::input.wrapper></label>
                        <label class="text-sm">Customer Address (optional)<x-filament::input.wrapper><x-filament::input wire:model="convertInvoiceAddress" maxlength="2000" /></x-filament::input.wrapper></label>
                        <label class="text-sm">Product Title for Tax Invoice<x-filament::input.wrapper><x-filament::input wire:model="convertInvoiceTitle" maxlength="2000" /></x-filament::input.wrapper></label>
                    </div>
                    <p class="mt-1 text-xs text-gray-500">Complete invoice details are optional. Only successful shipment can trigger the configured Invoice workflow. Conversion alone does not issue an Invoice.</p>
                @endif
                @if($convertPending->selling_price === null)<label class="mt-3 block text-sm">Selling price per unit (AED)<x-filament::input.wrapper><x-filament::input wire:model="convertSellingPrice" inputmode="decimal" required/></x-filament::input.wrapper></label>@endif
                @if($conversion->eligibleForShipment(auth()->user(), $convertPending))
                    <label class="mt-4 flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-100"><input type="checkbox" wire:model="confirmShipment" class="mt-1"/><span>I confirm that Mark Shipped will immediately deduct {{ $convertPending->quantity }} physical units through the existing fulfillment workflow. Mandatory QC still applies. To retain stock or complete QC first, choose Convert to Order only.</span></label>
                @endif
                @foreach(['reservation','selling_price','external_order_number','marketplace_platform_id','warehouse_id','items.0.product_id','qc','confirmShipment'] as $field)@error($field)<p class="text-sm text-red-600">{{ $message }}</p>@enderror @endforeach
                </div>
                <div class="tpz-dialog-footer flex flex-wrap gap-3"><x-filament::button type="submit" wire:loading.attr="disabled">Convert to Order</x-filament::button>@if($conversion->eligibleForShipment(auth()->user(), $convertPending))<x-filament::button color="warning" icon="heroicon-o-truck" type="button" wire:click="confirmConvertAndShip" wire:loading.attr="disabled">Convert to Order &amp; Mark Shipped</x-filament::button>@endif<x-filament::button color="gray" type="button" wire:click="cancelConvert">Cancel</x-filament::button></div>
            </form>
        </div>
    @endif
    @if($pending)
        <div role="dialog" aria-modal="true" aria-label="Confirm reservation release" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" x-data x-trap.noscroll="true" x-on:keydown.escape.window="$wire.cancelRelease()"><div class="w-full max-w-2xl rounded-xl bg-white p-6 text-gray-950 shadow-xl dark:bg-gray-900 dark:text-white">
            @if($pending->orderItem?->order)
                <h2 class="text-lg font-bold">Release reservations for {{ $pending->orderItem->order->reference }}</h2>
                <p class="my-3 text-sm">All active base-product and upgrade reservations below will be released atomically. The order returns to Draft and requires reservation again. Physical stock and employee ownership do not change.</p>
                @foreach($bundle as $line)<p class="text-sm">{{ $line->product?->sku }} — {{ $line->warehouse?->name }} — {{ $line->quantity }} units</p>@endforeach
            @else
                <h2 class="text-lg font-bold">Release temporary stock</h2>
                <p class="my-3 text-sm">Release this manual reservation and return its quantity to available stock. No Sales Order, physical stock or employee ownership changes.</p>
                <p class="text-sm font-semibold">{{ $pending->reference }} · {{ $pending->product?->sku }} · {{ $pending->warehouse?->name }} · {{ $pending->quantity }} units</p>
            @endif
            <label class="mt-3 block">Required reason<textarea class="w-full rounded-lg border border-gray-300 bg-transparent p-2" wire:model="reason"></textarea></label>@error('reason')<p class="text-red-600">{{ $message }}</p>@enderror
            <div class="mt-4 flex gap-3"><x-filament::button color="warning" wire:click="confirmRelease" wire:loading.attr="disabled">{{ $pending->orderItem?->order ? 'Confirm full order release' : 'Confirm stock release' }}</x-filament::button><x-filament::button color="gray" wire:click="cancelRelease">Cancel</x-filament::button></div>
        </div></div>
    @endif
</section>
