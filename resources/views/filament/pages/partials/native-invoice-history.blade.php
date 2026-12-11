<ol class="tpz-native-document-history">
    @if($invoice->issued_at)<li><strong>Invoice Issued</strong><small>{{ app(\App\Services\UserTimezoneResolver::class)->format($invoice->issued_at, 'd M Y, h:i A') }}</small></li>@endif
    @foreach($payments as $payment)<li><strong>Payment recorded: {{ ucfirst($payment->status) }}</strong><small>{{ app(\App\Services\UserTimezoneResolver::class)->format($payment->created_at, 'd M Y, h:i A') }} · {{ $payment->changedBy?->name ?? 'System' }}</small></li>@endforeach
    <li><strong>Created</strong><small>{{ app(\App\Services\UserTimezoneResolver::class)->format($invoice->created_at, 'd M Y, h:i A') }} · {{ $invoice->createdBy?->name ?? 'Not recorded' }}</small></li>
</ol>
