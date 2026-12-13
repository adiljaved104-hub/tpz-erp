<div class="overflow-x-auto"><table class="tpz-workspace-table w-full">
    <thead><tr><th>Recorded Event</th><th>Actor</th><th>When</th></tr></thead>
    <tbody>@forelse($events as $event)<tr><td>{{ $event->event }}</td><td>{{ $event->actor?->name ?? 'System' }}</td><td>{{ app(\App\Services\UserTimezoneResolver::class)->format($event->created_at, 'd M Y, h:i A') }}</td></tr>
    @empty<tr><td colspan="3" class="text-center text-gray-500">No authorized audit events recorded.</td></tr>@endforelse</tbody>
</table></div>
