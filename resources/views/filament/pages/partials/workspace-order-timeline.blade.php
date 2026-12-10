<ol class="space-y-3" aria-label="Recorded order timeline">
    @forelse($events as $event)
        <li class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <strong>{{ $event->to_status?->getLabel() ?? 'Status recorded' }}</strong>
            <small class="block text-gray-500">{{ app(\App\Services\UserTimezoneResolver::class)->format($event->created_at, 'd M Y, h:i A') }} · {{ $event->actor?->name ?? 'System' }}</small>
            @if($event->reason)<p class="text-sm">{{ $event->reason }}</p>@endif
        </li>
    @empty
        <li class="text-sm text-gray-500">No status events recorded.</li>
    @endforelse
</ol>
