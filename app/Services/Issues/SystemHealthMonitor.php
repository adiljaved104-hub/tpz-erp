<?php

namespace App\Services\Issues;

use App\Models\ActivityLog;
use App\Models\IssueHealthCheck;
use App\Models\ProductMarketplaceListing;
use App\Services\Backups\BackupHealthService;
use App\Services\Operations\BackgroundServiceHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SystemHealthMonitor
{
    public function run(): int
    {
        $settings = app(IssueMonitoringSettings::class)->current();
        if (! $settings['enabled']) {
            return 0;
        }
        $lock = Cache::lock('issues:monitor', 300);
        if (! $lock->get()) {
            return 0;
        }
        try {
            $last = IssueHealthCheck::query()->where('check_key', 'application')->latest('id')->first();
            if ($last && $last->checked_at->greaterThan(now()->subMinutes($settings['interval_minutes']))) {
                return 0;
            }
            $checks = [
                // A CLI run verifies application bootstrap, not public HTTP reachability.
                'application' => function () {
                    $sample = Cache::get('issues:http-observation');

                    return ! is_array($sample) ? ['unknown', 'Application bootstrap succeeded; no recent HTTP observation exists.'] : [$sample['status'] >= 500 ? 'critical' : 'healthy', 'Latest observed HTTP status: '.(int) $sample['status'].'. This is not a continuous availability guarantee.'];
                },
                'database' => function () use ($settings) {
                    $start = hrtime(true);
                    DB::select('SELECT 1');
                    $ms = (int) ((hrtime(true) - $start) / 1_000_000);

                    return [$ms >= $settings['slow_database_ms'] ? 'warning' : 'healthy', 'Database connectivity probe completed.', $ms];
                },
                'scheduler' => fn () => $this->heartbeat(BackgroundServiceHealth::SCHEDULER_HEARTBEAT, $settings),
                'workers' => fn () => app(IssueWorkerHealth::class)->observe($settings['heartbeat_minutes']),
                'failed_jobs' => fn () => DB::table('failed_jobs')->exists() ? ['warning', 'Failed jobs require review.'] : ['healthy', 'No failed jobs recorded.'],
                'storage' => function () use ($settings) {
                    $path = storage_path('app/private');
                    if (! is_dir($path) || ! is_readable($path) || ! is_writable($path)) {
                        return ['critical', 'Private application storage is unavailable.'];
                    }
                    $total = @disk_total_space($path);
                    $free = @disk_free_space($path);
                    if (! $total || $free === false) {
                        return ['unknown', 'Disk utilization could not be verified.'];
                    }
                    $used = 100 * (1 - $free / $total);

                    return [$used >= $settings['disk_critical_percent'] ? 'critical' : ($used >= $settings['disk_warning_percent'] ? 'warning' : 'healthy'), 'Disk utilization: '.round($used).'%.'];
                },
                'backups' => function () {
                    $observation = Cache::remember('issues:backup-health', config('issues.backup_health_interval_minutes', 60) * 60, fn () => ['health' => app(BackupHealthService::class)->status(), 'verified_at' => now()->toIso8601String()]);
                    $health = $observation['health'];
                    if (! $health['enabled']) {
                        return ['unknown', 'Scheduled backup monitoring is not enabled.'];
                    }
                    $age = $health['latest_at']?->diffInHours(now(), true);
                    $ok = $health['checksums_valid'] && ! $health['access_warning'] && $age !== null && $age <= config('backup.health.maximum_age_hours', 26);

                    return [$ok ? 'healthy' : 'critical', ($ok ? 'Backup checksums verified' : 'Backup overdue, inaccessible or unverified').'; last verification: '.$observation['verified_at']];
                },
                'integrations' => function () use ($settings) {
                    $listings = ProductMarketplaceListing::query()->where('monitor_enabled', true)->whereNotNull('last_checked_at')->orderByDesc('last_checked_at')->limit(100)->get(['last_checked_at', 'last_check_status']);
                    if ($listings->isEmpty()) {
                        return ['unknown', 'No marketplace observation exists.'];
                    }
                    $failed = $listings->contains(fn ($listing) => in_array($listing->last_check_status, ['unavailable', 'source_error'], true));
                    $verified = $listings->every(fn ($listing) => $listing->last_check_status === 'ok' && $listing->last_checked_at->greaterThan(now()->subMinutes(2 * $settings['interval_minutes'])));

                    return [$failed ? 'warning' : ($verified ? 'healthy' : 'unknown'), 'Sample of '.$listings->count().' recent marketplace observations; not a global integration availability guarantee.'];
                },
                'response_time' => function () {
                    $sample = Cache::get('issues:http-observation');

                    return ! is_array($sample) ? ['unknown', 'No recent HTTP response sample is available.'] : [$sample['milliseconds'] >= config('issues.slow_http_ms', 2500) ? 'warning' : 'healthy', 'Latest observed response duration; not a percentile or average.', (int) $sample['milliseconds']];
                },
                'security' => function () {
                    $locked = ActivityLog::query()->where('event', 'auth_security.login_locked')->where('created_at', '>=', now()->subHour())->exists();

                    return [$locked ? 'warning' : 'healthy', $locked ? 'A sign-in lockout was recorded within the last hour; review the security audit.' : 'No sign-in lockout recorded in the last hour. This is not a complete security assessment.'];
                },
            ];
            foreach ($checks as $key => $probe) {
                try {
                    [$status, $summary, $duration] = array_pad($probe(), 3, null);
                } catch (Throwable) {
                    [$status, $summary, $duration] = [$key === 'database' ? 'critical' : 'unknown', 'Check could not complete; no healthy state is assumed.', null];
                }
                IssueHealthCheck::query()->create(['check_key' => $key, 'status' => $status, 'summary' => $summary, 'duration_ms' => $duration, 'checked_at' => now()]);
                if (in_array($status, ['warning', 'critical'], true)) {
                    app(AutomaticIssueDetector::class)->capture(match ($key) {
                        'backups' => 'backup_failure', 'storage' => 'storage_failure', 'database' => 'database_failure', default => 'business_failure',
                    }, 'health.'.$key, $status === 'critical' ? 'critical' : 'high');
                }
            }

            return count($checks);
        } finally {
            $lock->release();
        }
    }

    private function heartbeat(string $key, array $settings): array
    {
        $last = app(BackgroundServiceHealth::class)->last($key);

        return $last === null ? ['unknown', 'No heartbeat has been observed.'] : ($last->lessThan(now()->subMinutes($settings['heartbeat_minutes'])) ? ['critical', 'Last heartbeat is overdue.'] : ['healthy', 'Recent heartbeat verified.']);
    }
}
