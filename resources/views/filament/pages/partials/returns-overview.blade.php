
@php($returnMetrics=$metrics->take(8))
<p class="return-muted mb-3">Return metrics use the selected reporting period. Operational queues below show current work across all dates.</p>
<div class="return-grid" aria-label="Return period summary">
@foreach($returnMetrics->take(4) as $metric)
<a href="{{ $metric['url'] }}" class="tpz-sales-kpi tpz-sales-kpi--{{ $metric['tone']??'blue' }}"><x-filament::icon :icon="$metric['icon']" class="tpz-sales-kpi-icon size-7 shrink-0"/><div class="tpz-sales-kpi-body"><span>{{ $metric['displayLabel']??$metric['label'] }}</span><strong>{{ number_format($metric['value']??$metric['records']??0) }}</strong><small>{{ number_format($metric['units']??0) }} units · selected period</small></div></a>
@endforeach
</div>
<div class="return-two">
<section class="tpz-sales-chart-card" aria-label="Returns trend"><h2>Returns Trend</h2><p class="return-muted mb-3">Distinct returns reported in the selected period</p>
@php($trend=$returnMetrics->first())
@if(isset($trend['series']))<div style="height:150px;display:flex;align-items:stretch"><x-dashboard.sparkline :values="$trend['series']" :label="$trend['seriesLabel']" /></div>
<details><summary>Recorded chart values</summary><table><thead><tr><th>Period interval</th><th>Returns</th></tr></thead><tbody>@foreach($trend['series'] as $v)<tr><td>{{ $loop->iteration }}</td><td>{{ $v }}</td></tr>@endforeach</tbody></table></details>
@else<p class="return-muted">Select a valid date range to show the trend.</p>@endif
</section>
<section class="tpz-sales-chart-card"><h2>Quality &amp; outcomes</h2><p class="return-muted">Selected return cohort · actual quantities</p>
@foreach($returnMetrics->skip(4) as $metric)<div class="return-kv"><a href="{{ $metric['url'] }}">{{ $metric['label'] }}</a><strong>{{ number_format($metric['records']??$metric['value']??0) }} <small class="return-muted">/ {{ number_format($metric['units']??0) }} units</small></strong></div>@endforeach
</section>
</div>
<section class="tpz-sales-chart-card mb-4"><h2>QC, claims &amp; repairs</h2><p class="return-muted mb-3">Records created in the selected period · QC inspections count records, not stock units.</p><div class="return-secondary">
@foreach($metrics->skip(8) as $metric)<a href="{{ $metric['url'] }}" class="tpz-sales-kpi tpz-sales-kpi--{{ $metric['tone']??'blue' }}"><div class="tpz-sales-kpi-body"><span>{{ $metric['label'] }}</span><strong>{{ number_format($metric['value']??0) }}</strong></div></a>@endforeach
</div></section>
@include('filament.pages.partials.recent-return-orders')
<details class="tpz-sales-chart-card mt-4"><summary>Operational queues · all dates <span class="return-muted">{{ $workspaceAttention->count() }} attention categories</span></summary>
@forelse($workspaceAttention as $alert)<a class="return-kv" href="{{ app(\App\Services\Navigation\WorkspaceDestination::class)->forUrl($alert['url']) }}"><span>{{ $alert['label'] }}</span><strong>{{ number_format($alert['count']??$alert['value']??0) }}</strong></a>@empty<p class="return-muted">No current attention items in your authorized scope.</p>@endforelse
</details>
