<?php

namespace App\Filament\Pages;

use App\Models\IssueEvent;
use App\Models\IssueReport;
use App\Models\User;
use App\Services\Issues\IssueManagement;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class IssueCenter extends Page
{
    protected string $view = 'filament.pages.issue-center';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBugAnt;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'Issue Management';

    protected static ?string $title = 'ERP Issue Management Center';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(IssueManagement::class)->canReport($user);
    }

    public static function shouldRegisterNavigation(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(IssueManagement::class)->owner($user);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if (request()->query('new') === '1') {
            app(IssueManagement::class)->captureOrigin(request());
        }
    }

    public function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $user = auth()->user();
        $issues = app(IssueManagement::class);
        $owner = $issues->owner($user);
        $filters = Validator::make(request()->only('status', 'category', 'issue', 'new'), [
            'status' => ['nullable', Rule::in(['open', 'investigating', 'resolved', 'reopened', 'confirmed'])],
            'category' => ['nullable', Rule::in(['inventory', 'sales', 'purchasing', 'finance', 'access', 'performance', 'other'])],
            'issue' => ['nullable', 'integer', 'min:1'],
            'new' => ['nullable', Rule::in(['1'])],
        ])->validate();
        $query = IssueReport::query()->when(! $owner, fn ($q) => $q->where('reporter_user_id', $user->id));
        $counts = (clone $query)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $categories = (clone $query)->selectRaw('category, count(*) as aggregate')->groupBy('category')->orderByDesc('aggregate')->pluck('aggregate', 'category');
        $critical = $owner ? (clone $query)->whereIn('status', ['open', 'investigating', 'reopened'])->where(fn ($q) => $q->where('severity', 'critical')->orWhere('priority', 'critical'))->count() : 0;
        $reopenedEvents = $owner ? IssueEvent::query()->where('to_status', 'reopened')->count() : 0;
        $rows = (clone $query)->with(['reporter', 'assignee'])
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->latest()->paginate(20)->withQueryString();
        $selected = isset($filters['issue']) ? (clone $query)->with(['reporter', 'assignee', 'events.actor', 'attachments'])->findOrFail($filters['issue']) : null;
        $assignees = $owner ? User::query()->whereHas('employee', fn ($q) => $q->where('status', true))->orderBy('name')->get(['id', 'name']) : collect();

        return compact('owner', 'counts', 'categories', 'critical', 'reopenedEvents', 'rows', 'selected', 'assignees') + ['showForm' => isset($filters['new'])];
    }
}
