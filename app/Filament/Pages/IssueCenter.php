<?php

namespace App\Filament\Pages;

use App\Models\IssueEvent;
use App\Models\IssueHealthCheck;
use App\Models\IssueReport;
use App\Models\User;
use App\Services\Issues\IssueAiAnalysis;
use App\Services\Issues\IssueCatalog;
use App\Services\Issues\IssueKnowledgeBase;
use App\Services\Issues\IssueManagement;
use App\Services\Issues\IssueMonitoringSettings;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $filters = Validator::make(request()->only('status', 'category', 'issue', 'new', 'section', 'days', 'search', 'source', 'assigned'), [
            'status' => ['nullable', Rule::in(['open', 'investigating', 'resolved', 'reopened', 'confirmed'])],
            'category' => ['nullable', Rule::in(array_keys(IssueCatalog::MODULES))],
            'section' => ['nullable', Rule::in(['overview', 'issues', 'assigned', 'monitoring', 'health', 'knowledge', 'reports', 'settings'])],
            'days' => ['nullable', Rule::in(['7', '30', '90'])],
            'search' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', Rule::in(['manual', 'automatic'])],
            'assigned' => ['nullable', Rule::in(['1'])],
            'issue' => ['nullable', 'integer', 'min:1'],
            'new' => ['nullable', Rule::in(['1'])],
        ])->validate();
        $section = $filters['section'] ?? 'overview';
        if (! $owner && in_array($section, ['monitoring', 'health', 'reports', 'settings'], true)) {
            abort(403);
        }
        $days = (int) ($filters['days'] ?? 7);
        $query = IssueReport::query()->when(! $owner, fn ($q) => $q->where('reporter_user_id', $user->id));
        $period = (clone $query)->where('created_at', '>=', now()->startOfDay()->subDays($days - 1));
        $counts = (clone $query)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $categories = (clone $query)->selectRaw('category, count(*) as aggregate')->groupBy('category')->orderByDesc('aggregate')->pluck('aggregate', 'category');
        $critical = $owner ? (clone $query)->whereIn('status', ['open', 'investigating', 'reopened'])->where(fn ($q) => $q->where('severity', 'critical')->orWhere('priority', 'critical'))->count() : 0;
        $reopenedEvents = $owner ? IssueEvent::query()->where('to_status', 'reopened')->count() : 0;
        $rows = (clone $query)->with(['reporter', 'assignee'])
            ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            ->when($section === 'assigned', fn ($q) => $q->where('assigned_user_id', $user->id))
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('description', 'like', '%'.addcslashes($v, '%_\\').'%')->orWhere('reference', 'like', '%'.addcslashes($v, '%_\\').'%')))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->latest()->paginate(20)->withQueryString();
        $selected = isset($filters['issue']) ? (clone $query)->with(['reporter', 'assignee', 'events.actor', 'attachments'])->findOrFail($filters['issue']) : null;
        $assignees = $owner ? User::query()->whereHas('employee', fn ($q) => $q->where('status', true))->orderBy('name')->get(['id', 'name']) : collect();

        $extended = Schema::hasTable('issue_health_checks');
        $metrics = ['overdue' => 0, 'recurring' => 0, 'average_hours' => null, 'confirmation_rate' => null];
        $health = collect();
        $history = collect();
        $settings = [];
        $solutions = null;
        $occurrences = collect();
        $analyses = collect();
        $related = collect();
        $sourceCounts = collect();
        $severityCounts = collect();
        $trend = [];
        $canAnalyze = $selected && app(IssueAiAnalysis::class)->allows($user, $selected);
        if ($extended) {
            $metrics['overdue'] = (clone $query)->whereIn('status', ['open', 'investigating', 'reopened'])->where('due_at', '<', now())->count();
            $metrics['recurring'] = (clone $query)->where('occurrence_count', '>', 1)->count();
            $finished = (clone $query)->whereNotNull('resolved_at')->latest()->limit(1000)->get(['created_at', 'resolved_at', 'confirmed_at']);
            $metrics['average_hours'] = $finished->isEmpty() ? null : round($finished->avg(fn ($r) => $r->created_at->diffInHours($r->resolved_at)), 1);
            $metrics['confirmation_rate'] = $finished->isEmpty() ? null : round(100 * $finished->whereNotNull('confirmed_at')->count() / $finished->count());
            $sourceCounts = (clone $period)->selectRaw('source, count(*) as aggregate')->groupBy('source')->pluck('aggregate', 'source');
            $severityCounts = (clone $period)->selectRaw('severity, count(*) as aggregate')->groupBy('severity')->pluck('aggregate', 'severity');
            $reported = (clone $period)->selectRaw('DATE(created_at) as day, count(*) as aggregate')->groupBy('day')->pluck('aggregate', 'day');
            $resolvedByDay = IssueEvent::query()->whereIn('issue_report_id', (clone $query)->select('id'))
                ->where('to_status', 'resolved')->where('from_status', '!=', 'resolved')
                ->where('created_at', '>=', now()->startOfDay()->subDays($days - 1))
                ->selectRaw('DATE(created_at) as day, count(*) as aggregate')->groupBy('day')->pluck('aggregate', 'day');
            for ($i = $days - 1; $i >= 0; $i--) {
                $date = now()->subDays($i)->toDateString();
                $trend[] = ['day' => $date, 'reported' => (int) ($reported[$date] ?? 0), 'resolved' => (int) ($resolvedByDay[$date] ?? 0)];
            }
            if ($section === 'knowledge' && ! $owner) {
                $solutions = app(IssueKnowledgeBase::class)->search($user, $filters['search'] ?? '', $filters['category'] ?? null);
            }
            if ($owner) {
                $health = IssueHealthCheck::query()->whereIn('id', IssueHealthCheck::query()->selectRaw('MAX(id)')->groupBy('check_key'))->get();
                $history = IssueHealthCheck::query()->latest('id')->limit(30)->get();
                $settings = app(IssueMonitoringSettings::class)->current();
                if ($section === 'knowledge') {
                    $solutions = app(IssueKnowledgeBase::class)->search($user, $filters['search'] ?? '', $filters['category'] ?? null);
                }
            }
            if ($selected) {
                $occurrences = DB::table('issue_occurrences')->where('issue_report_id', $selected->id)->latest('id')->limit(30)->get();
                $related = (clone $query)->where('category', $selected->category)->whereKeyNot($selected->id)->latest()->limit(5)->get();
                if ($canAnalyze) {
                    $analyses = DB::table('issue_ai_analyses')->where('issue_report_id', $selected->id)->latest('id')->limit(10)->get();
                    if ($analyses->isNotEmpty()) {
                        $usage = DB::table('ai_assistant_usage')->whereIn('message_id', $analyses->pluck('ai_assistant_message_id'))->get()->keyBy('message_id');
                        foreach ($analyses as $analysis) {
                            $analysis->usage = $usage->get($analysis->ai_assistant_message_id);
                        }
                    }
                }
            }
        }

        return compact('owner', 'counts', 'categories', 'critical', 'reopenedEvents', 'rows', 'selected', 'assignees', 'section', 'days', 'metrics', 'health', 'history', 'settings', 'solutions', 'occurrences', 'analyses', 'related', 'sourceCounts', 'severityCounts', 'trend', 'canAnalyze') + ['showForm' => isset($filters['new'])];
    }
}
