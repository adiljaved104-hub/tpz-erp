@if($overviewCharts)
<div class="tpz-sales-chart-grid" x-data="{ metric: @js($overviewCharts['showRevenue'] ? 'sales' : 'orders') }">
    <section class="tpz-sales-chart-card" aria-label="Sales Trend">
        <header><h2>Sales Trend</h2><div class="tpz-sales-chart-switch" role="group" aria-label="Sales chart measure">
            @if($overviewCharts['showRevenue'])<button type="button" x-on:click="metric = 'sales'" x-bind:aria-pressed="metric === 'sales'" x-bind:class="metric === 'sales' ? 'is-active' : ''">Sales (AED)</button>@endif
            <button type="button" x-on:click="metric = 'orders'" x-bind:aria-pressed="metric === 'orders'" x-bind:class="metric === 'orders' ? 'is-active' : ''">Orders</button>
            <button type="button" x-on:click="metric = 'units'" x-bind:aria-pressed="metric === 'units'" x-bind:class="metric === 'units' ? 'is-active' : ''">Units</button>
        </div></header>
        @foreach($overviewCharts['showRevenue'] ? ['sales', 'orders', 'units'] : ['orders', 'units'] as $measure)
            @php
                $points = $overviewCharts['points'];
                $maximum = max(1, ...array_map(fn ($point) => (float) $point[$measure], $points));
                $step = pow(10, max(0, floor(log10($maximum)) - 1));
                $ceiling = max(5, ceil($maximum / ($step * 5)) * $step * 5);
                $coordinates = [];
                foreach ($points as $i => $point) {
                    $coordinates[] = [count($points) === 1 ? 375 : 60 + 630 * $i / (count($points) - 1), 185 - (float) $point[$measure] / $ceiling * 165];
                }
                $line = implode(' ', array_map(fn ($point) => implode(',', $point), $coordinates));
            @endphp
            <div x-show="metric === '{{ $measure }}'" @if($measure !== ($overviewCharts['showRevenue'] ? 'sales' : 'orders')) x-cloak @endif>
                <svg class="tpz-sales-trend-chart" viewBox="0 0 720 220" role="img" aria-label="{{ match($measure) { 'sales' => 'Fulfilled sales in AED', 'units' => 'Ordered units', default => 'Order count' } }} from {{ $overviewCharts['from'] }} to {{ $overviewCharts['to'] }}">
                    @for($tick = 0; $tick <= 5; $tick++)
                        <line x1="60" y1="{{ 185 - $tick * 33 }}" x2="690" y2="{{ 185 - $tick * 33 }}" class="tpz-chart-gridline" />
                        <text x="49" y="{{ 189 - $tick * 33 }}" text-anchor="end" class="tpz-chart-axis">{{ number_format($ceiling * $tick / 5) }}</text>
                    @endfor
                    @foreach($points as $i => $point)
                        <line x1="{{ $coordinates[$i][0] }}" y1="20" x2="{{ $coordinates[$i][0] }}" y2="185" class="tpz-chart-gridline" />
                        @if($i % max(1, (int) ceil(count($points) / 7)) === 0 || $loop->last)
                            <text x="{{ $coordinates[$i][0] }}" y="208" text-anchor="middle" class="tpz-chart-axis">{{ $point['label'] }}</text>
                        @endif
                    @endforeach
                    <polygon points="{{ $coordinates[0][0] }},185 {{ $line }} {{ $coordinates[count($coordinates)-1][0] }},185" fill="#2487ff" fill-opacity=".16" />
                    <polyline points="{{ $line }}" fill="none" stroke="#0964ff" stroke-width="2.8" stroke-linejoin="round" />
                    @foreach($points as $i => $point)
                        <circle cx="{{ $coordinates[$i][0] }}" cy="{{ $coordinates[$i][1] }}" r="3.5" fill="white" stroke="#0964ff" stroke-width="2"><title>{{ $point['label'] }}: {{ $measure === 'sales' ? 'AED ' : '' }}{{ number_format((float) $point[$measure], $measure === 'sales' ? 2 : 0) }}</title></circle>
                    @endforeach
                </svg>
            </div>
        @endforeach
        <small class="tpz-sales-chart-note">{{ $overviewCharts['from'] }} – {{ $overviewCharts['to'] }} · {{ $overviewCharts['note'] }}</small>
        <table class="sr-only"><caption>Recorded Sales Trend values</caption><thead><tr><th>Date</th><th>Orders</th><th>Units</th>@if($overviewCharts['showRevenue'])<th>Fulfilled Sales (AED)</th>@endif</tr></thead><tbody>@foreach($overviewCharts['points'] as $point)<tr><td>{{ $point['date'] }}</td><td>{{ $point['orders'] }}</td><td>{{ $point['units'] }}</td>@if($overviewCharts['showRevenue'])<td>{{ $point['sales'] }}</td>@endif</tr>@endforeach</tbody></table>
    </section>
    <section class="tpz-sales-chart-card" aria-label="Sales by Channel">
        <header><h2>{{ $overviewCharts['showRevenue'] ? 'Sales by Channel' : 'Orders by Channel' }}</h2></header>
        <div class="tpz-sales-channel-content">
            <div class="tpz-sales-donut">
                <svg viewBox="0 0 180 180" role="img" aria-label="Recorded channel breakdown">
                    <circle cx="90" cy="90" r="70" fill="none" stroke="#e5ebf4" stroke-width="24" />
                    @php($offset = 0)
                    @foreach($overviewCharts['channels'] as $channel)
                        <circle cx="90" cy="90" r="70" fill="none" stroke="{{ $channel['color'] }}" stroke-width="24" pathLength="100" stroke-dasharray="{{ $channel['percent'] }} {{ 100 - $channel['percent'] }}" stroke-dashoffset="{{ -$offset }}" transform="rotate(-90 90 90)"><title>{{ $channel['label'] }}: {{ number_format($channel['percent'], 1) }}%</title></circle>
                        @php($offset += $channel['percent'])
                    @endforeach
                </svg>
                <div class="tpz-sales-donut-label"><small>{{ $overviewCharts['showRevenue'] ? 'AED' : 'Orders' }}</small><strong>{{ number_format((float) $overviewCharts['total'], $overviewCharts['showRevenue'] ? 2 : 0) }}</strong><small>{{ $overviewCharts['showRevenue'] ? 'Fulfilled Sales' : 'Total Orders' }}</small></div>
            </div>
            <ul class="tpz-sales-channel-legend">
                @forelse($overviewCharts['channels'] as $channel)
                    <li><span class="tpz-sales-channel-dot" style="background:{{ $channel['color'] }}"></span><span>{{ $channel['label'] }}</span><strong>{{ $overviewCharts['showRevenue'] ? 'AED ' : '' }}{{ number_format((float) $channel['value'], $overviewCharts['showRevenue'] ? 2 : 0) }}</strong><small>{{ number_format($channel['percent'], 1) }}%</small></li>
                @empty<li>No recorded {{ $overviewCharts['showRevenue'] ? 'fulfilled sales' : 'orders' }} in this scope and period.</li>@endforelse
            </ul>
        </div>
    </section>
</div>
@endif
