<div class="space-y-3">
    @forelse($invoices as $invoice)
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div><strong>{{ $invoice->invoice_number }}</strong><small class="block text-gray-500">{{ $invoice->status }} · {{ $invoice->invoice_date?->format('d M Y') }}</small></div>
            <div class="flex gap-2">
                <x-filament::button type="button" size="xs" color="gray" wire:click="$dispatch('workspace-record-page-open', { module: 'tax-invoices', operation: 'process', recordId: {{ $invoice->id }} })">View Invoice</x-filament::button>
                @if(app(\App\Services\Authorization\InvoiceAuthorization::class)->allows(auth()->user(), \App\Enums\InvoicePermission::DownloadPdf, $invoice))
                    <x-filament::button tag="a" size="xs" color="gray" href="{{ route('tax-invoices.pdf', ['invoice' => $invoice]) }}" target="_blank" rel="noopener">Download PDF</x-filament::button>
                @endif
            </div>
        </div>
    @empty
        <p class="text-sm text-gray-500">No authorized invoices linked to this order.</p>
    @endforelse
</div>
