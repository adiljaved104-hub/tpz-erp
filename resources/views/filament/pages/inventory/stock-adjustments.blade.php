<x-dynamic-component :component="$embedded ? 'workspace-inline-panel' : 'filament-panels::page'">
    <div @class(['stock-adjustments-embedded' => $embedded])>
    <style>
        .stock-adjustments-grid th {
            width: var(--column-width);
            min-width: var(--column-width);
            white-space: normal;
        }

        .stock-adjustments-grid .stock-adjustments-product {
            width: 244px;
            overflow-wrap: anywhere;
        }

        .stock-adjustments-grid .fi-badge,
        .stock-adjustments-grid .fi-badge-label {
            max-width: 100%;
            overflow: visible;
            white-space: normal;
            overflow-wrap: anywhere;
        }

        .stock-adjustments-columns-option input { accent-color: rgb(249 115 22); }
        .stock-adjustments-columns-option { min-height: 2.25rem; }
        /* Phase 5 Owner UAT: compact controls with legible, non-overlapping headers. */
        .stock-adjustments-embedded .stock-adjustments-grid { min-width: 1120px !important; table-layout: fixed !important; }
        .stock-adjustments-embedded .stock-adjustments-grid th {
            width: var(--column-width);
            min-width: 0;
            padding: .4rem .3rem;
            font-size: .68rem;
            line-height: 1.35;
            white-space: normal;
            overflow-wrap: normal;
            word-break: normal;
        }
        .stock-adjustments-embedded .stock-adjustments-grid td {
            padding: .45rem .3rem;
            vertical-align: top;
            overflow-wrap: break-word;
            word-break: normal;
        }
        .stock-adjustments-embedded .stock-adjustments-grid .stock-adjustments-product { width: auto; min-width: 0; overflow-wrap: break-word; }
        .stock-adjustments-embedded .stock-adjustments-grid td.min-w-56 { min-width: 0; }
        .stock-adjustments-embedded .stock-adjustments-grid input,
        .stock-adjustments-embedded .stock-adjustments-grid select,
        .stock-adjustments-embedded .stock-adjustments-grid textarea {
            width: 100%;
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
            padding-inline: .3rem;
            font-size: .73rem;
        }
        .stock-adjustments-embedded .stock-adjustments-grid .fi-badge { font-size: .65rem; padding: .15rem .3rem; }
        @media (max-width: 1150px) { .stock-adjustments-embedded .stock-adjustments-grid { min-width: 1120px !important; } }
    </style>
    @php
        $rows = $this->rows();
        $filters = $this->filterOptions();
        $columnDefinitions = app(\App\Services\Inventory\StockAdjustmentColumnRegistry::class)->columns();
        $mayAdjust = $this->canAdjust();
    @endphp

    <x-filament::section heading="Prepare Stock Adjustments" description="Every visible stock row is ready to review. Changes stay in this grid until Save All. Reserved stock is read-only.">
        @if ($linkedReceiptItemId)
            <div class="mb-4 rounded-lg border border-primary-200 bg-primary-50 px-4 py-3 text-sm text-primary-900 dark:border-primary-500/30 dark:bg-primary-500/10 dark:text-primary-100">GRN item #{{ $linkedReceiptItemId }} is linked to the highlighted stock row. The GRN itself remains unchanged.</div>
        @endif
        <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end">
            <label class="min-w-0 flex-1"><span class="sr-only">Search stock</span><x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass"><x-filament::input wire:model.live.debounce.300ms="search" type="search" placeholder="Search SKU or product" /></x-filament::input.wrapper></label>
            <x-filament::dropdown placement="bottom-start" teleport>
                <x-slot name="trigger"><span class="relative inline-flex"><x-filament::icon-button color="gray" icon="heroicon-m-funnel" label="Filters" tooltip="Filters" /> @if ($this->activeFilterCount() > 0)<x-filament::badge size="sm" class="absolute -end-1 -top-2">{{ $this->activeFilterCount() }}</x-filament::badge>@endif</span></x-slot>
                <div class="w-80 space-y-3 rounded-xl p-4 shadow-xl ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <div class="flex items-center justify-between border-b border-gray-200 pb-3 dark:border-white/10"><h3 class="text-sm font-bold text-gray-950 dark:text-white">Filters</h3><button type="button" class="text-sm font-medium text-danger-600 hover:text-danger-700" wire:click="resetFilters">Reset</button></div>
                    <label class="block text-sm">Brand<x-filament::input.select wire:model="brand"><option value="">All brands</option>@foreach ($filters['brands'] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</x-filament::input.select></label>
                    <label class="block text-sm">Warehouse<x-filament::input.select wire:model="warehouse"><option value="">All warehouses</option>@foreach ($filters['warehouses'] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</x-filament::input.select></label>
                    <label class="block text-sm">Stock Holder<x-filament::input.select wire:model="holder"><option value="">All holders</option>@foreach ($filters['holders'] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</x-filament::input.select></label>
                    <label class="block text-sm">Stock Availability<x-filament::input.select wire:model="stockFilter"><option value="">All stock</option><option value="saleable">Saleable &gt; 0</option><option value="damaged">Damaged &gt; 0</option><option value="reserved">Reserved &gt; 0</option><option value="zero">Zero saleable</option></x-filament::input.select></label>
                    <label class="block text-sm">Sort By<x-filament::input.select wire:model="sortBy"><option value="sku">SKU / Product</option><option value="low_stock">Lowest saleable</option><option value="highest_stock">Highest saleable</option><option value="recent">Recently updated</option></x-filament::input.select></label>
                    <div class="flex justify-end border-t border-gray-200 pt-3 dark:border-white/10"><x-filament::button size="sm" color="warning" wire:click="applyFilters">Apply Filters</x-filament::button></div>
                </div>
            </x-filament::dropdown>
            <x-filament::dropdown placement="bottom-end" teleport>
                <x-slot name="trigger"><span class="inline-flex"><x-filament::icon-button color="gray" icon="heroicon-m-view-columns" label="Columns" tooltip="Columns" /><span class="sr-only">Show / Hide Columns</span></span></x-slot>
                <div class="w-72 rounded-xl p-4 shadow-xl ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"><div class="mb-3 flex items-center justify-between border-b border-gray-200 pb-3 dark:border-white/10"><h3 class="text-sm font-bold text-gray-950 dark:text-white">Columns</h3><button type="button" class="text-sm font-medium text-danger-600 hover:text-danger-700" wire:click="resetColumns">Reset</button></div><div class="space-y-1">
                    @foreach ($columnDefinitions as $key => $label)
                        <x-filament::dropdown.list.item wire:click="toggleColumn('{{ $key }}')" class="stock-adjustments-columns-option">
                            <span class="flex items-center gap-2">
                                <input type="checkbox" tabindex="-1" aria-hidden="true" class="rounded border-gray-300" @checked(in_array($key, $visibleColumns, true)) readonly />
                                <span>{{ $label }}</span>
                            </span>
                        </x-filament::dropdown.list.item>
                    @endforeach
                </div><div class="mt-3 flex justify-end border-t border-gray-200 pt-3 dark:border-white/10"><x-filament::button size="sm" color="warning" wire:click="applyColumns">Apply Columns</x-filament::button></div></div>
            </x-filament::dropdown>
            <label class="w-28"><span class="mb-1 block text-xs font-medium">Rows</span><x-filament::input.select wire:model.live="perPage"><option value="10">10</option><option value="20">20</option><option value="50">50</option></x-filament::input.select></label>
        </div>
        <form wire:submit="saveAll" @if($embedded) wire:confirm="Post all selected stock adjustments? This creates audited inventory movements." @endif class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-xs text-gray-500">Current stock holders reflect existing allocation; changing Adjustment Type does not reassign ownership. Save All posts selected drafts.</p>
                <x-filament::button type="submit" :disabled="! $mayAdjust" wire:loading.attr="disabled" wire:target="saveAll">Save All</x-filament::button>
            </div>
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
                <table class="stock-adjustments-grid w-full divide-y divide-gray-200 text-sm dark:divide-white/10" style="min-width: 1120px; table-layout: fixed;">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-600 dark:bg-white/5 dark:text-gray-300">
                        <tr>
                            <th class="px-2 py-2" style="--column-width: 44px;">Select</th>
                            <th class="px-2 py-2" style="--column-width: 190px;">Product / SKU</th>
                            @if ($this->columnVisible('brand'))<th class="px-2 py-2" style="--column-width: 65px;">Brand</th>@endif
                            @if ($this->columnVisible('warehouse'))<th class="px-2 py-2" style="--column-width: 90px;">Warehouse</th>@endif
                            @if ($this->columnVisible('saleable'))<th class="px-2 py-2" style="--column-width: 62px;">Saleable</th>@endif
                            @if ($this->columnVisible('damaged'))<th class="px-2 py-2" style="--column-width: 62px;">Damaged</th>@endif
                            @if ($this->columnVisible('reserved'))<th class="px-2 py-2" style="--column-width: 62px;">Reserved</th>@endif
                            @if ($this->columnVisible('holder'))<th class="px-2 py-2" style="--column-width: 110px;">Stock Holder</th>@endif
                            <th class="px-2 py-2" style="--column-width: 145px;">Adjustment Type</th>
                            <th class="px-2 py-2" style="--column-width: 65px;">Qty</th>
                            @if ($this->columnVisible('new_purchase'))<th class="px-2 py-2" style="--column-width: 85px;">New Purchase?</th>@endif
                            <th class="px-2 py-2" style="--column-width: 145px;">Reason</th>
                            @if ($this->columnVisible('status'))<th class="px-2 py-2" style="--column-width: 95px;">Status</th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @forelse ($rows as $row)
                            @php
                                $draft = $drafts[$row->id] ?? [];
                                $status = $this->rowStatus($row);
                                $increase = ($draft['type'] ?? null) === 'saleable_increase';
                                $linked = $linkedInventoryId === $row->id;
                            @endphp
                            <tr wire:key="adjust-stock-{{ $row->id }}" class="align-top {{ $linked ? 'bg-primary-50 dark:bg-primary-500/10' : '' }}">
                                <td class="px-2 py-3"><input type="checkbox" wire:model.live="drafts.{{ $row->id }}.selected" @disabled(! $mayAdjust) aria-label="Select {{ $row->product->sku }}" class="rounded border-gray-300" /></td>
                                <td class="px-2 py-3"><div class="stock-adjustments-product"><x-products.operational-display :product="$row->product" /><div class="text-xs text-gray-500">{{ $row->product->sku }}</div>@if ($linked)<div class="text-xs font-semibold text-primary-600">Linked GRN</div>@endif</div></td>
                                @if ($this->columnVisible('brand'))
                                <td class="px-2 py-3">{{ $row->product->brandRelation?->name ?? '—' }}</td>
                                @endif
                                @if ($this->columnVisible('warehouse'))
                                <td class="px-2 py-3">{{ $row->warehouse?->name }}</td>
                                @endif
                                @if ($this->columnVisible('saleable'))
                                <td class="px-2 py-3 font-semibold">{{ $row->available_quantity }}<div class="text-xs font-normal text-gray-500">Available: {{ $row->sellableQuantity() }}</div></td>
                                @endif
                                @if ($this->columnVisible('damaged'))
                                <td class="px-2 py-3">{{ $row->damaged_quantity }}</td>
                                @endif
                                @if ($this->columnVisible('reserved'))
                                <td class="px-2 py-3">{{ $row->reserved_quantity }}</td>
                                @endif
                                @if ($this->columnVisible('holder'))
                                <td class="px-2 py-3 text-xs">
                                    <div class="mb-2 text-xs text-gray-500">Current allocation: @forelse ($row->holder_labels as $holderLabel)<span class="mr-1 inline-block">{{ $holderLabel }}</span>@empty No recorded holder @endforelse</div>
                                    @if ($this->shouldSelectAdjustmentHolder($row, $draft['type'] ?? null))
                                        <label class="mb-1 block text-xs font-medium">{{ $increase ? 'Credit stock to' : 'Adjust stock from' }}</label>
                                        <x-filament::input.wrapper>
                                            <x-filament::input.select wire:model.live="drafts.{{ $row->id }}.allocation_account_id" :disabled="! $mayAdjust">
                                                <option value="">Select holder</option>
                                                @foreach ($this->stockAdjustmentHolderOptions($row, $draft['type'] ?? null) as $accountId => $name)
                                                    <option value="{{ $accountId }}">{{ $name }}</option>
                                                @endforeach
                                            </x-filament::input.select>
                                        </x-filament::input.wrapper>
                                        @if ($this->requiresScopedHolderTarget($row) && $this->stockAdjustmentHolderOptions($row, $draft['type'] ?? null) === [])
                                            <span class="mt-1 block text-danger-600">Holder access must be enabled on this warehouse grant.</span>
                                        @endif
                                    @endif
                                </td>
                                @endif
                                <td class="px-2 py-3"><x-filament::input.wrapper><x-filament::input.select wire:model.live="drafts.{{ $row->id }}.type" :disabled="! $mayAdjust"><option value="">No change</option><option value="saleable_increase">Saleable +</option><option value="saleable_decrease">Saleable −</option><option value="mark_damaged">Move to Damaged</option><option value="restore_damaged">Restore from Damaged</option></x-filament::input.select></x-filament::input.wrapper></td>
                                <td class="px-2 py-3"><x-filament::input.wrapper><x-filament::input type="number" min="1" step="1" wire:model.blur="drafts.{{ $row->id }}.quantity" :disabled="! $mayAdjust" aria-label="Quantity for {{ $row->product->sku }}" /></x-filament::input.wrapper>@error('drafts.'.$row->id.'.quantity')<div class="mt-1 text-xs text-danger-600">{{ $message }}</div>@enderror</td>
                                @if ($this->columnVisible('new_purchase'))
                                <td class="px-2 py-3">@if ($increase)<x-filament::input.wrapper><x-filament::input.select wire:model.live="drafts.{{ $row->id }}.is_new_purchase" :disabled="! $mayAdjust"><option value="">Choose</option><option value="yes">Yes</option><option value="no">No</option></x-filament::input.select></x-filament::input.wrapper>@if (($draft['is_new_purchase'] ?? null) === 'yes' && $this->canQuickPurchase())<a target="_blank" rel="noopener" class="mt-2 block text-xs font-semibold text-primary-600 hover:underline" href="{{ \App\Filament\Pages\Purchasing\QuickStockPurchase::getUrl(['product_id' => $row->product_id, 'warehouse_id' => $row->warehouse_id]) }}">Open Quick Stock Purchase</a>@endif @else<span class="text-gray-500">—</span>@endif</td>
                                @endif
                                <td class="min-w-56 px-2 py-3">@if($embedded)<x-filament::input.wrapper><textarea rows="2" maxlength="2000" wire:model.blur="drafts.{{ $row->id }}.reason" @disabled(! $mayAdjust) aria-label="Reason for {{ $row->product->sku }}" placeholder="Physical count reason" class="block w-full resize-y border-0 bg-transparent px-2 py-1 text-xs text-gray-950 focus:ring-0 dark:text-white"></textarea></x-filament::input.wrapper>@else<x-filament::input.wrapper><x-filament::input type="text" maxlength="2000" wire:model.blur="drafts.{{ $row->id }}.reason" :disabled="! $mayAdjust" placeholder="Physical count reason" /></x-filament::input.wrapper>@endif@if ($increase && ($draft['is_new_purchase'] ?? null) === 'no' && ! $linked && app(\App\Services\Authorization\InventoryAuthorization::class)->allows(auth()->user(), \App\Enums\InventoryPermission::ViewFinancials))<div class="mt-2"><label class="text-xs">Valuation cost if balance is empty (AED)</label><x-filament::input.wrapper><x-filament::input type="text" wire:model.blur="drafts.{{ $row->id }}.valuation_unit_cost" /></x-filament::input.wrapper></div>@endif</td>
                                @if ($this->columnVisible('status'))
                                <td class="px-2 py-3"><x-filament::badge :color="match ($status) { 'Ready', 'Saved' => 'success', 'New Purchase' => 'info', 'No Change' => 'gray', 'Reserved Stock Involved' => 'warning', default => 'danger' }">{{ $status }}</x-filament::badge>@error('drafts.'.$row->id)<div class="mt-1 text-xs text-danger-600">{{ $message }}</div>@enderror</td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $this->visibleColumnCount() }}" class="px-4 py-8 text-center text-gray-500">No stock rows match your Responsibility scope and filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div>{{ $rows->onEachSide(1)->links() }}</div>
            @error('drafts')<div class="text-sm text-danger-600">{{ $message }}</div>@enderror
            <div class="flex justify-end"><x-filament::button type="submit" :disabled="! $mayAdjust" wire:loading.attr="disabled" wire:target="saveAll">Save All</x-filament::button></div>
        </form>
    </x-filament::section>

    <x-filament::section heading="Recent Adjustment History">
        @php($historyOptions = $this->historyFilterOptions())
        <div class="mb-4 grid grid-cols-1 items-end gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <label class="grid gap-1 text-sm">From date<x-filament::input.wrapper><x-filament::input type="date" wire:model.live="historyFrom" /></x-filament::input.wrapper></label>
            <label class="grid gap-1 text-sm">To date<x-filament::input.wrapper><x-filament::input type="date" wire:model.live="historyTo" /></x-filament::input.wrapper></label>
            <label class="grid gap-1 text-sm">Product / SKU<x-filament::input.wrapper><x-filament::input type="search" wire:model.live.debounce.300ms="historyProduct" /></x-filament::input.wrapper></label>
            <label class="grid gap-1 text-sm">Adjustment type<x-filament::input.wrapper><x-filament::input.select wire:model.live="historyType"><option value="">All types</option>@foreach($historyOptions['types'] as $type)<option value="{{ $type }}">{{ str($type)->headline() }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>
            <label class="grid gap-1 text-sm">Performed by<x-filament::input.wrapper><x-filament::input.select wire:model.live="historyEmployee"><option value="">All visible employees</option>@foreach($historyOptions['employees'] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>
            <div><x-filament::button type="button" color="gray" size="sm" wire:click="resetHistoryFilters">Reset History Filters</x-filament::button></div>
        </div>
        <div class="overflow-x-auto"><table class="w-full min-w-[800px] text-sm"><thead><tr class="border-b text-left"><th class="px-2 py-2">Reference</th><th class="px-2 py-2">Product</th><th class="px-2 py-2">Warehouse</th><th class="px-2 py-2">Type</th><th class="px-2 py-2">Qty</th><th class="px-2 py-2">GRN</th><th class="px-2 py-2">By</th><th class="px-2 py-2">When</th></tr></thead><tbody>@forelse ($this->recentHistory() as $adjustment)<tr class="border-b"><td class="px-2 py-2">{{ $adjustment->reference }}</td><td class="px-2 py-2">{{ $adjustment->product?->sku }}</td><td class="px-2 py-2">{{ $adjustment->warehouse?->name }}</td><td class="px-2 py-2">{{ str_replace('_', ' ', $adjustment->type) }}</td><td class="px-2 py-2">{{ abs($adjustment->available_delta) }}</td><td class="px-2 py-2">{{ $adjustment->grn_reference ?? '—' }}</td><td class="px-2 py-2">{{ $adjustment->performedBy?->name }}</td><td class="px-2 py-2">{{ $adjustment->performed_at?->format('d M Y H:i') }}</td></tr>@empty<tr><td colspan="8" class="px-2 py-6 text-center text-gray-500">No stock adjustments yet.</td></tr>@endforelse</tbody></table></div>
    </x-filament::section>
    </div>
</x-dynamic-component>
