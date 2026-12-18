<div class="mt-5 grid gap-4 lg:grid-cols-2">
    <x-filament::section heading="Diagnostic & Occurrence Evidence">
        <p class="text-xs text-gray-500">{{ ucfirst($selected->source ?? 'manual') }} · {{ $selected->occurrence_count ?? 1 }} occurrence(s) · First: {{ $selected->first_occurred_at?->format('d M Y H:i') ?? $selected->created_at->format('d M Y H:i') }} · Last: {{ $selected->last_occurred_at?->format('d M Y H:i') ?? '—' }}</p>
        <div class="mt-3 max-h-60 space-y-2 overflow-y-auto">@forelse($occurrences as $occurrence)<div class="rounded-lg bg-gray-50 p-2 text-xs dark:bg-white/5"><p>{{ $occurrence->created_at }} · {{ $occurrence->classification }} · {{ $occurrence->operation }}</p><p class="break-all text-gray-500">Correlation: {{ $occurrence->correlation_reference }} · {{ $occurrence->environment }} · {{ $occurrence->release ?? 'Release unknown' }}</p></div>@empty<p class="text-xs text-gray-500">No automatic occurrences recorded.</p>@endforelse</div>
        <h4 class="mt-4 text-sm font-semibold">Related issues in this module</h4>@foreach($related as $relation)<a class="mt-1 block text-sm text-blue-600" href="{{ $base }}?issue={{ $relation->id }}">{{ substr($relation->reference,0,8) }} · {{ \Illuminate\Support\Str::limit($relation->description,70) }}</a>@endforeach
        <p class="mt-3 break-all text-xs text-gray-500">Fix / GitHub / release reference: {{ $selected->fix_reference ?? 'Not recorded' }}</p>
        @if($owner)<a href="{{ route('issues.technical-report',$selected) }}" class="mt-3 block text-sm font-semibold text-blue-600">Download GitHub / Codex technical report (no AI)</a>@endif
    </x-filament::section>
    @if($canAnalyze)
        <x-filament::section heading="On-demand AI Recommendations">
            <p class="mb-3 text-xs text-gray-500">Explicit requests only. Recommendations are unverified. Screenshots and other ERP records are excluded. Existing AI budgets and issue rate limits apply.</p>
            <form method="post" action="{{ route('issues.analyze',$selected) }}" class="flex flex-wrap gap-2">@csrf<select name="action" aria-label="AI analysis action" class="rounded-lg border-gray-300 bg-white text-sm dark:bg-gray-900">@foreach(['analyze'=>'Analyze with AI','root_cause'=>'Suggest Root Cause','resolution'=>'Recommend Resolution','codex_instructions'=>'Generate Codex Fix Instructions'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select><button class="rounded-lg bg-blue-700 px-3 py-2 text-sm text-white">Request Analysis</button></form>
            <a href="{{ $base }}?section=knowledge&category={{ $selected->category }}" class="mt-3 block text-sm text-blue-600">Retrieve previously verified solutions without AI</a>
            @foreach($analyses as $analysis)<article class="mt-4 rounded-xl border border-purple-200 p-3 dark:border-purple-900"><p class="text-xs font-semibold text-purple-600">Unverified AI recommendation · {{ $analysis->action }} · {{ $analysis->created_at }}</p><p class="mt-2 whitespace-pre-wrap text-sm">{{ $analysis->analysis }}</p><p class="mt-2 text-xs text-gray-500">Requester #{{ $analysis->requested_by_user_id }} · Usage reference: {{ $analysis->ai_assistant_message_id ?? 'Unavailable' }}@if($analysis->usage ?? null) · Tokens: {{ $analysis->usage->input_tokens }} in / {{ $analysis->usage->output_tokens }} out · Estimated AI cost: USD {{ $analysis->usage->estimated_cost_usd }}@endif</p></article>@endforeach
        </x-filament::section>
    @endif
</div>
@if($owner && in_array($selected->status,['resolved','confirmed']))
    <x-filament::section heading="Verify a Resolution for the Knowledge Base">
        <form method="post" action="{{ route('issues.verify-solution',$selected) }}" class="grid gap-3 md:grid-cols-2">@csrf
            <label class="text-sm">Solution title<input name="title" required minlength="5" maxlength="160" class="mt-1 w-full rounded-lg border-gray-300 bg-white dark:bg-gray-900"></label>
            <label class="text-sm">Release / GitHub reference<input name="release_reference" maxlength="255" class="mt-1 w-full rounded-lg border-gray-300 bg-white dark:bg-gray-900"></label>
            @foreach(['root_cause'=>'Confirmed root cause','resolution'=>'Verified resolution','validation_reference'=>'Regression test and validation references'] as $key=>$label)<label class="text-sm">{{ $label }}<textarea name="{{ $key }}" required minlength="{{ $key==='validation_reference' ? 5 : 10 }}" maxlength="5000" rows="3" class="mt-1 w-full rounded-lg border-gray-300 bg-white dark:bg-gray-900"></textarea></label>@endforeach
            <div><p class="mb-3 text-xs text-gray-500">Save only findings supported by validation. AI text remains a recommendation until you verify it.</p><button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm text-white">Save Verified Solution</button></div>
        </form>
    </x-filament::section>
@endif
