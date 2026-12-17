<div class="space-y-3 text-sm">
    <p>{{ $assignments->count() }} responsibility assignment(s). The selected employee receives the exact scope; existing operational permissions still apply.</p>
    @if(auth()->user() && app(\App\Services\Responsibilities\ResponsibilityStockReconciliationService::class)->allows(auth()->user()))
        @foreach($assignments as $assignment)
            @php($plan = app(\App\Services\Responsibilities\ResponsibilityStockReconciliationService::class)->assignmentPreview($assignment, auth()->user()))
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <strong>{{ $assignment->reference }} · {{ $assignment->employee?->name }}</strong>
                <p>{{ count($plan) }} matching stock rows · {{ collect($plan)->sum('quantity') }} held units · {{ collect($plan)->filter(fn ($row) => $row['blocked'] !== [])->count() }} restricted rows.</p>
                <p class="mt-1 text-gray-600 dark:text-gray-400">All eligible locations are included. Successors are resolved against the confirmed scope. Multiple successors and continuing holder scope require Owner review; nothing is guessed.</p>
            </div>
        @endforeach
    @else
        <p>Responsibility access follows current scope. Stock handover requires an authorized Owner and remains an audited exception for review.</p>
    @endif
</div>
