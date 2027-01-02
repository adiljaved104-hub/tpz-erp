
@php
$returnMetrics=$metrics->where('class',\App\Filament\Resources\CustomerReturns\CustomerReturnResource::class)->values();
$otherMetrics=$metrics->reject(fn($metric)=>($metric['class']??null)===\App\Filament\Resources\CustomerReturns\CustomerReturnResource::class);
@endphp
@if($returnMetrics->isNotEmpty())
<p class="return-muted mb-3">Return metrics use the selected reporting period. Operational queues below show current work across all dates.</p>
<div class="return-grid" aria-label="Return period summary">
@foreach($returnMetrics->take(4) as $metric)
<a href="{{ $metric['url'] }}" class="tpz-sales-kpi tpz-sales-kpi--{{ $metric['tone']??'blue' }}"><x-filament::icon :icon="$metric['icon']" class="tpz-sales-kpi-icon size-7 shrink-0"/><div class="tpz-sales-kpi-body"><span>{{ $metric['displayLabel']??$metric['label'] }}</span><strong>{{ number_format($metric['value']??$metric['records']??0) }}</strong><small>{{ number_format($metric['units']??0) }} units · selected period</small></div></a>
@endforeach
</div>
<div class="return-two">
<section class="tpz-sales-chart-card" aria-label="Returns trend"><h2>Returns Trend</h2><p class="return-muted mb-3">Distinct return records created in the selected period</p>
@php
$trend=$returnMetrics->first();
@endphp
@if(isset($trend['series']))
@php
$values=array_values($trend['series']);$peak=max(1,max($values));$points=[];
foreach($values as $i=>$value)$points[]=round(45+$i*540/max(1,count($values)-1),2).','.round(155-$value*130/$peak,2);
@endphp
<svg viewBox="0 0 600 190" class="tpz-sales-trend-chart" role="img" aria-label="{{ $trend['seriesLabel'] }}">
@foreach([0,.5,1] as $level)<line class="tpz-chart-gridline" x1="45" x2="585" y1="{{ 155-$level*130 }}" y2="{{ 155-$level*130 }}"/><text class="tpz-chart-axis" x="35" y="{{ 159-$level*130 }}" text-anchor="end">{{ round($level*$peak,1) }}</text>@endforeach
<polyline points="{{ implode(' ',$points) }}" fill="none" stroke="#0875d4" stroke-width="2.5"/>
@foreach($values as $i=>$value)<circle cx="{{ 45+$i*540/max(1,count($values)-1) }}" cy="{{ 155-$value*130/$peak }}" r="3" fill="white" stroke="#0875d4"><title>Interval {{ $i+1 }} · {{ $value }} returns</title></circle>@endforeach
<text x="45" y="180" class="tpz-chart-axis">Period start</text><text x="585" y="180" class="tpz-chart-axis" text-anchor="end">Period end</text>
</svg>
<p class="tpz-sales-chart-note">12 equal intervals of the selected reporting period · {{ array_sum($values) }} records</p>
<details><summary>Recorded chart values</summary><table><thead><tr><th>Period interval</th><th>Returns</th></tr></thead><tbody>@foreach($trend['series'] as $v)<tr><td>{{ $loop->iteration }}</td><td>{{ $v }}</td></tr>@endforeach</tbody></table></details>
@else<p class="return-muted">Select a valid date range to show the trend.</p>@endif
</section>
<section class="tpz-sales-chart-card"><h2>Quality &amp; outcomes</h2><p class="return-muted">Selected return cohort · actual quantities</p>
@foreach($returnMetrics->skip(4) as $metric)<div class="return-kv"><a href="{{ $metric['url'] }}">{{ $metric['label'] }}</a><strong>{{ number_format($metric['records']??$metric['value']??0) }} <small class="return-muted">/ {{ number_format($metric['units']??0) }} units</small></strong></div>@endforeach
</section>
</div>
@endif
<section class="tpz-sales-chart-card mb-4"><h2>QC, claims &amp; repairs</h2><p class="return-muted mb-3">Records created in the selected period · QC inspections count records; stock queues count units. These datasets can differ.</p><div class="return-secondary">
@foreach($otherMetrics as $metric)<a href="{{ $metric['url'] }}" class="tpz-sales-kpi tpz-sales-kpi--{{ $metric['tone']??'blue' }}"><div class="tpz-sales-kpi-body"><span>{{ $metric['label'] }}</span><strong>{{ number_format($metric['value']??0) }}</strong></div></a>@endforeach
</div></section>
@if(\App\Filament\Resources\CustomerReturns\CustomerReturnResource::canViewAny())
@include('filament.pages.partials.recent-return-orders')
@endif
<details class="tpz-sales-chart-card mt-4"><summary>Operational queues · all dates <span class="return-muted">{{ $workspaceAttention->count() }} attention categories</span></summary>
@forelse($workspaceAttention as $alert)<a class="return-kv" href="{{ app(\App\Services\Navigation\WorkspaceDestination::class)->forUrl($alert['url']) }}"><span>{{ $alert['label'] }}</span><strong>{{ number_format($alert['count']??$alert['value']??0) }}</strong></a>@empty<p class="return-muted">No current attention items in your authorized scope.</p>@endforelse
</details>
