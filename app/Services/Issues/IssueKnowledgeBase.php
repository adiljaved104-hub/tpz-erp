<?php

namespace App\Services\Issues;

use App\Enums\AiAssistantPermission;
use App\Models\IssueReport;
use App\Models\IssueSolution;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\AiAssistantAuthorization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class IssueKnowledgeBase
{
    public function search(User $user, string $term = '', ?string $module = null)
    {
        $owner = app(IssueManagement::class)->owner($user);
        abort_unless($owner || app(AiAssistantAuthorization::class)->allows($user, AiAssistantPermission::Use), 403);
        $term = str_replace(['%', '_', '\\'], ['\\%', '\\_', '\\\\'], mb_substr(trim($term), 0, 100));

        return IssueSolution::query()->with('issueReport')->when(! $owner, fn ($q) => $q->whereHas('issueReport', fn ($q) => $q->where('reporter_user_id', $user->id)))->when($module, fn ($q) => $q->where('module', $module))
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q->where('title', 'like', '%'.$term.'%')->orWhere('root_cause', 'like', '%'.$term.'%')->orWhere('resolution', 'like', '%'.$term.'%')))
            ->latest('id')->paginate(20)->withQueryString();
    }

    public function verify(User $user, IssueReport $report, array $data): IssueSolution
    {
        abort_unless(app(IssueManagement::class)->owner($user), 403);
        $data = Validator::make($data, [
            'title' => 'required|string|min:5|max:160', 'root_cause' => 'required|string|min:10|max:5000',
            'resolution' => 'required|string|min:10|max:5000', 'validation_reference' => 'required|string|min:5|max:5000',
            'release_reference' => 'nullable|string|max:255',
        ])->validate();

        return DB::transaction(function () use ($user, $report, $data): IssueSolution {
            $report = IssueReport::query()->lockForUpdate()->findOrFail($report->id);
            abort_unless(in_array($report->status, ['resolved', 'confirmed'], true), 422, 'Resolve the issue and record validation before verifying a solution.');
            abort_if(IssueSolution::query()->where('issue_report_id', $report->id)->exists(), 422, 'A verified solution already exists; preserve its historical evidence.');
            $solution = IssueSolution::query()->create($data + ['issue_report_id' => $report->id,
                'verified_by_user_id' => $user->id, 'module' => $report->category, 'verified_at' => now(),
            ]);
            app(ActivityLogger::class)->log('issue.solution_verified', $user, $report);

            return $solution;
        });
    }
}
