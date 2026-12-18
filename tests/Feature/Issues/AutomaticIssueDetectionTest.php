<?php

namespace Tests\Feature\Issues;

use App\Models\IssueReport;
use App\Services\Issues\AutomaticIssueDetector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AutomaticIssueDetectionTest extends IssueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_18_180000_add_automatic_issue_detection.php'))->up();
        config(['issues.automatic_detection' => true]);
    }

    public function test_automatic_detection_deduplicates_and_preserves_sanitized_occurrences(): void
    {
        $detector = app(AutomaticIssueDetector::class);
        $detector->capture('failed_job', 'queue');
        $detector->capture('failed_job', 'queue');
        $report = IssueReport::query()->sole();
        $this->assertSame('automatic', $report->source);
        $this->assertNull($report->reporter_user_id);
        $this->assertSame(2, $report->occurrence_count);
        $this->assertSame(2, DB::table('issue_occurrences')->count());
        $this->assertSame(2, DB::table('issue_occurrences')->distinct()->count('correlation_reference'));
    }

    public function test_automatic_detection_rejects_arbitrary_context_and_avoids_business_transactions(): void
    {
        $detector = app(AutomaticIssueDetector::class);
        $detector->capture('password=secret', 'queue');
        $detector->capture('failed_job', 'https://erp.test/?token=secret');
        DB::transaction(fn () => $detector->capture('failed_job', 'queue'));
        $this->assertSame(0, IssueReport::query()->count());
        config(['issues.automatic_detection' => false]);
        $detector->capture('failed_job', 'queue');
        $this->assertSame(0, IssueReport::query()->count());
    }

    public function test_automatic_detection_failure_does_not_interrupt_the_caller(): void
    {
        Schema::drop('issue_occurrences');
        app(AutomaticIssueDetector::class)->capture('failed_job', 'queue');
        $this->assertSame(0, IssueReport::query()->count());
    }
}
