<x-filament-panels::page>
@once
<style>
.tpz-reference-sales .tpz-reference-sales-panels { align-items: start; }
.tpz-reference-sales .tpz-reference-sales-panels > .tpz-native-list-panel { min-height: 0; height: auto; }
.tpz-reference-sales .tpz-reference-records-panel { min-height: 0; }
.tpz-sales-kpi-trend { display:flex; align-items:center; justify-content:space-between; gap:.4rem; grid-column:1 / -1; min-width:0; }
.tpz-sales-kpi-trend .tpz-kpi-sparkline { width:4rem; height:1.6rem; flex:none; color:#258be8; }
.tpz-sales-record-dialog { width: min(100%, 80rem); max-width: 80rem; }
.tpz-sales-record-dialog .tpz-workspace-record-page { width: 100%; min-width: 0; }
.tpz-sales-record-dialog .tpz-workspace-record-page .fi-page { max-width: none; width: 100%; }
.tpz-sales-record-dialog .tpz-workspace-record-page .fi-main { max-width: none; width: 100%; }

/* Tax Invoice popup only. Keep the Classic form and other workspace modals untouched. */
.tpz-tax-invoice-modal .fi-modal-header { padding-block: .8rem; }
.tpz-tax-invoice-modal .fi-modal-content { padding-block: .65rem; }
.tpz-tax-invoice-modal .tpz-invoice-layout {
    align-items: stretch !important;
    gap: .85rem 1rem;
}
.tpz-tax-invoice-modal .tpz-invoice-card {
    height: 100% !important;
    min-height: 0;
    border: 1px solid rgba(16, 91, 166, .15);
    border-radius: .8rem;
    background: var(--fi-bg, #fff);
    box-shadow: 0 2px 10px rgba(13, 42, 75, .055);
}
.tpz-tax-invoice-modal .tpz-invoice-card .fi-sc-section-header {
    padding: .8rem 1rem;
    border-bottom: 1px solid rgba(16, 91, 166, .10);
    background: linear-gradient(110deg, rgba(13, 110, 205, .095), rgba(58, 144, 245, .025));
}
.tpz-tax-invoice-modal .tpz-invoice-card .fi-sc-section-header-icon {
    color: #0872d4;
    background: rgba(45, 143, 242, .12);
    border-radius: .55rem;
    padding: .4rem;
}
.tpz-tax-invoice-modal .tpz-invoice-card .fi-sc-section-header-heading {
    color: #10395b;
    font-size: .95rem;
    font-weight: 700;
}
.tpz-tax-invoice-modal .tpz-invoice-card .fi-sc-section-content {
    padding: .85rem 1rem;
}
.tpz-tax-invoice-modal .tpz-invoice-card .fi-sc-section-content-ctn,
.tpz-tax-invoice-modal .tpz-invoice-card .fi-sc-section-content {
    flex: 1 1 auto;
}
.tpz-tax-invoice-modal .tpz-invoice-card .fi-sc {
    row-gap: .75rem;
}
.tpz-tax-invoice-modal .tpz-invoice-card .fi-fo-field-wrp {
    gap: .2rem;
}
.tpz-tax-invoice-modal .tpz-invoice-card .fi-fo-field-wrp-hint {
    font-size: .7rem;
}
.tpz-tax-invoice-modal .tpz-invoice-card textarea { min-height: 2.75rem; }
.tpz-tax-invoice-modal .tpz-invoice-card--bottom .fi-sc-repeater-item {
    padding: .65rem;
}
.tpz-tax-invoice-modal .fi-modal-footer {
    justify-content: flex-start;
    border-top: 1px solid rgba(16, 91, 166, .10);
}
.tpz-tax-invoice-modal .fi-modal-footer .fi-btn { min-height: 2.25rem; }
@media (max-width: 1100px) {
    .tpz-tax-invoice-modal .tpz-invoice-layout { gap: .75rem; }
}
.dark .tpz-tax-invoice-modal .tpz-invoice-card {
    background: #111827;
    border-color: rgba(147,197,253,.25);
}
.dark .tpz-tax-invoice-modal .tpz-invoice-card .fi-sc-section-header {
    background: rgba(37,99,235,.14);
}
.dark .tpz-tax-invoice-modal .tpz-invoice-card .fi-sc-section-header-heading {
    color: #dbeafe;
}
/* Apply the same compact TPZ form language to Sales Order and Web Sale only. */
.tpz-sales-entry-modal .fi-modal-header { padding-block: .8rem; }
.tpz-sales-entry-modal .fi-modal-content { padding-block: .7rem; }
.tpz-sales-entry-modal .fi-sc-section {
    border: 1px solid rgba(16, 91, 166, .16);
    border-radius: .8rem;
    overflow: visible;
    box-shadow: 0 2px 10px rgba(13, 42, 75, .04);
}
.tpz-sales-entry-modal .fi-sc-section-header {
    padding: .8rem 1rem;
    border-bottom: 1px solid rgba(16, 91, 166, .1);
    background: linear-gradient(110deg, rgba(13, 110, 205, .095), rgba(58, 144, 245, .025));
}
.tpz-sales-entry-modal .fi-sc-section-header-heading { color: #10395b; font-size: .95rem; font-weight: 700; }
.tpz-sales-entry-modal .fi-sc-section-header-icon { color: #0872d4; }
.tpz-sales-entry-modal .fi-sc-section-content { padding: .8rem 1rem; }
.tpz-sales-entry-modal .fi-sc-section-content .fi-sc { row-gap: .8rem; }
.tpz-sales-entry-modal .fi-modal-footer { border-top: 1px solid rgba(16, 91, 166, .1); }
.dark .tpz-sales-entry-modal .fi-sc-section { border-color: rgba(147,197,253,.22); }
.dark .tpz-sales-entry-modal .fi-sc-section-header { background: rgba(37,99,235,.14); }
.dark .tpz-sales-entry-modal .fi-sc-section-header-heading { color: #dbeafe; }
</style>
@endonce


    <div class="tpz-workspace tpz-reference-sales {{ $activeTab === 'overview' ? 'tpz-b74-overview-sales' : '' }}" x-data="{}" x-on:tpz-tax-invoice-reopen.window="setTimeout(() => $wire.mountAction('createWorkspaceTaxInvoice'), 250)">
        <header class="tpz-workspace-header tpz-workspace-header--plain flex flex-wrap items-start justify-between gap-4">
            <div>
                <nav class="tpz-native-breadcrumb" aria-label="Breadcrumb"><span>Sales</span><span aria-hidden="true">/</span><span aria-current="page">Sales Workspace</span></nav>
                <h1 class="tpz-workspace-title tpz-b74-icon-heading">@if($activeTab === 'overview')<x-filament::icon icon="heroicon-o-shopping-cart" class="size-7" />@endif Sales Workspace</h1>
                <p class="tpz-workspace-subtitle">Orders, Web Sales and quotation work within your authorized scope.</p>
            </div>
            <div class="tpz-workspace-context-actions flex flex-wrap gap-2" aria-label="Actions for selected sales section">
                @if($activeTab === 'extra' && $activeExtraModule !== null && ($extraModules[$activeExtraModule]['url'] ?? '') === \App\Filament\Resources\TaxInvoices\TaxInvoiceResource::getUrl() && \App\Filament\Resources\TaxInvoices\TaxInvoiceResource::canCreate())
                    <x-filament::button type="button" wire:click="mountAction('createWorkspaceTaxInvoice')" :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-plus')">Create Tax Invoice</x-filament::button>
                @elseif($activeTab === 'extra' && $activeExtraModule !== null && isset($extraModules[$activeExtraModule]))
                    <x-filament::button tag="a" :href="$extraModules[$activeExtraModule]['url']" :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-arrow-up-right')">
                        Open {{ $extraModules[$activeExtraModule]['label'] }}
                    </x-filament::button>
                @elseif($activeTab === 'overview')
                    @if(isset($links['createOrder']))
                        <x-filament::button type="button" wire:click="mountAction('createSalesOrder')" :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-plus')">Create Sales Order</x-filament::button>
                    @endif
                    @if($canReserveStock)
                        <x-filament::button type="button" color="gray" x-on:click="$dispatch('tpz-open-reservation-picker')" icon="heroicon-o-bookmark">Create Reservation</x-filament::button>
                    @elseif($canViewReservations)
                        <x-filament::button type="button" color="gray" wire:click="setTab('reservations')" icon="heroicon-o-bookmark">Reservations</x-filament::button>
                    @endif
                    @if(\App\Filament\Resources\TaxInvoices\TaxInvoiceResource::canCreate())
                        <x-filament::button type="button" color="gray" wire:click="mountAction('createWorkspaceTaxInvoice')" icon="heroicon-o-document-text">Create Invoice</x-filament::button>
                    @endif
                    @if(isset($links['dashboard']))
                        <details class="tpz-reference-actions-menu">
                            <summary>More Actions <span aria-hidden="true">⌄</span></summary>
                            <div class="tpz-reference-actions-options">
                                <a href="{{ $links['dashboard'] }}">Web Sales Dashboard</a>
                            </div>
                        </details>
                    @endif
                @elseif($activeTab === 'orders')
                    @if(isset($links['createOrder']))
                        <x-filament::button type="button" wire:click="mountAction('createSalesOrder')" :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-plus')">Create Sales Order</x-filament::button>
                    @endif
                @elseif($activeTab === 'webSales')
                    @if(isset($links['createWebSale']))
                        <x-filament::button type="button" wire:click="mountAction('createWorkspaceWebSale')" :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-plus')">Create Web Sale</x-filament::button>
                    @endif
                    @if(isset($links['dashboard']))
                        <x-filament::button tag="a" color="gray" :href="$links['dashboard']" :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-chart-bar')">Web Sales Dashboard</x-filament::button>
                    @endif
                @elseif($activeTab === 'quotations')
                    @if(isset($links['createQuotation']))
                        <x-filament::button type="button" wire:click="mountAction('createWorkspaceQuotation')" :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-plus')">Create Quotation / Proforma</x-filament::button>
                    @endif
                @endif
            </div>
        </header>

        <nav class="tpz-workspace-tabs" aria-label="Sales workspace sections" tabindex="0" title="Scroll horizontally or use the left/right arrow keys to see more modules" x-on:keydown.arrow-right.stop="$el.scrollBy({left: 190, behavior: 'smooth'})" x-on:keydown.arrow-left.stop="$el.scrollBy({left: -190, behavior: 'smooth'})">
            <button type="button" class="tpz-workspace-tab {{ $activeTab === 'overview' ? 'is-active' : '' }}" aria-selected="{{ $activeTab === 'overview' ? 'true' : 'false' }}" wire:click="setTab('overview')"><x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-squares-2x2')" class="tpz-native-tab-icon size-4" /> Overview</button>
            @foreach (['orders' => 'Sales Orders', 'webSales' => 'Web Sales', 'quotations' => 'Quotations'] as $key => $label)
                @if(isset($links[$key]))
                    <button type="button" class="tpz-workspace-tab {{ $activeTab === $key ? 'is-active' : '' }}" aria-selected="{{ $activeTab === $key ? 'true' : 'false' }}" wire:click="setTab('{{ $key }}')"><x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve((['orders' => 'heroicon-o-shopping-bag', 'webSales' => 'heroicon-o-globe-alt', 'quotations' => 'heroicon-o-document-text'][$key] ?? 'heroicon-o-document-text'))" class="tpz-native-tab-icon size-4" /> <span class="tpz-native-tab-copy"><span>{{ $label }}</span>@if(isset($salesCounts[$key]))<strong class="tpz-native-tab-count">{{ number_format($salesCounts[$key]) }}</strong>@endif</span></button>
                @endif
            @endforeach
            @if($canViewReservations)<button type="button" class="tpz-workspace-tab {{ $activeTab === 'reservations' ? 'is-active' : '' }}" wire:click="setTab('reservations')"><x-filament::icon icon="heroicon-o-bookmark" class="tpz-native-tab-icon size-4" /> Reservations</button>@endif
            @foreach($extraModules as $index => $module)
                <button type="button" wire:key="extra-module-tab-{{ $index }}"
                    class="tpz-workspace-tab {{ $activeTab === 'extra' && $activeExtraModule === $index ? 'is-active' : '' }}"
                    aria-selected="{{ $activeTab === 'extra' && $activeExtraModule === $index ? 'true' : 'false' }}"
                    wire:click="selectExtraModule({{ $index }})"><x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve($module['icon'])" class="tpz-native-tab-icon size-4" /> {{ $module['label'] }}</button>
            @endforeach
        </nav>

        @if($activeTab === 'overview')
            <section class="tpz-unified-overview-panel">
                <div class="tpz-unified-section-title">
                    <h2>Operational Overview</h2>
                    <div class="tpz-b74-period-controls" aria-label="Sales overview date range">
                        @foreach(['today' => 'Today', 'week' => 'Week', 'month' => 'Month', 'all' => 'All'] as $period => $label)
                            <x-filament::button size="sm" color="gray" type="button" wire:click="setOverviewPeriod('{{ $period }}')">{{ $label }}</x-filament::button>
                        @endforeach
                        <label>From <input type="date" wire:model.live="from" aria-label="Sales overview from date" /></label>
                        <label>To <input type="date" wire:model.live="to" aria-label="Sales overview to date" /></label>
                    </div>
                </div>
                <div class="tpz-native-overview-metrics tpz-native-overview-metrics--primary">
                    @php
                        $salesMetrics = [
                        ['key' => 'orders', 'label' => 'Sales Orders', 'icon' => 'heroicon-o-shopping-bag', 'tone' => 'blue', 'url' => $links['orders'] ?? null],
                        ['key' => 'webSales', 'label' => 'Web Sales', 'icon' => 'heroicon-o-globe-alt', 'tone' => 'green', 'url' => $links['webSales'] ?? null],
                        ['key' => 'reservations', 'label' => 'Active Sales Reservations', 'icon' => 'heroicon-o-bookmark', 'tone' => 'violet', 'url' => null],
                        ['key' => 'quotations', 'label' => 'Quotations', 'icon' => 'heroicon-o-document-text', 'tone' => 'amber', 'url' => $links['quotations'] ?? null],
                        ['key' => 'taxInvoices', 'label' => 'Tax Invoices', 'icon' => 'heroicon-o-receipt-percent', 'tone' => 'violet', 'url' => \App\Filament\Resources\TaxInvoices\TaxInvoiceResource::canViewAny() ? \App\Filament\Pages\SalesWorkspace::getUrl(['module' => 'tax-invoices']) : null],
                        ];
                    @endphp
                    @foreach($salesMetrics as $metric)
                        @if($metric['key'] === 'reservations' && isset($salesCounts['reservations']))
                            <button type="button" wire:click="setTab('reservations')" class="tpz-native-overview-metric tpz-native-overview-metric--violet text-left" title="Current active Sales reservation records; not limited by order date">
                                <span class="tpz-native-overview-icon"><x-filament::icon icon="heroicon-o-bookmark" class="size-5" /></span>
                                <span class="tpz-native-overview-label">Active Sales Reservations</span>
                                <strong>{{ number_format($salesCounts['reservations']) }}</strong>
                            </button>
                        @elseif(isset($salesCounts[$metric['key']]) && $metric['url'])
                            <a href="{{ $metric['url'] }}" class="tpz-native-overview-metric tpz-native-overview-metric--{{ $metric['tone'] }}">
                                <span class="tpz-native-overview-icon"><x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve($metric['icon'])" class="size-5" /></span>
                                <span class="tpz-native-overview-label">{{ $metric['label'] }}</span>
                                <strong>{{ number_format($salesCounts[$metric['key']]) }}</strong>
                                @if(isset($salesTrends[$metric['key']]))<span class="tpz-sales-kpi-trend"><small class="text-xs text-gray-600 dark:text-gray-300">{{ $salesTrends[$metric['key']] }} vs previous period</small><x-dashboard.sparkline :values="$salesTrendSeries[$metric['key']]['series']" :label="$salesTrendSeries[$metric['key']]['seriesLabel']" /></span>@endif
                            </a>
                        @endif
                    @endforeach
                    @if($overviewSalesValue !== null)
                        <button type="button" wire:click="setTab('{{ isset($links['orders']) ? 'orders' : 'webSales' }}')" class="tpz-native-overview-metric tpz-native-overview-metric--blue text-left" title="View Sales records; value includes fulfilled standard Sales Orders and Web Sales only, filtered by order date">
                            <span class="tpz-native-overview-icon"><x-filament::icon icon="heroicon-o-currency-dollar" class="size-5" /></span>
                            <span class="tpz-native-overview-label">Fulfilled Sales Value</span>
                            <strong>AED {{ number_format((float) $overviewSalesValue, 2) }}</strong>
                            @if(isset($salesTrends['value']))<small class="text-xs text-gray-600 dark:text-gray-300">{{ $salesTrends['value'] }} vs previous period</small>@endif
                        </button>
                    @endif
                </div>
                @unless($overviewDatesValid)<p class="text-sm text-danger-600">Enter a valid date range.</p>@endunless
                <p class="text-xs text-gray-500 dark:text-gray-400">Date range applies to sales, quotations and invoice dates. Trends compare the immediately preceding period of equal length. Active reservations are a current stock snapshot.</p>
            </section>
        @endif

        @if($activeTab === 'overview')
            <div class="tpz-native-overview-columns tpz-reference-sales-panels">
                    <section class="tpz-native-list-panel" aria-label="Sales Needs Attention" x-data="{ expanded: true }">
                            <div class="tpz-native-panel-title">
                                <span class="tpz-reference-target-icon" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none" width="30" height="30"><circle cx="14" cy="17" r="11" stroke="currentColor" stroke-width="2.3"/><circle cx="14" cy="17" r="6" stroke="currentColor" stroke-width="2.2"/><circle cx="14" cy="17" r="1.7" fill="currentColor"/><path d="M14 17 24 7M22 4v6h6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                                <div class="tpz-reference-panel-heading"><h2>Needs Attention</h2><small>Priority operational items in your authorized scope.</small></div>
                                <button type="button" class="tpz-reference-collapse" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded.toString()" aria-label="Toggle Needs Attention" aria-controls="tpz-needs-attention-items"><svg viewBox="0 0 20 20" fill="none" width="19" height="19" x-bind:class="expanded ? '' : 'is-collapsed'"><path d="m4 7 6 6 6-6" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                                <span class="tpz-reference-panel-note">Authorized operational items</span>
                            </div>
                            <div class="tpz-reference-attention-grid" id="tpz-needs-attention-items" x-show="expanded">
                                @foreach($salesAttention as $alert)
                                    <a class="tpz-reference-attention-row tpz-reference-attention-row--{{ \App\Support\WorkspaceVisuals::alertTone($alert['label']) }}" href="{{ $alert['url'] }}">
                                        <span class="tpz-native-overview-icon"><x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve(\App\Support\WorkspaceVisuals::alertIcon($alert['label']))" class="size-4" /></span>
                                        <span class="tpz-reference-alert-label" title="{{ $alert['label'] }}">{{ $alert['label'] }}</span>
                                        <strong>{{ number_format($alert['count']) }}</strong>
                                        <small>View</small>
                                    </a>
                                @endforeach
                                @if($salesAttention->isEmpty())
                                    <p class="tpz-native-no-preview">No sales-related alerts in your authorized scope.</p>
                                @endif
                            </div>
                        </section>
                        <section class="tpz-native-list-panel" aria-label="Recent Sales Activity">
                            <div class="tpz-native-panel-title">
                                <span class="tpz-native-overview-icon"><x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-clock')" class="size-5" /></span>
                                <h2>Recent Sales Activity</h2>
                                @if(isset($links['orders']))
                                    <a class="tpz-reference-panel-view" href="{{ $links['orders'] }}">View all →</a>
                                @elseif(isset($links['webSales']))
                                    <a class="tpz-reference-panel-view" href="{{ $links['webSales'] }}">View all →</a>
                                @endif
                            </div>
                            <div class="tpz-native-recent-list">
                                @foreach($salesActivity as $update)
                                    <a href="{{ $update['url'] }}" @if(in_array($update['type'] ?? null, ['orders', 'webSales'], true)) wire:click.prevent="openSalesRecord('{{ $update['type'] }}', {{ $update['id'] }})" @elseif(($update['type'] ?? null) === 'reservations') wire:click.prevent="openReservationDetails({{ $update['id'] }})" @elseif(($update['type'] ?? null) === 'quotations') wire:click.prevent="openWorkspaceRecordDialog('quotations', 'process', {{ $update['id'] }})" @endif wire:key="recent-sales-{{ $loop->index }}">
                                        @if($update['product'] ?? null)
                                            <span class="tpz-b74-image-fallback tpz-b74-image-fallback--option shrink-0" aria-hidden="true"><x-filament::icon icon="heroicon-o-photo" class="size-5" />@if($update['product']->product_id)<img src="{{ route('product-images.show', $update['product']->product_id) }}" alt="" width="52" height="40" loading="lazy" onerror="this.style.display='none'" />@endif</span>
                                        @else
                                            <span class="tpz-native-overview-icon"><x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve($update['icon'])" class="size-4" /></span>
                                        @endif
                                        <span class="tpz-reference-movement-label">
                                            <strong>{{ $update['reference'] }} · {{ $update['status'] }}</strong>
                                            <small>{{ $update['platform'] ?? $update['source'] }}@if($update['detail'] !== '') · {{ $update['detail'] }}@endif @if(isset($update['handler'])) · Handled By: {{ $update['handler'] }}@endif</small>
                                        </span>
                                        <small>{{ $update['date'] }}</small>
                                    </a>
                                @endforeach
                                @if($salesActivity->isEmpty())
                                    <p class="tpz-native-no-preview">No recent sales activity in your authorized scope.</p>
                                @endif
                            </div>
                        </section>
                </div>

            <section class="tpz-native-list-panel tpz-reference-records-panel" aria-label="Recent Sales Updates">
                    <div class="tpz-native-panel-title">
                        <span class="tpz-native-overview-icon"><x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve('heroicon-o-document-text')" class="size-5" /></span>
                        <h2>Recent Sales Orders</h2>
                        @if(isset($links['orders']))<a class="tpz-reference-panel-view" href="{{ $links['orders'] }}">View Sales Orders →</a>@endif
                    </div>
                    <div class="tpz-b74-period-controls">
                        <label>Search <x-filament::input.wrapper><x-filament::input type="search" wire:model.live.debounce.350ms="search" placeholder="Order ID, SKU or product" aria-label="Search recent sales" /></x-filament::input.wrapper></label>
                        <label>Status <x-filament::input.wrapper><x-filament::input.select wire:model.live="status" aria-label="Filter recent sales status"><option value="all">All statuses</option>@foreach(\App\Enums\OrderStatus::cases() as $orderStatus)<option value="{{ $orderStatus->value }}">{{ $orderStatus->getLabel() }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>
                    </div>
                    <div class="tpz-native-record-table-wrap">
                        <table class="tpz-native-record-table">
                            <thead><tr><th>Reference</th><th>Product</th><th>External Order ID</th><th>Platform / Channel</th><th>Customer</th><th>Handled By</th><th>Units</th>@if($canSeeOverviewAmounts)<th>Amount</th>@endif<th>Status</th><th>Order Date</th><th>Action</th></tr></thead>
                            <tbody>
                                @foreach($salesRecentUpdates as $update)
                                    <tr wire:key="sales-overview-update-{{ $loop->index }}">
                                        <td><button type="button" class="text-left font-semibold text-primary-600 hover:underline" wire:click="openSalesRecord('{{ $update['type'] }}', {{ $update['id'] }})">{{ $update['reference'] }}</button></td>
                                        <td>
                                            @if($update['product'])
                                                <div class="tpz-b74-product">
                                                    <span class="tpz-b74-image-fallback tpz-b74-image-fallback--option" aria-hidden="true"><x-filament::icon icon="heroicon-o-photo" class="size-5" />@if($update['product']->product_id)<img src="{{ route('product-images.show', $update['product']->product_id) }}" alt="" width="52" height="40" loading="lazy" onerror="this.style.display='none'" />@endif</span>
                                                    <div><x-products.operational-snapshot :original-title="$update['product']->product_name ?: 'Product'" /><small>{{ $update['product']->sku }}</small>@if($update['item_count'] > 1)<small class="block">+{{ $update['item_count'] - 1 }} more line(s)</small>@endif</div>
                                                </div>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td title="{{ $update['external_order_id'] }}" class="max-w-48 break-all">{{ $update['external_order_id'] }}</td>
                                        <td><x-platform-badge :label="$update['platform']" /></td>
                                        <td>{{ $update['customer'] }}</td>
                                        <td>{{ $update['handler'] ?? '—' }}</td>
                                        <td>{{ number_format($update['units']) }}</td>
                                        @if($canSeeOverviewAmounts)<td>{{ $update['amount'] !== null ? 'AED '.number_format((float) $update['amount'], 2) : '—' }}</td>@endif
                                        <td><span class="tpz-reference-status-badge tpz-reference-status-badge--{{ \App\Support\WorkspaceVisuals::recordTone($update['status']) }}">{{ $update['status'] }}</span></td>
                                        <td>{{ $update['date'] }}</td>
                                        <td><a href="{{ $update['url'] }}" wire:click.prevent="openSalesRecord('{{ $update['type'] }}', {{ $update['id'] }})">View →</a></td>
                                    </tr>
                                @endforeach
                                @if($salesRecentUpdates->isEmpty())
                                    <tr><td colspan="{{ $canSeeOverviewAmounts ? 11 : 10 }}" class="tpz-native-no-preview">No recent authorized sales records.</td></tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                </section>
        @endif

        @if($activeTab === 'quotations')
            <div class="tpz-native-overview-metrics tpz-native-overview-metrics--primary" aria-label="Filtered quotation lifecycle counts">
                @foreach($quotationMetrics as $metric)
                    <button type="button" wire:click="$set('quotationStatus', '{{ $metric['filter'] }}')" class="tpz-native-overview-metric tpz-native-overview-metric--{{ $metric['tone'] }} text-left">
                        <span class="tpz-native-overview-icon"><x-filament::icon icon="heroicon-o-document-text" class="size-5" /></span>
                        <span class="tpz-native-overview-label">{{ $metric['label'] }}</span><strong>{{ $metric['value'] }}</strong>
                    </button>
                @endforeach
            </div>
            <div class="tpz-native-subtab-summary">
                <span class="tpz-native-overview-icon">
                    <x-filament::icon :icon="\App\Support\SafeWorkspaceIcon::resolve(match($activeTab) {
                        'orders' => 'heroicon-o-shopping-bag',
                        'webSales' => 'heroicon-o-globe-alt',
                        default => 'heroicon-o-document-text',
                    })" class="size-5" />
                </span>
                <div>
                    <h2>{{ match($activeTab) {
                        'orders' => 'Sales Orders',
                        'webSales' => 'Web Sales',
                        default => 'Quotations',
                    } }}</h2>
                    <p>Manage and track records within your existing permissions.</p>
                </div>
                <span class="tpz-native-subtab-total">
                    <small>Total Records</small>
                    <strong>{{ number_format($salesCounts[$activeTab] ?? 0) }}</strong>
                </span>
            </div>
        @endif

        @if(in_array($activeTab, ['orders', 'webSales'], true))
        <div class="tpz-native-overview-metrics tpz-native-overview-metrics--primary" aria-label="Filtered Sales metrics">
            @foreach($salesModuleMetrics as $metric)
                <button type="button" wire:click="$set('status', '{{ $metric['filter'] }}')" class="tpz-native-overview-metric tpz-native-overview-metric--{{ $metric['tone'] }} text-left">
                    <span class="tpz-native-overview-icon"><x-filament::icon :icon="match($metric['filter']) {'fulfilled' => 'heroicon-o-check-circle', 'pending' => 'heroicon-o-clock', 'cancelled' => 'heroicon-o-x-circle', 'returns' => 'heroicon-o-arrow-uturn-left', default => 'heroicon-o-shopping-bag'}" class="size-5" /></span>
                    <span class="tpz-native-overview-label">{{ $metric['label'] }}</span><strong>{{ $metric['value'] }}</strong>
                </button>
            @endforeach
        </div>
        <x-filament::section>
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">Filter orders</h2>
                    <p class="text-xs text-gray-500 dark:text-gray-400">The tables below update within your existing order permissions.</p>
                </div>
                <x-filament::button size="sm" color="gray" wire:click="clearFilters">Clear filters</x-filament::button>
            </div>
            <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-6">
                @if($activeTab === 'orders')
                    @foreach(['platformFilter' => ['platform', 'Marketplace / Platform'], 'handlerFilter' => ['handler', 'Handled By'], 'brandFilter' => ['brand', 'Brand'], 'conditionFilter' => ['condition', 'Condition'], 'qcFilter' => ['qc', 'QC Status']] as $property => [$key, $label])
                        <x-filament::input.wrapper><x-filament::input.select wire:model.live="{{ $property }}" aria-label="{{ $label }}">
                            <option value="">All {{ $label }}</option>
                            @foreach($orderFilterOptions[$key] ?? [] as $value => $name)<option value="{{ $value }}">{{ $name }}</option>@endforeach
                        </x-filament::input.select></x-filament::input.wrapper>
                    @endforeach
                @endif
                <x-filament::input.wrapper><x-filament::input type="search" wire:model.live.debounce.300ms="search" placeholder="Order, SKU, product, brand, platform or employee" aria-label="Search orders by reference, external order ID, SKU, product, model, brand, platform or employee" /></x-filament::input.wrapper>
                @if($activeTab === 'webSales')
                    <x-filament::input.wrapper><x-filament::input type="search" wire:model.live.debounce.300ms="customer" placeholder="Web Sales customer" aria-label="Search Web Sales customer" /></x-filament::input.wrapper>
                @endif
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="status" aria-label="Order status">
                        <option value="all">All statuses</option>
                        @if($activeTab === 'webSales')<option value="shipped">Shipped</option><option value="delivered">Delivered</option>@endif
                        <option value="pending">Pending / Reserved</option><option value="returns">Orders with Returns</option>
                        @foreach(\App\Enums\OrderStatus::cases() as $orderStatus)
                            <option value="{{ $orderStatus->value }}">{{ $orderStatus->getLabel() }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                @if($activeTab === 'webSales')
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="channel" aria-label="Web Sales channel">
                        <option value="">All Web Sales channels</option>
                        @foreach(\App\Enums\WebSalesChannel::cases() as $channel)
                            <option value="{{ $channel->value }}">{{ $channel->getLabel() }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                @endif
                <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="from" aria-label="From date" /></x-filament::input.wrapper>
                <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="to" aria-label="To date" /></x-filament::input.wrapper>
            </div>
        </x-filament::section>

        @endif

        @if(isset($links['orders']) && $activeTab === 'orders')
            <x-filament::section>
                <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">Sales Orders</h2>
                </div>
                <x-workspace-table-controls name="sales-orders" />
                <div class="overflow-x-auto">
                    <table class="tpz-workspace-table tpz-b61-sales-table">
                        <thead><tr><th>Reference</th><th>External Order ID</th><th>Product Name</th><th>Platform</th><th>Handled By</th><th>Order date</th><th class="text-right">Items / Units</th>@if($canSeeOrderValues)<th class="text-right">Order total (AED)</th>@endif<th>Status</th><th>Tax Invoice</th><th>Action</th></tr></thead>
                        <tbody>
                            @forelse($orders as $order)
                                <tr wire:key="sales-order-{{ $order->id }}" class="{{ $createdRecordId === (int) $order->id ? 'tpz-created-record' : '' }}">
                                    <td class="tpz-b61-reference font-semibold"><button type="button" class="text-left text-primary-600 hover:underline" wire:click="openSalesRecord('orders', {{ $order->id }})">{{ $order->reference }}</button></td>
                                    <td class="tpz-b61-external text-xs text-gray-700 dark:text-gray-300" title="{{ $order->external_order_number }}">{{ $order->external_order_number ?: "—" }}</td>
                                    <td class="max-w-xs"><button type="button" class="text-left" wire:click="openSalesRecord('orders', {{ $order->id }})" aria-label="View products for {{ $order->reference }}"><x-products.operational-order-items :items="$order->items" :show-images="true" /></button></td>
                                    <td><x-platform-badge :label="$order->platform?->name ?? '—'" /></td>
                                    <td>{{ $order->handledBy?->name ?? '—' }}</td>
                                    <td>{{ $order->order_date?->format('d M Y') ?? '—' }}</td>
                                    <td class="text-right tabular-nums">{{ number_format($order->items_count ?? 0) }} / {{ number_format($order->total_units ?? 0) }}</td>
                                    @if($canSeeOrderValues)<td class="text-right font-semibold tabular-nums">{{ number_format((float) ($order->grand_total ?? 0), 2) }}</td>@endif
                                    <td class="tpz-b61-status"><x-filament::badge :color="$order->status?->getColor() ?? 'gray'">{{ $order->status?->getLabel() ?? 'Unknown' }}</x-filament::badge></td>
                                    <td class="tpz-b61-tax">@include('filament.orders.marketplace-invoice-status', ['order' => $order])</td>
                                    <td class="tpz-b61-action"><x-filament::button type="button" size="xs" color="gray" wire:click="openSalesRecord('orders', {{ $order->id }})">View</x-filament::button></td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ $canSeeOrderValues ? 11 : 10 }}" class="py-8 text-center text-sm text-gray-500">No Sales Orders match these filters.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($orders instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                    <div class="mt-4">{{ $orders->links() }}</div>
                @endif
            </x-filament::section>
        @endif

        @if(isset($links['webSales']) && $activeTab === 'webSales')
            <x-filament::section>
                <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">Web Sales Orders</h2>
                </div>
                <x-workspace-table-controls name="web-sales" />
                <div class="overflow-x-auto">
                    <table class="tpz-workspace-table">
                        <thead><tr><th>Reference</th><th>Customer</th><th>Product</th><th>Channel</th><th>Handled By</th><th>Order date</th><th class="text-right">Units</th>@if($canSeeWebSalesValues)<th class="text-right">Order total (AED)</th>@endif<th>Status</th><th>Action</th></tr></thead>
                        <tbody>
                            @forelse($webSales as $order)
                                <tr wire:key="web-sales-order-{{ $order->id }}" class="{{ $createdRecordId === (int) $order->id ? 'tpz-created-record' : '' }}">
                                    <td class="font-semibold"><button type="button" class="text-left text-primary-600 hover:underline" wire:click="openSalesRecord('webSales', {{ $order->id }})">{{ $order->reference }}</button></td>
                                    <td>{{ $order->customer_name ?? '—' }}</td>
                                    <td class="max-w-xs"><button type="button" class="text-left" wire:click="openSalesRecord('webSales', {{ $order->id }})" aria-label="View products for {{ $order->reference }}"><x-products.operational-order-items :items="$order->items" :show-images="true" /></button></td>
                                    <td><x-platform-badge :label="$order->web_sales_channel?->getLabel() ?? '—'" /></td>
                                    <td>{{ $order->handledBy?->name ?? '—' }}</td>
                                    <td>{{ $order->order_date?->format('d M Y') ?? '—' }}</td>
                                    <td class="text-right tabular-nums">{{ number_format($order->units ?? 0) }}</td>
                                    @if($canSeeWebSalesValues)<td class="text-right font-semibold tabular-nums">{{ number_format((float) ($order->grand_total ?? 0), 2) }}</td>@endif
                                    <td><x-filament::badge :color="$order->status?->getColor() ?? 'gray'">{{ $order->status?->getLabel() ?? 'Unknown' }}</x-filament::badge></td>
                                    <td><x-filament::button type="button" size="xs" color="gray" wire:click="openSalesRecord('webSales', {{ $order->id }})">View</x-filament::button></td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ $canSeeWebSalesValues ? 10 : 9 }}" class="py-8 text-center text-sm text-gray-500">No Web Sales Orders match these filters.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($webSales instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                    <div class="mt-4">{{ $webSales->links() }}</div>
                @endif
            </x-filament::section>
        @endif

        @if($activeTab === 'quotations' && isset($links['quotations']))
            <x-filament::section>
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">Quotations</h2>
                </div>
                <div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    <label class="text-xs">Search<x-filament::input.wrapper><x-filament::input type="search" wire:model.live.debounce.350ms="quotationSearch" placeholder="Reference, customer, product or SKU" /></x-filament::input.wrapper></label>
                    <label class="text-xs">Document type<x-filament::input.wrapper><x-filament::input.select wire:model.live="quotationType"><option value="">All types</option>@foreach(\App\Enums\QuotationDocumentType::cases() as $type)<option value="{{ $type->value }}">{{ $type->label() }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>
                    <label class="text-xs">Status<x-filament::input.wrapper><x-filament::input.select wire:model.live="quotationStatus"><option value="">All statuses</option>@foreach(\App\Enums\QuotationStatus::cases() as $quoteStatus)<option value="{{ $quoteStatus->value }}">{{ $quoteStatus->label() }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>
                    <label class="text-xs">From<x-filament::input.wrapper><x-filament::input type="date" wire:model.live="from" /></x-filament::input.wrapper></label>
                    <label class="text-xs">To<x-filament::input.wrapper><x-filament::input type="date" wire:model.live="to" /></x-filament::input.wrapper></label>
                    <div><x-filament::button type="button" size="sm" color="gray" wire:click="clearFilters">Clear filters</x-filament::button></div>
                </div>
                <x-workspace-table-controls name="quotations" />
                <div class="overflow-x-auto">
                    <table class="tpz-workspace-table">
                        <thead><tr><th>Reference</th><th>Type</th><th>Customer</th><th>Salesperson</th><th>Quotation Date</th><th>Valid Until</th><th>Total (AED)</th><th>Status</th><th>Action</th></tr></thead>
                        <tbody>
                            @forelse($quotations as $quotation)
                                <tr wire:key="workspace-quotation-{{ $quotation->getKey() }}">
                                    <td class="font-semibold">{{ $quotation->reference ?? '—' }}</td>
                                    <td>{{ $quotation->document_type?->label() ?? '—' }}</td>
                                    <td>{{ $quotation->customer_name ?? '—' }}</td>
                                    <td>{{ $quotation->salesperson?->name ?? '—' }}</td>
                                    <td>{{ $quotation->quotation_date?->format('d M Y') ?? '—' }}</td>
                                    <td>{{ $quotation->valid_until?->format('d M Y') ?? '—' }}</td>
                                    <td class="tabular-nums">{{ number_format((float) $quotation->grand_total, 2) }}</td>
                                    <td><x-filament::badge :color="match($quotation->effectiveStatus()->value) { 'accepted', 'converted' => 'success', 'expired' => 'warning', 'cancelled', 'rejected' => 'danger', default => 'gray' }">{{ $quotation->effectiveStatus()->label() }}</x-filament::badge></td>
                                    <td>
                                        @if(\App\Filament\Resources\Quotations\QuotationResource::canView($quotation))

                                            @if(\App\Filament\Resources\Quotations\QuotationResource::canEdit($quotation))
                                                <x-filament::button size="xs" color="gray" wire:click="openWorkspaceRecordDialog('quotations', 'edit', {{ $quotation->id }})">Edit</x-filament::button>
                                            @endif
                                            <x-filament::button type="button" size="xs" color="gray" wire:click="openWorkspaceRecordDialog('quotations', 'process', {{ $quotation->id }})">View</x-filament::button>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="py-8 text-center text-gray-500">No quotations in your authorized scope.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($quotations instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                    <div class="mt-4">{{ $quotations->links() }}</div>
                @endif
            </x-filament::section>
        @endif
        @if($activeTab === 'reservations' && $canViewReservations)
            @livewire(\App\Livewire\WorkspaceReservations::class, ['salesOnly' => true, 'includeIndependentSalesHolds' => true], key('sales-reservations-tab'))
        @endif
        @if($activeTab === 'overview' && $canReserveStock)
            <div x-data="{ open: false }" x-on:tpz-open-reservation-picker.window="open = true" x-on:keydown.escape.window="if (open) open = false">
                <template x-if="open">
                    <div role="dialog" aria-modal="true" aria-label="Create Reservation" class="fixed inset-0 z-40 flex items-center justify-center bg-gray-950/60 p-4" x-data x-trap.noscroll="true">
                        <div class="tpz-operational-form-dialog rounded-xl bg-white p-4 shadow-xl dark:bg-gray-900">
                            <div class="tpz-dialog-header flex items-center justify-between gap-4 mb-4"><h2 class="text-lg font-semibold">Create Reservation · Select stock</h2><x-filament::button color="gray" x-on:click="open = false">Close</x-filament::button></div>
                            <div class="tpz-dialog-body">
                            <p class="mb-3 text-sm text-gray-500">Choose an authorized product and location, then use Reserve stock. No Sales Order is created by reserving.</p>
                            @livewire(\App\Livewire\WorkspaceStockTable::class, ['mode' => 'unified'], key('sales-reservation-stock-picker'))
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        @endif
        @if($activeTab === 'extra')
            @if($activeExtraModule !== null && isset($extraModules[$activeExtraModule]) && $extraModules[$activeExtraModule]['label'] === 'Reservations')
                @livewire(\App\Livewire\WorkspaceReservations::class, key('sales-workspace-reservations'))
            @else
                @include('filament.pages.partials.workspace-extra-preview')
            @endif
        @endif
    </div>

    @if($quickViewOrder && empty($this->mountedActions))
        <div class="fixed inset-0 z-[100] flex justify-end" wire:key="sales-quick-view-panel" x-data x-trap.noscroll="true" x-on:keydown.escape.window="$wire.closeOrderQuickView()">
            <button type="button" class="absolute inset-0 bg-gray-950/60" wire:click="closeOrderQuickView" aria-label="Close order quick view"></button>
            <aside role="dialog" aria-modal="true" aria-labelledby="sales-quick-view-title"
                class="relative z-10 flex h-full w-full max-w-xl flex-col overflow-y-auto bg-white p-5 shadow-2xl dark:bg-gray-900 sm:p-7">
                <div class="flex items-start justify-between gap-4 border-b border-gray-200 pb-4 dark:border-gray-700">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Read-only {{ $quickViewOrder['type'] === 'webSales' ? 'Web Sale' : 'Sales Order' }} · Quick View</p>
                        <h2 id="sales-quick-view-title" class="mt-1 text-lg font-bold text-gray-950 dark:text-white">{{ $quickViewOrder['reference'] }}</h2>
                    </div>
                    <x-filament::button type="button" color="gray" size="sm" wire:click="closeOrderQuickView">Close</x-filament::button>
                </div>
                <dl class="mt-5 grid grid-cols-2 gap-4 text-sm">
                    @if($quickViewOrder['marketplaceInvoice'] ?? null)
                        <div class="col-span-2"><dt class="text-gray-500">Tax Invoice</dt><dd class="mt-1 flex flex-wrap items-center gap-2">
                            <span>{{ $quickViewOrder['marketplaceInvoice']['label'] }}</span>
                            @if($quickViewOrder['marketplaceInvoice']['can_download'])<a class="text-primary-600 hover:underline" href="{{ $quickViewOrder['marketplaceInvoice']['pdf_url'] }}">{{ $quickViewOrder['marketplaceInvoice']['invoice_number'] }} · Download PDF</a>@endif
                            @if($quickViewOrder['marketplaceInvoice']['can_generate'])<button type="button" class="text-primary-600 hover:underline" wire:click="mountAction('generateMarketplaceInvoice', { orderId: {{ $quickViewOrder['orderId'] }} })">Generate Invoice</button>@endif
                        </dd></div>
                    @endif
                    <div><dt class="text-gray-500">Status</dt><dd class="font-semibold text-gray-950 dark:text-white">{{ $quickViewOrder['status'] }}</dd></div>
                    <div><dt class="text-gray-500">QC Status</dt><dd>{{ $quickViewOrder['qcPresentation']['label'] }} · {{ $quickViewOrder['qcPresentation']['assigned'] }}/{{ $quickViewOrder['qcPresentation']['required'] }} assigned</dd></div>
                    @if($quickViewOrder['type'] === 'webSales' && $quickViewOrder['deliveredAt'])
                        <div><dt class="text-gray-500">Delivered at</dt><dd class="font-semibold text-gray-950 dark:text-white">{{ $quickViewOrder['deliveredAt'] }}</dd></div>
                    @endif
                    <div><dt class="text-gray-500">Order date</dt><dd class="font-semibold text-gray-950 dark:text-white">{{ $quickViewOrder['date'] }}</dd></div>
                    <div><dt class="text-gray-500">Warehouse</dt><dd class="font-semibold text-gray-950 dark:text-white">{{ $quickViewOrder['warehouse'] }}</dd></div>
                    @if($quickViewOrder['type'] === 'webSales')
                        <div><dt class="text-gray-500">Channel</dt><dd class="font-semibold text-gray-950 dark:text-white"><x-platform-badge :label="$quickViewOrder['channel']" /></dd></div>
                        <div class="col-span-2"><dt class="text-gray-500">Customer</dt><dd class="font-semibold text-gray-950 dark:text-white">{{ $quickViewOrder['customer'] }}</dd></div>
                    @endif
                </dl>
                <h3 class="mt-7 border-b border-gray-200 pb-2 font-semibold text-gray-950 dark:border-gray-700 dark:text-white">Products and quantities</h3>
                <div class="mt-3 space-y-2">
                    @forelse($quickViewOrder['items'] as $item)
                        <div class="flex items-start justify-between gap-3 rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
                            <div class="min-w-0">
                                <p class="font-semibold text-gray-950 dark:text-white">{{ $item['sku'] }}</p>
                                <p class="text-gray-600 dark:text-gray-300">{{ $item['name'] }}</p>
                            </div>
                            <span class="shrink-0 font-semibold tabular-nums">× {{ number_format($item['quantity']) }}</span>
                        </div>
                    @empty
                        <p class="text-sm text-gray-500">No order lines available.</p>
                    @endforelse
                </div>
                @if($quickViewOrder['canCorrectShipped'])
                    <div class="mt-6">
                        <x-filament::button color="warning" size="sm" type="button"
                            wire:click="mountAction('correctShippedOrder', { orderId: {{ $quickViewOrderId }} })">
                            Post-Shipment Correction
                        </x-filament::button>
                        <p class="mt-2 text-xs text-gray-500">Audited documentary correction only. Original stock movements remain unchanged.</p>
                    </div>
                @endif
                @if($quickViewOrder['canRelease'])
                    @livewire(\App\Livewire\WorkspaceReservations::class, ['orderId' => $quickViewOrder['orderId']], key('quick-view-order-reservations-'.$quickViewOrder['orderId']))
                @endif
                @if($quickViewOrder['canReserve'])
                    <div class="mt-6 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm dark:border-amber-800 dark:bg-amber-950/30">
                        @if($confirmQuickViewReserve)
                            <p class="font-semibold">Confirm reservation of this Draft Sales Order?</p>
                            <p class="mt-1">This reserves inventory using existing allocation rules. To choose exact stock allocation sources, use Details &amp; Actions. Eligible complete reservations can be released through the authorized Release control.</p>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <x-filament::button color="success" size="sm" wire:click="reserveQuickViewDraft" wire:loading.attr="disabled" wire:target="reserveQuickViewDraft">Confirm &amp; Reserve</x-filament::button>
                                <x-filament::button color="gray" size="sm" wire:click="$set('confirmQuickViewReserve', false)">Cancel</x-filament::button>
                            </div>
                        @else
                            <x-filament::button color="success" size="sm" wire:click="prepareQuickViewReserve">Save &amp; Reserve</x-filament::button>
                        @endif
                    </div>
                @endif
                @if($quickViewOrder['canDirectShipRenewed'] || $pendingWebSaleOperation === 'direct_ship_qc_override' || ($quickViewOrder['type'] === 'webSales' && ($pendingWebSaleOperation !== null || $quickViewOrder['canShip'] || $quickViewOrder['canDeliver'] || $quickViewOrder['canCancel'] || $quickViewOrder['showQcWarning'])))
                    <div class="mt-6 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm dark:border-gray-700 dark:bg-gray-800">
                        @if($pendingWebSaleOperation !== null)
                            <p class="font-semibold text-gray-950 dark:text-white">
                                {{ match ($pendingWebSaleOperation) { 'ship' => 'Confirm Mark Shipped?', 'direct_ship_qc_override' => 'Confirm Ship with QC Override?', 'deliver' => 'Confirm Mark Delivered?', 'cancel' => 'Confirm Cancel Order?', default => 'Confirm action?' } }}
                            </p>
                            <p class="mt-1 text-gray-600 dark:text-gray-300">
                                {{ match ($pendingWebSaleOperation) {
                                    'ship' => 'This posts the actual fulfillment and stock movements. QC and all fulfillment permissions are checked again before processing.',
                                    'direct_ship_qc_override' => 'This is a separate, explicitly authorized QC dispatch exception. Confirm only after reviewing the warning and entering the reason.',
                                    'cancel' => 'This cancels the unshipped order and releases its active reservations. Posted purchases and invoices will not be changed.',
                                    default => 'This records delivery on the already shipped order.',
                                } }}
                            </p>
                            @if($pendingWebSaleOperation === 'direct_ship_qc_override')
                                <p class="mt-2 font-semibold text-amber-800 dark:text-amber-200">QC readiness, device assignments and QR scans will be waived. Physical stock will be deducted. Failed/rework QC, stock, reservations, responsibility and sourcing safeguards still apply. No invoice or payment is generated.</p>
                                <label class="mt-3 block font-medium" for="web-sale-qc-override-reason">QC Override Reason</label>
                                <textarea id="web-sale-qc-override-reason" wire:model="webSaleQcOverrideReason" minlength="5" maxlength="2000" rows="3" class="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2 dark:border-gray-600 dark:bg-gray-900"></textarea>
                                @error('webSaleQcOverrideReason') <p class="text-danger-600">{{ $message }}</p> @enderror
                            @endif
                            @if($pendingWebSaleOperation === 'cancel')
                                <label class="mt-3 block font-medium" for="web-sale-cancellation-reason">Cancellation reason</label>
                                <textarea id="web-sale-cancellation-reason" wire:model="webSaleCancellationReason" maxlength="2000" rows="3" class="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2 dark:border-gray-600 dark:bg-gray-900"></textarea>
                                @error('webSaleCancellationReason') <p class="text-danger-600">{{ $message }}</p> @enderror
                            @endif
                            <div class="mt-3 flex flex-wrap gap-2">
                                <x-filament::button :color="$pendingWebSaleOperation === 'cancel' ? 'danger' : ($pendingWebSaleOperation === 'direct_ship_qc_override' ? 'warning' : 'success')" size="sm" wire:click="submitQuickViewWebSale"
                                    wire:loading.attr="disabled" wire:target="submitQuickViewWebSale">Confirm action</x-filament::button>
                                <x-filament::button color="gray" size="sm" wire:click="cancelQuickViewWebSale">Cancel</x-filament::button>
                            </div>
                        @else
                            <div class="flex flex-wrap gap-2">
                                @if($quickViewOrder['canShip'])
                                    <x-filament::button color="success" size="sm" wire:click="prepareQuickViewWebSale('ship')">Mark Shipped</x-filament::button>
                                @elseif($quickViewOrder['showQcWarning'])
                                    <p class="text-amber-800 dark:text-amber-200">Shipment requires current QC readiness and QC Dispatch Ship permission. Use Details &amp; Actions to complete QC.</p>
                                @endif
                                @if($quickViewOrder['canCancel'])
                                    <x-filament::button color="danger" size="sm" wire:click="prepareQuickViewWebSale('cancel')">Cancel Order</x-filament::button>
                                @endif
                                @if($quickViewOrder['canDirectShipRenewed'])
                                    <x-filament::button color="warning" size="sm" wire:click="prepareQuickViewWebSale('direct_ship_qc_override')">Ship with QC Override</x-filament::button>
                                @endif
                                @if($quickViewOrder['canDeliver'])
                                    <x-filament::button color="success" size="sm" wire:click="prepareQuickViewWebSale('deliver')">Mark Delivered</x-filament::button>
                                @endif
                            </div>
                        @endif
                    </div>
                @endif
                <div class="mt-auto flex flex-wrap justify-end gap-3 border-t border-gray-200 pt-5 dark:border-gray-700">
                    <x-filament::button type="button" color="gray" wire:click="closeOrderQuickView">Back to workspace</x-filament::button>
                    <x-filament::button type="button" wire:click="openSelectedOrderDetails">Details &amp; Actions</x-filament::button>
                </div>
            </aside>
        </div>
    @endif
</x-filament-panels::page>
