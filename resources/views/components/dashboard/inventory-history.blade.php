@props(['history' => null, 'reason' => 'Historical coverage unavailable'])
@if($history)
    <span class="tpz-inventory-history" title="{{ $history['from'] }} — {{ $history['to'] }}; {{ $history['label'] }}">
        <x-dashboard.sparkline :values=" $history['values']" :decimal="true" :timestamps="$history['timestamps'] ?? []" :label="$history['label']" />
        <span class="tpz-inventory-history-summary">
            <small>{{ $history['summaryLabel'] ?? 'Period-end balance' }}</small>
            <small class="tpz-history-trend tpz-history-trend--{{ $history['trend']['tone'] }}">{{ $history['trend']['direction'] === 'up' ? '↑' : ($history['trend']['direction'] === 'down' ? '↓' : '—') }} {{ $history['trend']['label'] }}</small>
        </span>
    </span>
@else
    <small class="tpz-history-unavailable" title="{{ $reason }}">History unavailable · current balance</small>
@endif
