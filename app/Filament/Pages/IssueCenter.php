<?php

namespace App\Filament\Pages;

use App\Models\IssueEvent;
use App\Models\IssueHealthCheck;
use App\Models\IssueReport;
use App\Models\User;
use App\Services\Issues\IssueAiAnalysis;
use App\Services\Issues\IssueCatalog;
use App\Services\Issues\IssueDiagnosticEvidence;
use App\Services\Issues\IssueKnowledgeBase;
use App\Services\Issues\IssueManagement;
use App\Services\Issues\IssueMonitoringSettings;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

class IssueCenter extends Page
{
    #[Url(as: 'issue')]
    public ?int $issueId = null;

    #[Url(as: 'section')]
    public string $workspace = 'overview';

    #[Url]
    public string $days = '7';

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $source = '';

    #[Url(as: 'new')]
    public string $newReport = '';

    public function getHeading(): string
    {
        return '';
    }

    public function requestAnalysis(int $issueId, string $action): void
    {
        abort_unless(static::canAccess(), 403);
        $report = IssueReport::query()->findOrFail($issueId);
        $service = app(IssueAiAnalysis::class);
        abort_unless($service->allows(auth()->user(), $report), 403);
        $this->resetErrorBag('issueAnalysis');
        try {
            $service->analyze(auth()->user(), $report, $action);
            Notification::make()->success()->title('Analysis ready')->body('Recommendation saved; human verification is still required.')->send();
        } catch (ValidationException $exception) {
            $this->addError('issueAnalysis', collect($exception->errors())->flatten()->first());
        } catch (\Throwable) {
            $this->addError('issueAnalysis', 'AI analysis is temporarily unavailable. Your issue and evidence remain available.');
        }
    }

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
        if ($this->newReport === '1') {
            app(IssueManagement::class)->captureOrigin(request());
        }
    }

    public function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $user = auth()->user();
        $issues = app(IssueManagement::class);
        $owner = $issues->owner($user);
        $filters = Validator::make(['status' => $this->status ?: null, 'category' => $this->category ?: null, 'issue' => $this->issueId,
            'new' => $this->newReport ?: null, 'section' => $this->workspace, 'days' => $this->days, 'search' => $this->search ?: null, 'source' => $this->source ?: null], [
                'status' => ['nullable', Rule::in(['open', 'investigating', 'resolved', 'reopened', 'confirmed'])],
                'category' => ['nullable', Rule::in(array_keys(IssueCatalog::MODULES))],
                'section' => ['nullable', Rule::in(['overview', 'issues', 'assigned', 'monitoring', 'health', 'knowledge', 'reports', 'settings', 'detail'])],
                'days' => ['nullable', Rule::in(['7', '30', '90'])],
                'search' => ['nullable', 'string', 'max:100'],
                'source' => ['nullable', Rule::in(['manual', 'automatic'])],
                'assigned' => ['nullable', Rule::in(['1'])],
                'issue' => ['nullable', 'integer', 'min:1'],
                'new' => ['nullable', Rule::in(['1'])],
            ])->validate();
        $section = isset($filters['issue']) ? 'detail' : ($filters['section'] ?? 'overview');
        if (! $owner && in_array($section, ['monitoring', 'health', 'reports', 'settings'], true)) {
            abort(403);
        }
        $days = (int) ($filters['days'] ?? 7);
        $query = IssueReport::query()->when(! $owner, fn ($q) => $q->where('reporter_user_id', $user->id));
        $period = (clone $query)->where('created_at', '>=', now()->startOfDay()->subDays($days - 1));
        $analytics = in_array($section, ['overview', 'reports'], true);
        $listing = in_array($section, ['overview', 'issues', 'assigned'], true);
        $counts = $analytics ? (clone $period)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status') : collect();
        $categories = $analytics ? (clone $period)->selectRaw('category, count(*) as aggregate')->groupBy('category')->orderByDesc('aggregate')->pluck('aggregate', 'category') : collect();
        $critical = $owner && $analytics ? (clone $period)->whereIn('status', ['open', 'investigating', 'reopened'])->where(fn ($q) => $q->where('severity', 'critical')->orWhere('priority', 'critical'))->count() : 0;
        $reopenedEvents = 0;
        $rows = $listing ? (clone ($section === 'overview' ? $period : $query))->with(['reporter', 'assignee'])
            ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            ->when($section === 'assigned', fn ($q) => $q->where('assigned_user_id', $user->id))
            ->when($filters['search'] ?? null, function ($q, $v) {
                $id = preg_match('/\AISS-0*([1-9][0-9]*)\z/i', $v, $match) ? $match[1] : null;
                $q->where(fn ($q) => $q->where('description', 'like', '%'.addcslashes($v, '%_\\').'%')->orWhere('reference', 'like', '%'.addcslashes($v, '%_\\').'%')->orWhere('page', 'like', '%'.addcslashes($v, '%_\\').'%')->when($id, fn ($q) => $q->orWhere('id', $id)));
            })
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->latest()->paginate(15)->withQueryString() : new LengthAwarePaginator([], 0, 15);
        $selected = isset($filters['issue']) ? (clone $query)->with(['reporter', 'assignee', 'events.actor', 'attachments'])->findOrFail($filters['issue']) : null;
        $assignees = $owner && $selected ? User::query()->whereHas('employee', fn ($q) => $q->where('status', true))->orderBy('name')->get(['id', 'name']) : collect();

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
        $comparison = null;
        $recurrences = collect();
        $aiState = null;
        $canAnalyze = $selected && app(IssueAiAnalysis::class)->allows($user, $selected);
        if ($extended && $analytics) {
            $previous = (clone $query)->whereBetween('created_at', [now()->startOfDay()->subDays(2 * $days - 1), now()->startOfDay()->subDays($days - 1)->subSecond()])->count();
            $comparison = $previous > 0 ? round(100 * ($counts->sum() - $previous) / $previous) : null;
            $metrics['overdue'] = (clone $period)->whereIn('status', ['open', 'investigating', 'reopened'])->where('due_at', '<', now())->count();
            $metrics['recurring'] = (clone $period)->where('occurrence_count', '>', 1)->count();
            $recurrences = (clone $period)->where('occurrence_count', '>', 1)->orderByDesc('occurrence_count')->limit(5)->get();
            $finished = (clone $query)->whereNotNull('resolved_at')->where('resolved_at', '>=', now()->startOfDay()->subDays($days - 1))->latest()->limit(1000)->get(['created_at', 'resolved_at', 'confirmed_at', 'reporter_user_id']);
            $metrics['average_hours'] = $finished->isEmpty() ? null : round($finished->avg(fn ($r) => $r->created_at->diffInHours($r->resolved_at)), 1);
            $manual = $finished->whereNotNull('reporter_user_id');
            $metrics['confirmation_rate'] = $manual->isEmpty() ? null : round(100 * $manual->whereNotNull('confirmed_at')->count() / $manual->count());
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
        }
        if ($extended) {
            if ($section === 'knowledge' && ! $owner) {
                $solutions = app(IssueKnowledgeBase::class)->search($user, $filters['search'] ?? '', $filters['category'] ?? null);
            }
            if ($owner && in_array($section, ['overview', 'health', 'monitoring', 'settings'], true)) {
                $health = IssueHealthCheck::query()->whereIn('id', IssueHealthCheck::query()->selectRaw('MAX(id)')->groupBy('check_key'))->get();
                $history = IssueHealthCheck::query()->latest('id')->limit(30)->get();
                $settings = app(IssueMonitoringSettings::class)->current();
            }
            if ($owner && $section === 'knowledge') {
                $solutions = app(IssueKnowledgeBase::class)->search($user, $filters['search'] ?? '', $filters['category'] ?? null);
            }
            if ($selected) {
                $occurrences = DB::table('issue_occurrences')->where('issue_report_id', $selected->id)->latest('id')->limit(30)->get();
                $related = (clone $query)->where('category', $selected->category)->whereKeyNot($selected->id)->latest()->limit(5)->get();
                if ($canAnalyze) {
                    $aiState = app(IssueAiAnalysis::class)->availability($user, $selected);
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

        $diagnostic = $owner && $selected ? app(IssueDiagnosticEvidence::class)->forReport($user, $selected) : [];

        return compact('diagnostic', 'owner', 'counts', 'categories', 'critical', 'reopenedEvents', 'rows', 'selected', 'assignees', 'section', 'days', 'metrics', 'health', 'history', 'settings', 'solutions', 'occurrences', 'analyses', 'related', 'sourceCounts', 'severityCounts', 'trend', 'canAnalyze', 'aiState', 'comparison', 'recurrences') + ['showForm' => isset($filters['new'])];
    }
}
