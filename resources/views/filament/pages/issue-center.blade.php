<x-filament-panels::page class="!gap-4">
    @php
        $base = \App\Filament\Pages\IssueCenter::getUrl();
        $total = (int) $counts->sum();
        $resolved = (int) ($counts['resolved'] ?? 0) + (int) ($counts['confirmed'] ?? 0);
        $palette = ['#1685ff','#22c55e','#facc15','#a855f7','#fb923c','#94a3b8'];
    @endphp
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex min-w-0 items-center gap-3"><span class="rounded-xl bg-violet-600 p-3 text-white"><x-filament::icon icon="heroicon-o-bug-ant" class="h-7 w-7" /></span><div><h1 class="text-xl font-bold tracking-tight text-gray-950 dark:text-white">{{ $selected ? $selected->display_reference : ($owner ? 'ERP Issue Management Center' : 'My ERP Issues') }}</h1><p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $selected ? 'Issue detail · Evidence, resolution and confirmation' : 'Track, resolve and prevent ERP issues · System health · Workflow assurance' }}</p></div></div>
        <div class="flex items-center gap-2">@if(in_array($section,['overview','reports']))<form method="get" class="flex items-center gap-2"><input type="hidden" name="section" value="{{ $section }}"><label for="issue-range" class="sr-only">Analytics date range</label><select id="issue-range" name="days" class="rounded-lg border-gray-300 bg-white py-2 text-sm dark:border-gray-700 dark:bg-gray-900">@foreach([7,30,90] as $range)<option value="{{ $range }}" @selected($days===$range)>Last {{ $range }} days</option>@endforeach</select><x-filament::button type="submit" color="gray" size="sm">Apply</x-filament::button></form>@endif<x-filament::button tag="a" :href="$base.'?new=1'" icon="heroicon-o-plus" size="sm">New Issue</x-filament::button></div>
    </header>
    <nav aria-label="Issue Management workspaces" class="flex gap-1 overflow-x-auto border-b border-gray-200 pb-2 text-sm dark:border-gray-800">@foreach(($owner ? ['overview'=>'Overview','issues'=>'All Issues','assigned'=>'My Assigned','monitoring'=>'Monitoring & Alerts','health'=>'System Health','knowledge'=>'Knowledge Base','reports'=>'Reports','settings'=>'Settings'] : ['overview'=>'My Reports']) as $key=>$label)<a href="{{ $base }}?section={{ $key }}" @if($section===$key) aria-current="page" @endif @class(['shrink-0 rounded-lg px-3 py-2 font-medium','bg-blue-50 text-blue-700 dark:bg-blue-950 dark:text-blue-200'=>$section===$key,'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800'=>$section!==$key])>{{ $label }}</a>@endforeach @if($selected)<span aria-current="page" class="shrink-0 rounded-lg bg-blue-50 px-3 py-2 font-medium text-blue-700 dark:bg-blue-950 dark:text-blue-200">{{ $selected->display_reference }}</span>@endif</nav>
    @if(session('status'))<div role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">{{ session('status') }}</div>@endif
    @if($errors->any() && !$errors->has('issueAnalysis') && !$errors->has('ai'))<div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200"><ul class="list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if($showForm) @include('filament.pages.partials.issue-report-form') @endif
    @if($section==='overview')
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">@foreach([
            ['Total Issues',$total,'heroicon-o-square-3-stack-3d','bg-blue-50 border-blue-200 text-blue-700 dark:bg-blue-950/40 dark:border-blue-900 dark:text-blue-200'],
            [$owner?'Critical':'Open',$owner?$critical:(int)($counts['open']??0)+(int)($counts['reopened']??0),'heroicon-o-exclamation-triangle','bg-red-50 border-red-200 text-red-700 dark:bg-red-950/40 dark:border-red-900 dark:text-red-200'],
            ['In Progress',(int)($counts['investigating']??0),'heroicon-o-arrow-path','bg-amber-50 border-amber-200 text-amber-700 dark:bg-amber-950/40 dark:border-amber-900 dark:text-amber-200'],
            ['Resolved',$resolved,'heroicon-o-check-circle','bg-emerald-50 border-emerald-200 text-emerald-700 dark:bg-emerald-950/40 dark:border-emerald-900 dark:text-emerald-200']
        ] as [$label,$value,$icon,$color])<div class="flex items-start gap-3 rounded-xl border p-4 {{ $color }}"><span class="rounded-full bg-white/70 p-2 dark:bg-white/5"><x-filament::icon :icon="$icon" class="h-7 w-7" /></span><div><p class="text-xs font-semibold text-gray-700 dark:text-gray-300">{{ $label }}</p><p class="mt-0.5 text-2xl font-bold text-gray-950 dark:text-white">{{ $value }}</p><p class="mt-1 text-xs">@if($label==='Total Issues' && $comparison!==null){{ $comparison>0?'+':'' }}{{ $comparison }}% vs previous {{ $days }} days @elseif($label==='Critical')Requires immediate attention @else Last {{ $days }} days @endif</p></div></div>@endforeach</div>
        <div class="grid gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm sm:grid-cols-4 dark:border-gray-800 dark:bg-gray-900">@foreach(['Overdue'=>$metrics['overdue'],'Recurring'=>$metrics['recurring'],'Avg resolution'=>$metrics['average_hours']===null?'—':$metrics['average_hours'].' h','Employee confirmation'=>$metrics['confirmation_rate']===null?'—':$metrics['confirmation_rate'].'%'] as $label=>$value)<div><span class="text-xs text-gray-500">{{ $label }}</span><strong class="ml-2">{{ $value }}</strong></div>@endforeach</div>
        @if($owner) @include('filament.pages.partials.issue-charts') @endif
        @include('filament.pages.partials.issue-table')
        @if($owner) @include('filament.pages.partials.issue-health') @endif
        @include('filament.pages.partials.issue-workflow')
    @elseif(in_array($section,['issues','assigned']))
        @include('filament.pages.partials.issue-table')
    @elseif(in_array($section,['health','monitoring']) && $owner)
        @include('filament.pages.partials.issue-health')
    @elseif($section==='reports' && $owner)
        @include('filament.pages.partials.issue-charts')
    @elseif($section==='settings' && $owner)
        @include('filament.pages.partials.issue-settings')
    @elseif($section==='knowledge')
        @include('filament.pages.partials.issue-knowledge')
    @elseif($section==='detail' && $selected)
        @include('filament.pages.partials.issue-detail')
        @include('filament.pages.partials.issue-evidence')
        @include('filament.pages.partials.issue-workflow')
    @endif
</x-filament-panels::page>
