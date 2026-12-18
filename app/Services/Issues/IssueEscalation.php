<?php

namespace App\Services\Issues;

use App\Enums\EmployeeRole;
use App\Filament\Pages\IssueCenter;
use App\Models\IssueReport;
use App\Models\User;
use App\Services\Notifications\CriticalAlertDispatcher;
use Illuminate\Support\Facades\Cache;
use Throwable;

class IssueEscalation
{
    public function run(): int
    {
        $settings = app(IssueMonitoringSettings::class)->current();
        if (! $settings['enabled']) {
            return 0;
        }
        $lock = Cache::lock('issues:escalation', 120);
        if (! $lock->get()) {
            return 0;
        }
        $sent = 0;
        try {
            $reports = IssueReport::query()->whereIn('status', ['open', 'reopened', 'investigating'])
                ->where(fn ($q) => $q->whereNull('last_notified_at')->orWhere('last_notified_at', '<=', now()->subMinutes($settings['cooldown_minutes'])))
                ->orderBy('last_notified_at')->orderBy('id')->limit($settings['batch_size'])->get();
            foreach ($reports as $report) {
                $report->due_at ??= $report->created_at->copy()->addHours($settings['resolution_hours']);
                $overdue = $report->due_at->isPast();
                $report->escalated_at = $overdue ? ($report->escalated_at ?? now()) : $report->escalated_at;
                $report->save();
                $critical = $report->severity === 'critical' || $report->priority === 'critical';
                if (! $critical && ! $overdue) {
                    continue;
                }
                $sent += $this->notify($report, $overdue ? 'issue.overdue' : 'issue.critical', $settings['cooldown_minutes']);
            }

            // Consolidate lower-priority reports into a single deterministic daily summary.
            $open = IssueReport::query()->whereIn('status', ['open', 'investigating', 'reopened'])->count();
            if ($open > 0 && $settings['notification_mode'] !== 'disabled') {
                foreach ($this->recipients() as $user) {
                    $this->dispatcher()->send($user, 'issue.summary', now()->format('Y-m-d'), [
                        'category' => 'issues', 'title' => 'ERP Issue Summary', 'message' => $open.' active issue(s) require review.',
                        'target_type' => 'issue_center', 'target_id' => 1,
                    ], 'ERP Issue Summary', IssueCenter::getUrl(), channelOverride: $settings['notification_mode'] === 'owner_in_app' ? ['in_app'] : null);
                }
            }

            return $sent;
        } finally {
            $lock->release();
        }
    }

    public function critical(IssueReport $report): void
    {
        try {
            if (($report->severity === 'critical' || $report->priority === 'critical') && app(IssueMonitoringSettings::class)->current()['enabled']) {
                $this->notify($report, 'issue.critical', app(IssueMonitoringSettings::class)->current()['cooldown_minutes']);
            }
        } catch (Throwable) {
            // Notifications cannot undo or interrupt reporting or business transactions.
        }
    }

    private function notify(IssueReport $report, string $type, int $cooldown): int
    {
        $mode = app(IssueMonitoringSettings::class)->current()['notification_mode'];
        if ($mode === 'disabled') {
            return 0;
        }
        $report->refresh();
        if (! in_array($report->status, ['open', 'investigating', 'reopened'], true)
            || $report->last_notified_at?->greaterThan(now()->subMinutes($cooldown))) {
            return 0;
        }
        $bucket = intdiv(now()->timestamp, $cooldown * 60);
        $sent = 0;
        foreach ($this->recipients() as $user) {
            $sent += (int) $this->dispatcher()->send($user, $type, $report->reference.':'.$bucket, [
                'category' => 'issues', 'title' => $type === 'issue.overdue' ? 'Overdue ERP Issue' : 'Critical ERP Issue',
                'message' => 'Review the issue in the private Issue Management Center.',
                'reference' => $report->reference, 'status' => $report->status,
                'target_type' => 'issue_report', 'target_id' => $report->id,
            ], 'ERP Issue Requires Attention', IssueCenter::getUrl(['issue' => $report->id]), channelOverride: $mode === 'owner_in_app' ? ['in_app'] : null);
        }
        if ($sent) {
            $report->update(['last_notified_at' => now()]);
        }

        return $sent;
    }

    private function recipients()
    {
        // Issue management remains Owner-only. AI permission does not grant issue access.
        return User::query()->whereHas('employee', fn ($q) => $q->where('status', true)->where('role', EmployeeRole::Owner->value))->get();
    }

    private function dispatcher(): CriticalAlertDispatcher
    {
        return app(CriticalAlertDispatcher::class);
    }
}
