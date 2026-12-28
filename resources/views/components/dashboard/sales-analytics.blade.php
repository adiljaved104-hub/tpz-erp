@props(['chart'])
@php
$measures = $chart['showRevenue'] ? ['sales' => 'Sales (AED)', 'orders' => 'Orders', 'units' => 'Units'] : ['orders' => 'Orders', 'units' => 'Units'];
@endphp
<section class="tpz-dashboard-analytics" x-data="{ measure: @js($chart['showRevenue'] ? 'sales' : 'orders') }" aria-label="Sales Analytics">
    <article class="tpz-dashboard-panel tpz-dashboard-trend">
        <header class="tpz-dashboard-panel-header">
            <h2><x-filament::icon icon="heroicon-o-chart-bar" class="size-5" />Sales &amp; Units Trend</h2>
            <div class="tpz-dashboard-measures" role="group" aria-label="Sales chart measure">
                @foreach($measures as $key => $label)
                    <button type="button" x-on:click="measure = '{{ $key }}'" x-bind:aria-pressed="measure === '{{ $key }}'" x-bind:class="{ 'is-active': measure === '{{ $key }}' }">{{ $label }}</button>
                @endforeach
            </div>
        </header>
        @foreach($measures as $measure => $label)
            @php
                $points = $chart['points'];
                $maximum = max(1, ...array_map(fn ($point) => (float) $point[$measure], $points));
                $step = pow(10, max(0, floor(log10($maximum)) - 1));
                $ceiling = max(5, ceil($maximum / ($step * 5)) * $step * 5);
                $coordinates = [];
                foreach ($points as $i => $point) {
                    $coordinates[] = [count($points) === 1 ? 350 : 6 + 688 * $i / (count($points) - 1), 194 - (float) $point[$measure] / $ceiling * 184];
                }
                $line = implode(' ', array_map(fn ($point) => implode(',', $point), $coordinates));
                $color = $measure === 'units' ? '#09a858' : '#1764f5';
                $labelIndices = array_unique(array_map(fn ($i) => (int) round((count($points) - 1) * $i / 4), range(0, 4)));
            @endphp
            <div x-show="measure === '{{ $measure }}'" @if($measure !== array_key_first($measures)) x-cloak @endif>
                <div class="tpz-dashboard-plot">
                    <div class="tpz-dashboard-axis-y" aria-hidden="true">
                        @for($tick = 5; $tick >= 0; $tick--)<span>{{ number_format($ceiling * $tick / 5) }}</span>@endfor
                    </div>
                    <div class="tpz-dashboard-plot-canvas">
                        <svg viewBox="0 0 700 200" preserveAspectRatio="none" role="img" aria-label="{{ $label }} by recorded order date from {{ $chart['from'] }} to {{ $chart['to'] }}">
                            @for($tick = 0; $tick <= 5; $tick++)<line x1="0" y1="{{ 194 - $tick * 36.8 }}" x2="700" y2="{{ 194 - $tick * 36.8 }}" class="tpz-dashboard-gridline" vector-effect="non-scaling-stroke" />@endfor
                            @foreach($labelIndices as $i)<line x1="{{ $coordinates[$i][0] }}" y1="10" x2="{{ $coordinates[$i][0] }}" y2="194" class="tpz-dashboard-gridline" vector-effect="non-scaling-stroke" />@endforeach
                            <polygon points="{{ $coordinates[0][0] }},194 {{ $line }} {{ $coordinates[count($coordinates)-1][0] }},194" fill="{{ $color }}" fill-opacity=".12" />
                            <polyline points="{{ $line }}" fill="none" stroke="{{ $color }}" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
                            @foreach($points as $i => $point)
                                <circle cx="{{ $coordinates[$i][0] }}" cy="{{ $coordinates[$i][1] }}" r="3" fill="white" stroke="{{ $color }}" stroke-width="1.5" vector-effect="non-scaling-stroke"><title>{{ $point['label'] }}: {{ $measure === 'sales' ? 'AED ' : '' }}{{ number_format((float) $point[$measure], $measure === 'sales' ? 2 : 0) }}</title></circle>
                            @endforeach
                        </svg>
                        <div class="tpz-dashboard-axis-x" aria-hidden="true">@foreach($labelIndices as $i)<span>{{ $points[$i]['label'] }}</span>@endforeach</div>
                    </div>
                </div>
                <div class="tpz-dashboard-chart-caption"><span style="--series-color:{{ $color }}">{{ $label }}</span><strong>{{ $measure === 'sales' ? 'AED ' : '' }}{{ number_format((float) $chart['channels'][$measure]['total'], $measure === 'sales' ? 2 : 0) }}</strong></div>
            </div>
        @endforeach
        <p class="tpz-dashboard-chart-note">{{ $chart['from'] }} – {{ $chart['to'] }} · {{ $chart['note'] }}</p>
        <details class="tpz-dashboard-chart-data"><summary>View chart data</summary><div tabindex="0" role="region" aria-label="Sales chart data, scroll horizontally if needed"><table><caption>Recorded order-date totals</caption><thead><tr><th>Date</th><th>Orders</th><th>Units</th>@if($chart['showRevenue'])<th>Sales (AED)</th>@endif</tr></thead><tbody>@foreach($chart['points'] as $point)<tr><th scope="row">{{ $point['date'] }}</th><td>{{ $point['orders'] }}</td><td>{{ $point['units'] }}</td>@if($chart['showRevenue'])<td>{{ number_format((float) $point['sales'], 2) }}</td>@endif</tr>@endforeach</tbody></table></div></details>
    </article>
    <article class="tpz-dashboard-panel tpz-dashboard-platforms">
        <header class="tpz-dashboard-panel-header"><h2><x-filament::icon icon="heroicon-o-presentation-chart-bar" class="size-5" />Sales by Platform</h2></header>
        @foreach($measures as $measure => $label)
            <div x-show="measure === '{{ $measure }}'" @if($measure !== array_key_first($measures)) x-cloak @endif>
                <p class="tpz-dashboard-platform-measure">{{ $label }} · selected period</p>
                <div class="tpz-dashboard-platform-content">
                    <div class="tpz-dashboard-donut">
                        <svg viewBox="0 0 180 180" role="img" aria-label="{{ $label }} by authorized platform">
                            <circle cx="90" cy="90" r="70" fill="none" class="tpz-dashboard-donut-track" stroke-width="23" />
                            @php
$offset = 0;
@endphp
                            @foreach($chart['channels'][$measure]['segments'] as $segment)
                                <circle cx="90" cy="90" r="70" fill="none" stroke="{{ $segment['color'] }}" stroke-width="23" pathLength="100" stroke-dasharray="{{ $segment['percent'] }} {{ 100 - $segment['percent'] }}" stroke-dashoffset="{{ -$offset }}" transform="rotate(-90 90 90)"><title>{{ $segment['label'] }}: {{ number_format($segment['percent'], 1) }}%</title></circle>
                                @php
$offset += $segment['percent'];
@endphp
                            @endforeach
                        </svg>
                        <div><small>{{ $measure === 'sales' ? 'AED' : $label }}</small><strong>{{ number_format((float) $chart['channels'][$measure]['total'], $measure === 'sales' ? 2 : 0) }}</strong><small>Authorized scope</small></div>
                    </div>
                    <ul class="tpz-dashboard-platform-legend">
                        @forelse($chart['channels'][$measure]['segments'] as $segment)
                            <li><span class="tpz-dashboard-legend-dot" style="background:{{ $segment['color'] }}" aria-hidden="true"></span><span>{{ $segment['label'] }}</span><strong>{{ $measure === 'sales' ? 'AED ' : '' }}{{ number_format((float) $segment['value'], $measure === 'sales' ? 2 : 0) }}</strong><small>{{ number_format($segment['percent'], 1) }}%</small></li>
                        @empty
                            <li class="tpz-dashboard-empty">No recorded {{ strtolower($label) }} in this period.</li>
                        @endforelse
                    </ul>
                </div>
            </div>
        @endforeach
    </article>
</section>
