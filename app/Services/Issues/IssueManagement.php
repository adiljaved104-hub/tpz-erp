<?php

namespace App\Services\Issues;

use App\Enums\EmployeeRole;
use App\Models\IssueReport;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IssueManagement
{
    public function owner(User $user): bool
    {
        return $user->employee?->status === true && $user->employee?->role === EmployeeRole::Owner;
    }

    public function canReport(User $user): bool
    {
        return $user->employee?->status === true;
    }

    public function view(User $user, IssueReport $report): bool
    {
        return $this->canReport($user) && ($this->owner($user) || $report->reporter_user_id === $user->id);
    }

    public function submit(User $user, array $data, Request $request): IssueReport
    {
        abort_unless($this->canReport($user), 403);
        $module = session()->pull('issues.report_origin') ?? $this->moduleFromReferer($request);
        $release = config('app.release');
        $release = is_string($release) && preg_match('/\A[a-zA-Z0-9._-]{1,80}\z/', $release) ? $release : null;

        if (array_key_exists('include_diagnostics', $data) && ! (bool) $data['include_diagnostics']) {
            $module = null;
            $release = null;
        }

        $stored = null;
        try {
            return DB::transaction(function () use ($user, $data, $module, $release, &$stored): IssueReport {
                $report = IssueReport::query()->create([
                    'reference' => (string) Str::uuid(), 'reporter_user_id' => $user->id,
                    'category' => $data['category'], 'severity' => $data['severity'] ?? null,
                    'description' => $data['description'], 'page' => $module, 'release' => $release,
                    'status' => 'open', 'priority' => 'normal',
                ]);
                if (isset($data['issue_category'])) {
                    $report->update(['issue_category' => $data['issue_category']]);
                }
                $this->event($report, $user, 'created', null, 'open');
                if (isset($data['screenshot'])) {
                    $file = $data['screenshot'];
                    $stored = $file->store('issue-screenshots/'.$report->reference, 'local');
                    if ($stored === false) {
                        throw ValidationException::withMessages(['screenshot' => 'The screenshot could not be saved. Please retry without it.']);
                    }
                    $report->attachments()->create([
                        'uploaded_by_user_id' => $user->id, 'path' => $stored,
                        'mime_type' => $file->getMimeType(), 'size_bytes' => $file->getSize(),
                        'created_at' => now(),
                    ]);
                }
                app(ActivityLogger::class)->log('issue.created', $user, $report);
                DB::afterCommit(fn () => app(IssueEscalation::class)->critical($report));

                return $report;
            });
        } catch (\Throwable $e) {
            if (is_string($stored)) {
                Storage::disk('local')->delete($stored);
            }
            throw $e;
        }
    }

    public function captureOrigin(Request $request): void
    {
        session()->put('issues.report_origin', $this->moduleFromReferer($request));
    }

    private function moduleFromReferer(Request $request): ?string
    {
        $referer = $request->headers->get('referer');
        try {
            $host = is_string($referer) ? parse_url($referer, PHP_URL_HOST) : null;
            $path = is_string($referer) && $host === $request->getHost() ? parse_url($referer, PHP_URL_PATH) : null;
        } catch (\ValueError) {
            return null;
        }
        $module = is_string($path) && preg_match('~\A/admin/([a-z-]+)(?:/|\z)~', $path, $match) ? substr($match[1], 0, 80) : null;

        return $module === 'issues' || $module === 'issue-center' ? null : $module;
    }

    public function comment(User $user, IssueReport $report, string $body): void
    {
        abort_unless($this->view($user, $report), 403);
        DB::transaction(function () use ($user, $report, $body): void {
            $this->event($report, $user, 'comment', body: $body);
            app(ActivityLogger::class)->log('issue.commented', $user, $report);
        });
    }

    public function update(User $user, IssueReport $report, array $data): void
    {
        abort_unless($this->owner($user), 403);
        DB::transaction(function () use ($user, $report, $data): void {
            $report = IssueReport::query()->lockForUpdate()->findOrFail($report->id);
            $from = $report->status;
            $to = $data['status'];
            if (! in_array($to, match ($from) {
                'open' => ['open', 'investigating', 'resolved'],
                'investigating' => ['investigating', 'resolved', 'open'],
                'resolved' => ['resolved', 'reopened'],
                'reopened' => ['reopened', 'investigating', 'resolved'],
                'confirmed' => ['confirmed', 'reopened'],
                default => [],
            }, true)) {
                throw ValidationException::withMessages(['status' => 'Invalid issue status transition.']);
            }
            if ($to === 'resolved' && $from !== 'resolved' && blank($data['resolution'] ?? null)) {
                throw ValidationException::withMessages(['resolution' => 'A resolution note is required.']);
            }
            $report->update([
                'status' => $to, 'priority' => $data['priority'],
                'assigned_user_id' => $data['assigned_user_id'] ?? null,
                'resolved_at' => match ($to) {
                    'resolved' => $report->resolved_at ?? now(),
                    'confirmed' => $report->resolved_at,
                    default => null,
                },
                'confirmed_at' => $to === 'confirmed' ? $report->confirmed_at : null,
            ]);
            $metadata = array_intersect_key($data, array_flip(['due_at', 'fix_reference']));
            if ($metadata !== []) {
                $report->update($metadata);
            }
            $this->event($report, $user, 'updated', $from, $to, $data['resolution'] ?? null);
            app(ActivityLogger::class)->log('issue.updated', $user, $report, ['from' => $from, 'to' => $to]);
            DB::afterCommit(fn () => app(IssueEscalation::class)->critical($report));
        });
    }

    public function confirm(User $user, IssueReport $report, bool $fixed): void
    {
        abort_unless($this->canReport($user) && $report->reporter_user_id === $user->id, 403);
        DB::transaction(function () use ($user, $report, $fixed): void {
            $report = IssueReport::query()->lockForUpdate()->findOrFail($report->id);
            abort_unless($report->status === 'resolved', 422);
            $to = $fixed ? 'confirmed' : 'reopened';
            $report->update(['status' => $to, 'confirmed_at' => $fixed ? now() : null, 'resolved_at' => $fixed ? $report->resolved_at : null]);
            $this->event($report, $user, 'confirmation', 'resolved', $to);
            app(ActivityLogger::class)->log('issue.confirmed', $user, $report, ['result' => $to]);
        });
    }

    private function event(IssueReport $report, User $user, string $type, ?string $from = null, ?string $to = null, ?string $body = null): void
    {
        $report->events()->create(['actor_user_id' => $user->id, 'type' => $type, 'from_status' => $from, 'to_status' => $to, 'body' => $body, 'created_at' => now()]);
    }
}
