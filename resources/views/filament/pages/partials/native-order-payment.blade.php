<div class="tpz-native-order-payment">
    @forelse($invoices as $invoice)
        <div><strong>{{ $invoice->invoice_number }}</strong><span>Payment: {{ ucfirst($invoice->payment_status ?: 'Not recorded') }}</span><span>Invoice: {{ ucfirst($invoice->status ?: 'Not recorded') }}</span></div>
    @empty
        <p>No authorized invoice payment record available. Payment status is not inferred from shipment status.</p>
    @endforelse
</div>
