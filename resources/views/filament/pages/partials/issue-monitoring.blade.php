<div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
    @foreach(['Overdue Issues'=>$metrics['overdue'],'Recurring Issues'=>$metrics['recurring'],'Average Resolution · Hours'=>$metrics['average_hours'] ?? '—','Employee Confirmation'=>$metrics['confirmation_rate'] === null ? '—' : $metrics['confirmation_rate'].'%'] as $label=>$value)
        <div class="rounded-xl border border-blue-100 bg-blue-50 p-4 dark:border-blue-900 dark:bg-blue-950"><p class="text-xs text-gray-600 dark:text-gray-300">{{ $label }}</p><strong class="mt-1 block text-xl">{{ $value }}</strong></div>
    @endforeach
</div>
<p class="text-xs text-gray-500">Lifetime totals. Resolution averages and confirmation rates use the latest 1,000 resolved reports; blank metrics have no qualifying data.</p>

@if(in_array($section,['overview','reports']))
<div class="grid gap-4 md:grid-cols-2">
    <x-filament::section heading="Issue Severity · Last {{ $days }} Days"><div class="space-y-2">@forelse($severityCounts as $severity=>$count)<div class="flex justify-between rounded-lg bg-gray-50 p-2 text-sm dark:bg-white/5"><span>{{ ucfirst($severity ?: 'Unspecified') }}</span><strong>{{ $count }}</strong></div>@empty<p class="text-sm text-gray-500">No reports in this period.</p>@endforelse</div></x-filament::section>
    <x-filament::section heading="Report Sources · Last {{ $days }} Days"><div class="space-y-2">@forelse($sourceCounts as $source=>$count)<div class="flex justify-between rounded-lg bg-gray-50 p-2 text-sm dark:bg-white/5"><span>{{ ucfirst($source) }}</span><strong>{{ $count }}</strong></div>@empty<p class="text-sm text-gray-500">No reports in this period.</p>@endforelse</div><p class="mt-3 text-xs text-gray-500">Recurring reports retain the same reference and collect occurrence evidence.</p></x-filament::section>
</div>
@endif

@if(in_array($section,['overview','health','monitoring']))
<x-filament::section heading="System Health & Monitoring">
    <p class="mb-3 text-xs text-gray-500">{{ ($settings['enabled'] ?? false) ? 'Monitoring enabled' : 'Monitoring disabled' }} · Missing or stale observations are Unknown. A successful CLI bootstrap does not prove public HTTP availability.</p>
    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        @forelse($health as $check)
            @php($state=$check->checked_at->lessThan(now()->subMinutes(2*($settings['interval_minutes'] ?? 5))) ? 'unknown' : $check->status)
            <div class="rounded-xl border border-gray-200 p-3 dark:border-white/10"><div class="flex justify-between gap-2 text-sm font-semibold"><span>{{ ucwords(str_replace(['.','_'],' ',$check->check_key)) }}</span><span style="color:{{ ['healthy'=>'#16a34a','warning'=>'#d97706','critical'=>'#dc2626','unknown'=>'#64748b'][$state] }}">● {{ ucfirst($state) }}</span></div><p class="mt-2 text-xs text-gray-500">{{ $check->summary }}</p><p class="mt-1 text-xs text-gray-500">{{ $check->checked_at->format('d M Y H:i') }}{{ $check->duration_ms !== null ? ' · '.$check->duration_ms.' ms' : '' }}</p></div>
        @empty<p class="text-sm text-gray-500">Unknown — no monitoring observations recorded yet.</p>@endforelse
    </div>
    @if(in_array($section,['health','monitoring']))<h3 class="mt-5 font-semibold">Recent check history</h3><div class="mt-2 max-h-72 space-y-2 overflow-y-auto">@foreach($history as $check)<p class="rounded-lg bg-gray-50 p-2 text-xs dark:bg-white/5">{{ $check->checked_at->format('d M H:i') }} · {{ $check->check_key }} · {{ ucfirst($check->status) }} — {{ $check->summary }}</p>@endforeach</div>@endif
</x-filament::section>
@endif

@if($section==='knowledge')
<x-filament::section heading="Verified Issue Knowledge Base">
    <form method="get" class="mb-4 flex gap-2"><input type="hidden" name="section" value="knowledge"><label class="sr-only" for="knowledge-search">Search verified solutions</label><input id="knowledge-search" name="search" maxlength="100" value="{{ request('search') }}" placeholder="Search verified solutions" class="w-full rounded-lg border-gray-300 bg-white dark:bg-gray-900"><button class="rounded-lg bg-blue-700 px-4 text-white">Search</button></form>
    @forelse($solutions ?? [] as $solution)<article class="mb-3 rounded-xl border border-emerald-200 p-4 dark:border-emerald-900"><div class="flex justify-between gap-3"><h3 class="font-semibold">{{ $solution->title }}</h3><span class="text-xs text-emerald-600">Verified {{ $solution->verified_at->format('d M Y') }}</span></div><p class="mt-2 whitespace-pre-wrap text-sm"><strong>Root cause:</strong> {{ $solution->root_cause }}</p><p class="mt-2 whitespace-pre-wrap text-sm"><strong>Resolution:</strong> {{ $solution->resolution }}</p><p class="mt-2 whitespace-pre-wrap text-xs text-gray-500">Validation: {{ $solution->validation_reference }} · Release: {{ $solution->release_reference ?? 'Not recorded' }}</p><a href="{{ $base }}?issue={{ $solution->issue_report_id }}" class="mt-2 block text-sm text-blue-600">View issue and confirmation history</a></article>@empty<p class="text-sm text-gray-500">No verified solutions match. AI recommendations do not become verified solutions automatically.</p>@endforelse
    @if($solutions){{ $solutions->links() }}@endif
</x-filament::section>
@endif

@if($section==='settings')
<x-filament::section heading="Monitoring & Escalation Settings">
    <form method="post" action="{{ route('issues.settings') }}" class="grid gap-4 sm:grid-cols-2">@csrf
        @foreach(['enabled'=>'Enable monitoring','workflow_enabled'=>'Enable read-only workflow assurance'] as $key=>$label)<label class="flex items-center gap-2 text-sm"><input type="hidden" name="{{ $key }}" value="0"><input type="checkbox" name="{{ $key }}" value="1" @checked($settings[$key] ?? false)>{{ $label }}</label>@endforeach
        @foreach(['interval_minutes'=>['Check interval (minutes)',5,60],'slow_database_ms'=>['Slow database threshold (ms)',100,30000],'disk_warning_percent'=>['Disk warning (%)',50,95],'disk_critical_percent'=>['Disk critical (%)',51,99],'heartbeat_minutes'=>['Heartbeat overdue (minutes)',3,60],'cooldown_minutes'=>['Notification cooldown (minutes)',5,1440],'resolution_hours'=>['Default resolution deadline (hours)',1,720],'batch_size'=>['Records per workflow batch',10,250]] as $key=>[$label,$min,$max])<label class="text-sm">{{ $label }}<input type="number" name="{{ $key }}" min="{{ $min }}" max="{{ $max }}" required value="{{ old($key,$settings[$key] ?? $min) }}" class="mt-1 w-full rounded-lg border-gray-300 bg-white dark:bg-gray-900"></label>@endforeach
        <p class="text-xs text-gray-500 sm:col-span-2">Automatic issue capture remains separately controlled by the release configuration. Notifications respect the ERP notification rules. Workflow assurance never adjusts operational records.</p>
        <button class="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white">Save Settings</button>
    </form>
</x-filament::section>
@endif
