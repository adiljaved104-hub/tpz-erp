<?php

namespace App\Console\Commands;

use App\Services\Issues\IssueEscalation;
use App\Services\Issues\SystemHealthMonitor;
use App\Services\Issues\WorkflowAssurance;
use Illuminate\Console\Command;
use Throwable;

class MonitorIssues extends Command
{
    protected $signature = 'issues:monitor';

    protected $description = 'Record isolated, evidence-based ERP health checks';

    public function handle(SystemHealthMonitor $monitor): int
    {
        try {
            $this->info('Health checks recorded: '.$monitor->run());
            $this->info('Workflow records checked: '.app(WorkflowAssurance::class)->run());
            $this->info('Issue escalations delivered: '.app(IssueEscalation::class)->run());

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Monitoring could not complete safely. Operational records were not modified.');

            return self::FAILURE;
        }
    }
}
