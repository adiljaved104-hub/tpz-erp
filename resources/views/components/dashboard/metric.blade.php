@props(['metric', 'compact' => false])
@php
    $format = $metric['format'] ?? 'integer';
    $value = $metric['value'] ?? null;
    $display = $value === null ? '—' : match($format) {
        'money' => 'AED '.number_format((float) $value, 2),
        'percent' => number_format((float) $value, 1).'%',
        default => number_format((int) $value),
    };
    $description = $metric['description'] ?? ($metric['seriesLabel'] ?? 'Authorized records in the selected period.');
@endphp
@if(isset($metric['url']))
<a href="{{ app(\App\Services\Navigation\WorkspaceDestination::class)->forUrl($metric['url']) }}" class="tpz-dashboard-metric is-{{ $metric['tone'] ?? 'blue' }} {{ $compact ? 'is-compact' : '' }}" title="{{ $description }}">
@else
<article class="tpz-dashboard-metric is-{{ $metric['tone'] ?? 'blue' }} {{ $compact ? 'is-compact' : '' }}" aria-label="{{ $metric['label'] }}" title="{{ $description }}">
@endif
    <span class="tpz-dashboard-metric-icon"><x-filament::icon :icon="$metric['icon'] ?? 'heroicon-o-chart-bar-square'" class="size-5" /></span>
    <div class="tpz-dashboard-metric-copy">
        <span class="tpz-dashboard-metric-label">{{ $metric['label'] }}</span>
        <span class="tpz-dashboard-metric-numbers"><strong>{{ $display }}</strong>
            @if(isset($metric['units']))<small>{{ number_format($metric['units']) }} {{ $metric['unitsLabel'] ?? 'units' }}</small>@endif
        </span>
        @if(isset($metric['trend']))
            <span class="tpz-dashboard-comparison is-{{ $metric['trend']['direction'] }}" title="{{ $metric['trend']['title'] }}">
                <span aria-hidden="true">{{ match($metric['trend']['direction']) {'up' => '↑', 'down' => '↓', default => '→'} }}</span>
                {{ $metric['trend']['label'] }}<span class="sr-only"> {{ $metric['trend']['title'] }}</span>
            </span>
        @endif
    </div>
    @if($compact && isset($metric['series']))
        <x-dashboard.sparkline :values="$metric['series']" :label="$metric['seriesLabel'] ?? 'Records by selected period'" />
    @endif
@if(isset($metric['url']))</a>@else</article>@endif
