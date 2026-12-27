<section class="tpz-sales-overview-kpis" aria-label="Sales Overview KPIs">
    @if($overviewSalesValue !== null)
        <button type="button" wire:click="setTab('orders')" aria-label="Fulfilled Sales Value (AED): {{ number_format((float) $overviewSalesValue, 2) }}" class="tpz-sales-kpi tpz-sales-kpi--blue" title="Fulfilled standard Sales Orders and Web Sales in the selected date range, before refunds. Not an accounting balance.">
            <span class="tpz-sales-kpi-icon"><x-filament::icon icon="heroicon-o-chart-bar" class="size-7" /></span>
            <span class="tpz-sales-kpi-body"><span>Total Sales (AED)</span><strong>AED {{ number_format((float) $overviewSalesValue, 2) }}</strong><small>{{ isset($salesTrends['value']) ? $salesTrends['value'].' vs previous period' : 'Fulfilled sales · selected scope' }}</small></span>
        </button>
    @endif
    @foreach([
        ['orders', 'Sales Orders', 'heroicon-o-shopping-bag', 'amber', $links['orders'] ?? null],
        ['webSales', 'Web Sales', 'heroicon-o-globe-alt', 'violet', $links['webSales'] ?? null],
        ['quotations', 'Quotations', 'heroicon-o-document-text', 'blue', $links['quotations'] ?? null],
        ['reservations', 'Reservations', 'heroicon-o-bookmark', 'green', null],
        ['taxInvoices', 'Tax Invoices', 'heroicon-o-document-currency-dollar', 'rose', \App\Filament\Resources\TaxInvoices\TaxInvoiceResource::canViewAny() ? \App\Filament\Pages\SalesWorkspace::getUrl(['module' => 'tax-invoices']) : null],
    ] as [$key, $label, $icon, $tone, $url])
        @if(isset($salesCounts[$key]) && ($url || $key === 'reservations'))
            @if($key === 'reservations')<button type="button" wire:click="setTab('reservations')" aria-label="Active Sales Reservations: {{ number_format($salesCounts[$key]) }}" class="tpz-sales-kpi tpz-sales-kpi--{{ $tone }}">@else<a href="{{ $url }}" class="tpz-sales-kpi tpz-sales-kpi--{{ $tone }}">@endif
                <span class="tpz-sales-kpi-icon"><x-filament::icon :icon="$icon" class="size-7" /></span>
                <span class="tpz-sales-kpi-body"><span>{{ $label }}</span><strong>{{ number_format($salesCounts[$key]) }}</strong>@if(isset($salesUnits[$key]))<small>{{ number_format($salesUnits[$key]) }} units</small>@endif<small>{{ $key === 'reservations' ? 'Current active holds' : (isset($salesTrends[$key]) ? $salesTrends[$key].' vs previous period' : 'Selected scope') }}</small></span>
            @if($key === 'reservations')</button>@else</a>@endif
        @endif
    @endforeach
</section>
@unless($overviewDatesValid)<p class="text-sm text-danger-600">Enter a valid date range.</p>@endunless
