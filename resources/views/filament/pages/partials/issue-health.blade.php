@php
    $core=$health->filter(fn($check)=>!str_starts_with($check->check_key,'workflow.'));
    if($section==='overview'){$core=$core->whereIn('check_key',['application','database','workers','scheduler']);}
    $alerts=$history->whereIn('status',['warning','critical']);
@endphp
<x-filament::section heading="System Health & Monitoring">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2 text-xs"><p class="text-gray-500">{{ ($settings['enabled']??false)?'Monitoring enabled':'Monitoring disabled' }} · Missing and stale observations are Unknown.</p>@if($section==='overview')<a class="font-semibold text-blue-600" href="{{ $base }}?section=health">View all health checks →</a>@endif</div>
    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">@forelse($core as $check)
        @php
$state=$check->checked_at->lessThan(now()->subMinutes(2*($settings['interval_minutes']??5)))?'unknown':$check->status;
@endphp

        <article class="rounded-xl border border-gray-200 p-3 dark:border-gray-800"><div class="flex items-center justify-between gap-2"><h3 class="text-xs font-semibold">{{ ucwords(str_replace('_',' ',$check->check_key)) }}</h3><x-filament::badge :color="match($state){'healthy'=>'success','warning'=>'warning','critical'=>'danger',default=>'gray'}">{{ ucfirst($state) }}</x-filament::badge></div><p class="mt-2 text-xs text-gray-500">{{ $check->summary }}</p><time class="mt-2 block text-xs text-gray-400">Checked {{ $check->checked_at->format('d M H:i') }}{{ $check->duration_ms!==null?' · '.$check->duration_ms.' ms':'' }}</time></article>
    @empty<div class="col-span-full rounded-lg bg-gray-50 p-4 text-sm text-gray-500 dark:bg-gray-800">Unknown — no monitoring observations recorded yet.</div>@endforelse</div>
</x-filament::section>
@if(in_array($section,['health','monitoring']))
    <div class="grid gap-4 lg:grid-cols-2"><x-filament::section heading="Recent Alerts"><ul class="space-y-2">@forelse($alerts->take(10) as $check)<li class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs dark:border-amber-900 dark:bg-amber-950/30"><strong>{{ ucwords(str_replace(['.','_'],' ',$check->check_key)) }}</strong><span class="float-right">{{ $check->checked_at->format('d M H:i') }}</span><p class="mt-1">{{ $check->summary }}</p></li>@empty<li class="text-sm text-gray-500">No warning or critical observations in recent history. This is not a system-wide certification.</li>@endforelse</ul></x-filament::section><x-filament::section heading="Read-only Workflow Assurance"><ul class="space-y-2">@forelse($health->filter(fn($check)=>str_starts_with($check->check_key,'workflow.')) as $check)<li class="rounded-lg bg-gray-50 p-3 text-xs dark:bg-gray-800"><div class="flex justify-between"><strong>{{ ucwords(str_replace('_',' ',substr($check->check_key,9))) }}</strong><span>{{ ucfirst($check->status) }}</span></div><p class="mt-1 text-gray-500">{{ $check->summary }}</p></li>@empty<li class="text-sm text-gray-500">No workflow checks recorded. Operational records are never changed automatically.</li>@endforelse</ul></x-filament::section></div>
    <x-filament::section heading="Check History"><div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-gray-50 dark:bg-gray-800"><tr><th class="p-2">Time</th><th class="p-2">Check</th><th class="p-2">Status</th><th class="p-2">Observation</th></tr></thead><tbody class="divide-y divide-gray-100 dark:divide-gray-800">@foreach($history as $check)<tr><td class="whitespace-nowrap p-2">{{ $check->checked_at->format('d M H:i:s') }}</td><td class="p-2">{{ $check->check_key }}</td><td class="p-2">{{ ucfirst($check->status) }}</td><td class="p-2 text-gray-500">{{ $check->summary }}</td></tr>@endforeach</tbody></table></div></x-filament::section>
@endif
