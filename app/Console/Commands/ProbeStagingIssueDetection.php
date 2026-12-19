<?php

namespace App\Console\Commands;

use App\Models\IssueReport;
use App\Services\Issues\AutomaticIssueDetector;
use App\Services\Issues\IssueMonitoringSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProbeStagingIssueDetection extends Command
{
    protected $signature = 'issues:staging-probe {run : Lowercase release/UAT marker, maximum 20 characters}';

    protected $description = 'Create a clearly marked, non-disruptive Staging diagnostic and verify duplicate occurrence tracking';

    public function handle(AutomaticIssueDetector $detector): int
    {
        if (DB::connection()->getDatabaseName() !== 'tpz_erp_staging' || realpath(base_path()) !== '/var/www/tpz-erp-staging'
            || ! preg_match('/\A[a-z0-9-]{1,20}\z/', $this->argument('run')) || ! config('issues.automatic_detection')
            || app(IssueMonitoringSettings::class)->current()['notification_mode'] !== 'disabled') {
            $this->error('Staging identity, explicit capture activation, suppressed notifications and a valid UAT marker are mandatory.');

            return self::FAILURE;
        }
        $operation = 'uat.safe_probe.'.$this->argument('run');
        $existing = IssueReport::query()->where('page', $operation)->first();
        if ($existing) {
            $this->error('This UAT marker already exists; preserve its evidence and choose a new controlled run.');

            return self::FAILURE;
        }
        $before = DB::table('ai_assistant_usage')->count();
        $detector->capture('business_failure', $operation);
        $detector->capture('business_failure', $operation);
        $report = IssueReport::query()->where('page', $operation)->sole();
        if ((int) $report->occurrence_count !== 2 || DB::table('issue_occurrences')->where('issue_report_id', $report->id)->count() !== 2 || DB::table('ai_assistant_usage')->count() !== $before) {
            $this->error('Probe verification failed; stop acceptance and inspect the diagnostic evidence.');

            return self::FAILURE;
        }
        $report->update(['description' => 'Controlled Staging UAT diagnostic: duplicate prevention and occurrence tracking. No operational failure was induced.']);
        $this->info($report->display_reference.': one diagnostic, two occurrences, no additional AI usage rows.');

        return self::SUCCESS;
    }
}
