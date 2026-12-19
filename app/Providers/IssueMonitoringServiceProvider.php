<?php

namespace App\Providers;

use App\Services\Issues\AutomaticIssueDetector;
use App\Services\Operations\BackgroundServiceHealth;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class IssueMonitoringServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AutomaticIssueDetector::class);
    }

    public function boot(): void
    {
        Event::listen(Looping::class, function (): void {
            try {
                app(BackgroundServiceHealth::class)->record('issue_worker_heartbeat');
            } catch (\Throwable) {
                // A monitoring cache failure must never stop queue processing.
            }
        });
        Event::listen(JobFailed::class, fn () => app(AutomaticIssueDetector::class)->capture('failed_job', 'queue'));
        Event::listen(ScheduledTaskFailed::class, fn () => app(AutomaticIssueDetector::class)->capture('failed_schedule', 'scheduler'));
        Event::listen(ScheduledTaskFinished::class, function ($event): void {
            if ($event->task->exitCode !== null && $event->task->exitCode !== 0) {
                app(AutomaticIssueDetector::class)->capture('failed_schedule', 'scheduler.exit_code');
            }
        });
    }
}
