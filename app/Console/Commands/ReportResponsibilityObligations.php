<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Responsibilities\ResponsibilityObligationReportService;
use Illuminate\Console\Command;

class ReportResponsibilityObligations extends Command
{
    protected $signature = 'responsibilities:obligations {--actor= : Active Owner user ID} {--employee= : Optional employee ID}';

    protected $description = 'Read-only ended-responsibility allocations and pending obligations report; never transfers stock';

    public function handle(ResponsibilityObligationReportService $report): int
    {
        if (! ctype_digit((string) $this->option('actor')) || ($this->option('employee') !== null && ! ctype_digit((string) $this->option('employee')))) {
            $this->error('Supply a valid Owner user ID and optional employee ID.');

            return self::INVALID;
        }
        $actor = User::with('employee')->findOrFail((int) $this->option('actor'));
        $this->line(json_encode($report->forOwner($actor, $this->option('employee') === null ? null : (int) $this->option('employee')), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
