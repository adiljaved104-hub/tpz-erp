<div class="grid gap-4 lg:grid-cols-2">
    <x-filament::section heading="Issues by Module">
        @if($total===0)<p class="py-6 text-center text-sm text-gray-500">No reported issues in the selected period.</p>@else
        <div class="flex flex-wrap items-center gap-5"><svg viewBox="0 0 120 120" role="img" aria-label="Issue distribution by module" class="h-36 w-36 shrink-0"><circle cx="60" cy="60" r="44" fill="none" stroke="#e5e7eb" stroke-width="18"/>@php
$offset=0;
@endphp
@foreach($categories as $module=>$count)@php
$percent=100*$count/$total;
@endphp
<circle cx="60" cy="60" r="44" fill="none" stroke="{{ $palette[$loop->index%count($palette)] }}" stroke-width="18" pathLength="100" stroke-dasharray="{{ $percent }} {{ 100-$percent }}" stroke-dashoffset="{{ -$offset }}" transform="rotate(-90 60 60)"><title>{{ \App\Services\Issues\IssueCatalog::MODULES[$module] ?? $module }}: {{ $count }} issues ({{ round($percent) }}%)</title></circle>@php
$offset+=$percent;
@endphp
@endforeach<text x="60" y="60" text-anchor="middle" fill="currentColor" font-size="22" font-weight="bold">{{ $total }}</text><text x="60" y="75" text-anchor="middle" fill="currentColor" font-size="9">Issues</text></svg><ul class="max-h-44 flex-1 space-y-2 overflow-y-auto text-xs">@foreach($categories as $module=>$count)<li><a href="{{ $base }}?section=issues&category={{ urlencode($module) }}" class="flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-full" style="background:{{ $palette[$loop->index%count($palette)] }}"></span><span class="flex-1">{{ \App\Services\Issues\IssueCatalog::MODULES[$module] ?? ucwords($module) }}</span><strong>{{ $count }}</strong><span class="text-gray-500">({{ round(100*$count/$total) }}%)</span></a></li>@endforeach</ul></div>
        @endif
    </x-filament::section>
    <x-filament::section heading="Issue Trend">
        @php
            $maximum=max(4,(int)ceil(max(collect($trend)->max('reported')??0,collect($trend)->max('resolved')??0)/4)*4);
            $points=[];foreach(['reported','resolved'] as $series){$points[$series]=collect($trend)->map(fn($p,$i)=>(35+$i*365/max(1,count($trend)-1)).','.(130-115*$p[$series]/$maximum))->implode(' ');}
        @endphp
        <div class="mb-1 flex justify-between gap-3 text-xs"><span class="text-gray-500">Last {{ $days }} days · Daily counts</span><span><span class="mr-3 text-blue-600">● Reported</span><span class="text-emerald-600">● Resolved</span></span></div>
        <svg viewBox="0 0 420 155" role="img" aria-label="Daily reported issues and resolution events" class="w-full text-gray-500 dark:text-gray-400">@for($tick=0;$tick<=4;$tick++)<path d="M35 {{ 130-$tick*115/4 }} H400" stroke="currentColor" opacity="0.12"/><text x="27" y="{{ 133-$tick*115/4 }}" text-anchor="end" font-size="8" fill="currentColor">{{ $tick*$maximum/4 }}</text>@endfor @foreach(['reported'=>'#1685ff','resolved'=>'#16a34a'] as $series=>$color)<polyline points="{{ $points[$series] }}" fill="none" stroke="{{ $color }}" stroke-width="2"/>@foreach($trend as $point)<circle tabindex="0" cx="{{ 35+$loop->index*365/max(1,count($trend)-1) }}" cy="{{ 130-115*$point[$series]/$maximum }}" r="2.5" fill="{{ $color }}"><title>{{ $point['day'] }} · {{ ucfirst($series) }}: {{ $point[$series] }}</title></circle>@endforeach @endforeach<text x="35" y="148" font-size="8" fill="currentColor">{{ $trend[0]['day'] ?? '' }}</text><text x="400" y="148" text-anchor="end" font-size="8" fill="currentColor">{{ $trend[count($trend)-1]['day'] ?? '' }}</text></svg>
        <p class="text-xs text-gray-500">Resolutions use recorded lifecycle events, preserving earlier fixes after reopening.</p>
    </x-filament::section>
</div>
@if($section==='reports')
    <div class="grid gap-4 lg:grid-cols-2">@foreach(['Severity'=>$severityCounts,'Report Source'=>$sourceCounts] as $heading=>$distribution)<x-filament::section :heading="$heading"><ul class="space-y-3">@forelse($distribution as $label=>$count)@php
$percent=round(100*$count/max(1,$distribution->sum()));
@endphp
<li><div class="mb-1 flex justify-between text-xs"><span>{{ $label?ucfirst($label):'Not specified' }}</span><strong>{{ $count }} · {{ $percent }}%</strong></div><div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800" role="img" aria-label="{{ $label }}: {{ $percent }} percent"><div class="h-2 rounded-full bg-blue-500" style="width:{{ $percent }}%" title="{{ $count }} reports ({{ $percent }}%)"></div></div></li>@empty<li class="text-sm text-gray-500">No data in this period.</li>@endforelse</ul></x-filament::section>@endforeach</div>
    <x-filament::section heading="Recurring Issues"><ul class="divide-y divide-gray-100 text-sm dark:divide-gray-800">@forelse($recurrences as $report)<li class="flex items-center justify-between gap-3 py-2"><a class="text-blue-600" href="{{ $base }}?issue={{ $report->id }}">{{ $report->display_reference }} · {{ \Illuminate\Support\Str::limit($report->description,70) }}</a><strong>{{ $report->occurrence_count }} occurrences</strong></li>@empty<li class="text-gray-500">No recurring issues in this period.</li>@endforelse</ul></x-filament::section>
@endif
