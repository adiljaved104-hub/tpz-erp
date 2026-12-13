<div class="tpz-operational-resource-table">
    @if($invoiceMetrics)
        @if(app(\App\Services\Authorization\InvoiceAuthorization::class)->allows(auth()->user(), \App\Enums\InvoicePermission::Export))<div class="flex justify-end mb-3"><x-filament::button type="button" color="gray" size="sm" icon="heroicon-o-arrow-down-tray" wire:click="exportInvoicePage">Export current page CSV</x-filament::button></div>@endif
        <div class="tpz-native-overview-metrics tpz-native-overview-metrics--primary mb-3" aria-label="Filtered Tax Invoice metrics">
            @foreach(['total' => ['Total Invoices', 'blue'], 'issued' => ['Issued', 'green'], 'unpaid' => ['Unpaid', 'violet'], 'paid' => ['Paid', 'blue'], 'value' => ['Issued Value (Incl. VAT)', 'amber']] as $key => [$label, $tone])
                <div class="tpz-native-overview-metric tpz-native-overview-metric--{{ $tone }}">
                    <span class="tpz-native-overview-icon"><x-filament::icon :icon="match($key) {'issued', 'paid' => 'heroicon-o-check-circle', 'unpaid' => 'heroicon-o-clock', 'value' => 'heroicon-o-currency-dollar', default => 'heroicon-o-document-text'}" class="size-5" /></span>
                    <span class="tpz-native-overview-label">{{ $label }}</span><strong>{{ $key === 'value' ? 'AED '.number_format((float) ($invoiceMetrics->{$key} ?? 0), 2) : number_format($invoiceMetrics->{$key} ?? 0) }}</strong>
                </div>
            @endforeach
        </div>
    @endif
    @if($this->workspaceQueues())
        <nav class="mb-3 flex flex-wrap gap-2" aria-label="Operational queues">
            @foreach($this->workspaceQueues() as $queue => $definition)
                <x-filament::button type="button" color="gray" size="xs" wire:click="selectWorkspaceQueue('{{ $queue }}')">{{ $definition[0] }}</x-filament::button>
            @endforeach
        </nav>
    @endif
    {{ $this->table }}
</div>
