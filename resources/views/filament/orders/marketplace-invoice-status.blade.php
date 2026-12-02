@php($invoiceStatus = app(\App\Services\Invoices\MarketplaceOrderInvoiceService::class)->summary($order, auth()->user()))
<div class="flex flex-wrap items-center gap-1 text-xs">
    @if($invoiceStatus['status'] === 'not_applicable')
        <span class="text-gray-400">—</span>
    @else
        <x-filament::badge size="xs" :color="match($invoiceStatus['status']) { 'generated' => 'success', 'failed' => 'danger', default => 'gray' }">{{ $invoiceStatus['label'] }}</x-filament::badge>
        @if($invoiceStatus['can_download'])
            <a href="{{ $invoiceStatus['pdf_url'] }}" class="inline-flex items-center gap-1 text-primary-600 hover:underline dark:text-primary-400" title="Download linked Tax Invoice PDF">
                {{ $invoiceStatus['invoice_number'] }} <x-filament::icon icon="heroicon-o-arrow-down-tray" class="h-4 w-4" />
            </a>
        @endif
        @if($invoiceStatus['can_generate'])
            <button type="button" wire:click="mountAction('generateMarketplaceInvoice', { orderId: {{ $order->id }} })" class="text-primary-600 hover:underline dark:text-primary-400">{{ $invoiceStatus['status'] === 'failed' ? 'Retry Invoice' : 'Generate Invoice' }}</button>
        @endif
    @endif
</div>
