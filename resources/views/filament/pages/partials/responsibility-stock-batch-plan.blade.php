<div class="space-y-3">
    @foreach ($assignments as $assignment)
        <details class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <summary class="cursor-pointer font-medium">{{ $assignment->reference }} · {{ $assignment->employee?->name }}</summary>
            @if (auth()->user()?->employee?->role === \App\Enums\EmployeeRole::Owner && $assignment->assignment_mode === \App\Enums\ResponsibilityAssignmentMode::Scope && ($assignment->brandScope || $assignment->productScope))
                @include('filament.pages.partials.responsibility-stock-plan', ['plan' => app(\App\Services\Responsibilities\ResponsibilityStockTransitionService::class)->preview($assignment, auth()->user())])
            @else
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">Scope-only reassignment is supported. Current stock cannot be moved through this assignment type.</p>
            @endif
        </details>
    @endforeach
</div>
