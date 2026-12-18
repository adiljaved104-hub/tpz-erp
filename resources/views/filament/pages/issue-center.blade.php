<x-filament-panels::page>
    @php
        $total = (int) $counts->sum();
        $active = (int) ($counts['open'] ?? 0) + (int) ($counts['investigating'] ?? 0) + (int) ($counts['reopened'] ?? 0);
        $resolved = (int) ($counts['resolved'] ?? 0) + (int) ($counts['confirmed'] ?? 0);
        $base = \App\Filament\Pages\IssueCenter::getUrl();
    @endphp

    <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white p-5 text-gray-950 shadow-sm dark:border-white/10 dark:bg-gray-900 dark:text-white">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-4">
                <div class="rounded-xl bg-violet-600 p-3 text-white"><x-filament::icon icon="heroicon-o-bug-ant" class="h-8 w-8" /></div>
                <div>
                    <h2 class="text-xl font-bold">{{ $owner ? 'ERP Issue Management Center' : 'My ERP Issues' }}</h2>
                    <p class="text-sm text-gray-600 dark:text-gray-300">Track, resolve and prevent ERP issues · System health · Workflow assurance</p>
                </div>
            </div>
            <div class="flex items-center gap-3"><form method="get"><label class="sr-only" for="issue-days">Chart date range</label><select id="issue-days" name="days" onchange="this.form.submit()" class="rounded-lg border-white/30 bg-blue-900 text-sm text-white">@foreach([7,30,90] as $range)<option value="{{ $range }}" @selected($days === $range)>Last {{ $range }} days</option>@endforeach</select></form><a href="{{ $base }}?new=1" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-600">+ New Issue</a></div>
        </div>
    </div>

    <nav aria-label="Issue Management sections" class="flex flex-wrap gap-2 border-b border-gray-200 pb-3 text-sm dark:border-white/10">
        @foreach(($owner ? ['overview'=>'Overview','issues'=>'All Issues','assigned'=>'My Assigned Issues','monitoring'=>'Monitoring & Alerts','health'=>'System Health','knowledge'=>'Knowledge Base','reports'=>'Reports','settings'=>'Settings'] : ['overview'=>'My Reports']) as $key=>$label)
            <a href="{{ $base }}?section={{ $key }}&days={{ $days }}" @class(['rounded-lg px-3 py-2 font-semibold', 'bg-blue-700 text-white'=>$section===$key, 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-200'=>$section!==$key])>{{ $label }}</a>
        @endforeach
    </nav>

    @if(session('status'))
        <div role="status" class="rounded-xl border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900 dark:border-emerald-700 dark:bg-emerald-950 dark:text-emerald-200">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div role="alert" class="rounded-xl border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:border-red-700 dark:bg-red-950 dark:text-red-200">
            <ul class="list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    @if(!$owner && $section === 'knowledge')
        @include('filament.pages.partials.issue-monitoring')
    @endif

    @if($showForm)
        <div class="fixed inset-0 z-50 flex justify-end" x-data x-trap.inert.noscroll="true" @keydown.escape.window="window.location.href = @js($base)">
        <a href="{{ $base }}" tabindex="-1" aria-label="Close issue reporting" class="absolute inset-0 bg-gray-950/50"></a>
        <aside role="dialog" aria-modal="true" aria-label="Report an ERP Issue" class="relative h-full w-full max-w-lg overflow-y-auto bg-white p-5 shadow-xl dark:bg-gray-900">
        <div class="mb-4 flex items-center justify-between rounded-xl bg-blue-800 p-4 text-white"><strong>Report an ERP Issue</strong><a href="{{ $base }}" aria-label="Close report form">✕</a></div>
        <x-filament::section heading="Report an ERP Issue" description="Your account and report time are recorded automatically. Screenshots are private.">
            <form method="post" action="{{ route('issues.store') }}" enctype="multipart/form-data" class="grid gap-3">
                @csrf
                <div><label for="issue-reporter" class="mb-1 block text-sm font-semibold">Employee</label><input id="issue-reporter" value="{{ auth()->user()->name }}" disabled class="w-full rounded-lg border border-gray-300 bg-gray-100 px-3 py-2 dark:border-white/20 dark:bg-white/5"></div>
                <div><label for="issue-category" class="mb-1 block text-sm font-semibold">Module / category *</label><select id="issue-category" name="category" required class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-gray-900 dark:border-white/20 dark:bg-gray-900 dark:text-gray-100">
                    <option value="">Select area</option>@foreach(\App\Services\Issues\IssueCatalog::MODULES as $key => $label)<option value="{{ $key }}" @selected(old('category') === $key)>{{ $label }}</option>@endforeach
                </select></div>
                <label class="block text-sm font-semibold">Issue Category *<select name="issue_category" required class="mt-1 w-full rounded-lg border-gray-300 bg-white text-gray-900 dark:border-white/20 dark:bg-gray-900 dark:text-gray-100">@foreach(\App\Services\Issues\IssueCatalog::CATEGORIES as $category)<option value="{{ $category }}" @selected(old('issue_category')===$category)>{{ ucwords(str_replace('_',' ',$category)) }}</option>@endforeach</select></label>
                <div><label for="issue-severity" class="mb-1 block text-sm font-semibold">Severity (optional)</label><select id="issue-severity" name="severity" class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-gray-900 dark:border-white/20 dark:bg-gray-900 dark:text-gray-100"><option value="">Not specified</option>@foreach(['low', 'medium', 'high', 'critical'] as $level)<option value="{{ $level }}" @selected(old('severity') === $level)>{{ ucfirst($level) }}</option>@endforeach</select></div>
                <div><label for="issue-screenshot" class="mb-1 block text-sm font-semibold">Screenshot (optional, up to 5 MB)</label><input id="issue-screenshot" type="file" name="screenshot" accept="image/png,image/jpeg,image/webp" class="w-full rounded-lg border border-dashed border-gray-400 bg-gray-50 p-3 text-sm dark:border-white/20 dark:bg-white/5"></div>
                <div class=""><label for="issue-description" class="mb-1 block text-sm font-semibold">Describe the issue *</label><textarea id="issue-description" name="description" required minlength="10" maxlength="5000" rows="3" class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-gray-900 dark:border-white/20 dark:bg-gray-900 dark:text-gray-100" placeholder="What happened, what did you expect, and how can it be repeated?">{{ old('description') }}</textarea></div>
                <div class="flex items-center gap-3 "><button type="submit" class="rounded-lg bg-blue-700 px-5 py-2 font-semibold text-white hover:bg-blue-600">Submit Issue</button><a href="{{ $base }}" class="text-sm text-gray-600 dark:text-gray-300">Cancel</a></div>
            </form>
        </x-filament::section>
        <p class="mt-4 text-xs text-gray-500">Account, module, release and time are recorded safely. Passwords, cookies, request payloads and configuration are never collected automatically. Screenshots are uploaded only when you choose a file.</p></aside>
        </div>
    @endif

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach([
            ['Total Issues', $total, 'blue'],
            [$owner ? 'Critical' : 'Open', $owner ? $critical : (int) ($counts['open'] ?? 0) + (int) ($counts['reopened'] ?? 0), 'red'],
            ['In Progress', (int) ($counts['investigating'] ?? 0), 'amber'],
            ['Resolved', $resolved, 'emerald'],
        ] as [$label, $value, $accent])
            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-white/10 dark:bg-gray-900" style="border-top:3px solid {{ ['blue'=>'#1685ff','red'=>'#ef4444','amber'=>'#f59e0b','emerald'=>'#10b981'][$accent] }}">
                <div class="flex items-center justify-between gap-2"><p class="text-sm text-gray-600 dark:text-gray-300">{{ $label }}</p><x-filament::icon :icon="['blue'=>'heroicon-o-square-3-stack-3d','red'=>'heroicon-o-exclamation-triangle','amber'=>'heroicon-o-arrow-path','emerald'=>'heroicon-o-check-circle'][$accent]" class="h-6 w-6" /></div>
                <p class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    @if($owner)
        @include('filament.pages.partials.issue-monitoring')
        @if(in_array($section,['overview','reports']))
        <p class="text-sm text-gray-600 dark:text-gray-300">Reopened events: <strong>{{ $reopenedEvents }}</strong> · Employee confirmed: <strong>{{ (int) ($counts['confirmed'] ?? 0) }}</strong> of <strong>{{ $resolved }}</strong> resolved reports.</p>
        <div class="grid gap-4 lg:grid-cols-2"><x-filament::section heading="Issues by Module">
            @if($categories->isEmpty())
                <p class="text-sm text-gray-500">No issue reports yet.</p>
            @else
                <div class="flex flex-wrap items-center gap-5">
                    <svg viewBox="0 0 120 120" role="img" aria-label="Issue distribution by module" class="h-36 w-36 shrink-0"><circle cx="60" cy="60" r="44" fill="none" stroke="#e5e7eb" stroke-width="18"/>@php($offset=0)@foreach($categories as $category=>$count)@php($portion=100*$count/max(1,$total))<circle cx="60" cy="60" r="44" fill="none" stroke="{{ ['#1685ff','#22c55e','#facc15','#a855f7','#fb923c','#94a3b8'][$loop->index%6] }}" stroke-width="18" pathLength="100" stroke-dasharray="{{ $portion }} {{ 100-$portion }}" stroke-dashoffset="{{ -$offset }}" transform="rotate(-90 60 60)"/>@php($offset+=$portion)@endforeach<text x="60" y="64" text-anchor="middle" fill="currentColor" font-size="22" font-weight="bold">{{ $total }}</text></svg><div class="flex-1 space-y-2">
                    @foreach($categories as $category => $count)
                        <a href="{{ $base }}?category={{ urlencode($category) }}" class="flex items-center justify-between rounded-xl border border-gray-200 bg-gray-50 p-3 text-sm dark:border-white/10 dark:bg-white/5"><span>{{ ucwords(str_replace('_', ' ', $category)) }}</span><strong>{{ $count }}</strong></a>
                    @endforeach
                </div></div>
            @endif
        </x-filament::section><x-filament::section heading="Reported vs Resolved · Last {{ $days }} Days">
            @php($maximum=max(1,collect($trend)->max('reported'),collect($trend)->max('resolved')))
            <div class="mb-2 flex gap-4 text-xs"><span class="text-blue-600">● Reported</span><span class="text-emerald-600">● Resolved</span></div>
            <svg viewBox="0 0 420 150" role="img" aria-label="Reported and resolved issues over the selected period" class="w-full"><path d="M10 5 V130 H410" stroke="#cbd5e1" fill="none"/>@foreach(['reported'=>'#1685ff','resolved'=>'#16a34a'] as $series=>$color)<polyline fill="none" stroke="{{ $color }}" stroke-width="2" points="@foreach($trend as $point){{ 10+$loop->index*400/max(1,count($trend)-1) }},{{ 130-120*$point[$series]/$maximum }} @endforeach"/>@endforeach</svg><div class="flex justify-between text-xs text-gray-500"><span>{{ $trend[0]['day'] ?? '' }}</span><span>{{ $trend[count($trend)-1]['day'] ?? '' }}</span></div>
        </x-filament::section></div>
        @endif
    @endif

    @if(in_array($section,['overview','issues','assigned','reports']))
    <x-filament::section heading="{{ $owner ? 'All Issues' : 'My Reports' }}">
        <form method="get" class="mb-4 flex flex-wrap gap-2"><label class="sr-only" for="issue-search">Search issues</label><input id="issue-search" name="search" maxlength="100" value="{{ request('search') }}" placeholder="Search reference or description" class="rounded-lg border-gray-300 bg-white text-sm dark:bg-gray-900"><select name="source" aria-label="Report source" class="rounded-lg border-gray-300 bg-white text-sm dark:bg-gray-900"><option value="">All sources</option><option value="manual" @selected(request('source')==='manual')>Manual</option><option value="automatic" @selected(request('source')==='automatic')>Automatic</option></select><button class="rounded-lg bg-blue-700 px-4 text-sm text-white">Filter</button></form>
        <div class="mb-4 flex flex-wrap gap-2">
            @foreach(['' => 'All', 'open' => 'Open', 'investigating' => 'In Progress', 'resolved' => 'Awaiting Confirmation', 'reopened' => 'Reopened', 'confirmed' => 'Confirmed'] as $key => $label)
                <a href="{{ $base }}{{ $key === '' ? '' : '?status='.$key }}" @class(['rounded-lg px-3 py-2 text-sm font-semibold', 'bg-blue-700 text-white' => request('status', '') === $key, 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-200' => request('status', '') !== $key])>{{ $label }}</a>
            @endforeach
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[800px] text-left text-sm">
                <thead class="bg-blue-50 text-blue-950 dark:bg-blue-950 dark:text-blue-100"><tr><th class="p-3">Reference</th><th class="p-3">Issue</th><th class="p-3">Module</th>@if($owner)<th class="p-3">Reported By</th>@endif<th class="p-3">Priority</th><th class="p-3">Status</th><th class="p-3">Source</th><th class="p-3">Assignee</th><th class="p-3">Occurrences</th><th class="p-3">Deadline</th><th class="p-3">Reported On</th><th class="p-3">Action</th></tr></thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @forelse($rows as $row)
                        <tr class="hover:bg-gray-50 dark:hover:bg-white/5"><td class="p-3 font-mono text-xs">{{ substr($row->reference, 0, 8) }}</td><td class="max-w-xs truncate p-3 font-medium">{{ \Illuminate\Support\Str::limit($row->description, 70) }}</td><td class="p-3">{{ ucfirst($row->category) }}</td>@if($owner)<td class="p-3">{{ $row->reporter?->name }}</td>@endif<td class="p-3"><span @class(['rounded-full px-2 py-1 text-xs font-semibold', 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-100' => in_array($row->priority, ['high', 'critical']), 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-100' => $row->priority === 'normal', 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-100' => $row->priority === 'low'])>{{ ucfirst($row->priority) }}</span></td><td class="p-3"><span @class(['rounded-full px-2 py-1 text-xs font-semibold', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100' => in_array($row->status, ['resolved', 'confirmed']), 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-100' => $row->status === 'investigating', 'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-100' => in_array($row->status, ['open', 'reopened'])])>{{ ucwords($row->status) }}</span></td><td class="p-3">{{ ucfirst($row->source ?? 'manual') }}</td><td class="p-3">{{ $row->assignee?->name ?? 'Unassigned' }}</td><td class="p-3">{{ $row->occurrence_count ?? 1 }}</td><td class="p-3">{{ $row->due_at?->format('d M Y H:i') ?? '—' }}</td><td class="p-3">{{ $row->created_at?->format('d M Y, H:i') }}</td><td class="p-3"><a class="font-semibold text-blue-700 hover:underline dark:text-blue-300" href="{{ $base }}?issue={{ $row->id }}">View</a></td></tr>
                    @empty
                        <tr><td colspan="8" class="p-6 text-center text-gray-500">No issues match this view.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $rows->links() }}</div>
    </x-filament::section>
    @endif

    @if($selected)
        @include('filament.pages.partials.issue-evidence')
        <x-filament::section heading="Issue Detail · {{ substr($selected->reference, 0, 8) }}">
            <div class="grid gap-5 lg:grid-cols-3">
                <div class="space-y-2 text-sm"><p><strong>Reported by:</strong> {{ $selected->reporter?->name }}</p><p><strong>Reported:</strong> {{ $selected->created_at?->format('d M Y, H:i') }}</p><p><strong>Module:</strong> {{ ucfirst($selected->category) }}</p><p><strong>Severity:</strong> {{ ucfirst($selected->severity ?? 'Not specified') }}</p><p><strong>Page:</strong> {{ $selected->page ?? 'Unavailable' }}</p><p><strong>Release:</strong> {{ $selected->release ?? 'Unavailable' }}</p></div>
                <div class="space-y-3 lg:col-span-2"><p class="whitespace-pre-wrap rounded-xl bg-gray-50 p-4 text-sm dark:bg-white/5">{{ $selected->description }}</p>
                    @foreach($selected->attachments as $attachment)<a target="_blank" rel="noopener" class="text-sm font-semibold text-blue-700 underline dark:text-blue-300" href="{{ route('issues.attachment', $attachment) }}">View private screenshot</a>@endforeach
                </div>
            </div>
            <div class="mt-6 grid gap-5 lg:grid-cols-2">
                <div><h3 class="mb-3 font-bold">History & comments</h3><ol class="space-y-3">@foreach($selected->events as $event)<li class="rounded-xl border border-gray-200 p-3 text-sm dark:border-white/10"><div class="flex justify-between gap-2"><strong>{{ ucfirst($event->type) }} · {{ $event->actor?->name }}</strong><span class="text-gray-500">{{ $event->created_at?->format('d M Y, H:i') }}</span></div>@if($event->from_status || $event->to_status)<p class="text-gray-500">{{ $event->from_status }} → {{ $event->to_status }}</p>@endif@if($event->body)<p class="mt-2 whitespace-pre-wrap">{{ $event->body }}</p>@endif</li>@endforeach</ol>
                    <form method="post" action="{{ route('issues.comment', $selected) }}" class="mt-4 space-y-2">@csrf<label for="issue-comment" class="block text-sm font-semibold">Add follow-up</label><textarea id="issue-comment" name="body" required minlength="2" maxlength="5000" rows="3" class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-gray-900 dark:border-white/20 dark:bg-gray-900 dark:text-gray-100"></textarea><button class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white">Post Comment</button></form>
                </div>
                <div class="space-y-5">
                    @if($owner)
                        <form method="post" action="{{ route('issues.update', $selected) }}" class="space-y-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">@csrf @method('PATCH')
                            <h3 class="font-bold">Manage Issue</h3>
                            <label class="block text-sm">Status<select name="status" required class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-gray-900 dark:border-white/20 dark:bg-gray-900 dark:text-gray-100">@foreach(['open', 'investigating', 'resolved', 'reopened', 'confirmed'] as $status)<option value="{{ $status }}" @selected($selected->status === $status)>{{ ucwords($status) }}</option>@endforeach</select></label>
                            <label class="block text-sm">Priority<select name="priority" required class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-gray-900 dark:border-white/20 dark:bg-gray-900 dark:text-gray-100">@foreach(['low', 'normal', 'high', 'critical'] as $priority)<option value="{{ $priority }}" @selected($selected->priority === $priority)>{{ ucfirst($priority) }}</option>@endforeach</select></label>
                            <label class="block text-sm">Assignee<select name="assigned_user_id" class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-gray-900 dark:border-white/20 dark:bg-gray-900 dark:text-gray-100"><option value="">Unassigned</option>@foreach($assignees as $assignee)<option value="{{ $assignee->id }}" @selected($selected->assigned_user_id === $assignee->id)>{{ $assignee->name }}</option>@endforeach</select></label>
                            <label class="block text-sm">Resolution note (required when resolving)<textarea name="resolution" maxlength="5000" rows="3" class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-gray-900 dark:border-white/20 dark:bg-gray-900 dark:text-gray-100"></textarea></label>
                            <label class="block text-sm">Resolution deadline<input type="datetime-local" name="due_at" value="{{ $selected->due_at?->format('Y-m-d\TH:i') }}" class="mt-1 w-full rounded-lg border-gray-300 bg-white dark:bg-gray-900"></label><label class="block text-sm">Fix / GitHub / Release reference<input name="fix_reference" maxlength="255" value="{{ $selected->fix_reference }}" class="mt-1 w-full rounded-lg border-gray-300 bg-white dark:bg-gray-900"></label>
                            <button class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white">Save Changes</button>
                        </form>
                    @endif
                    @if($selected->reporter_user_id === auth()->id() && $selected->status === 'resolved')
                        <div class="rounded-xl border border-emerald-300 p-4 dark:border-emerald-700"><h3 class="mb-2 font-bold">Confirm Resolution</h3><p class="mb-3 text-sm">Please confirm whether the issue is fixed.</p><div class="flex gap-2"><form method="post" action="{{ route('issues.confirm', $selected) }}">@csrf<input type="hidden" name="fixed" value="1"><button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white">Fixed</button></form><form method="post" action="{{ route('issues.confirm', $selected) }}">@csrf<input type="hidden" name="fixed" value="0"><button class="rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white">Still Broken</button></form></div></div>
                    @endif
                </div>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
