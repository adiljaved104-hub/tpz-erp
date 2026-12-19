<?php

namespace Tests\Feature\Issues;

use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\User;
use App\Services\Issues\IssueManagement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class IssueMigrationCompatibilityTest extends IssueTestCase
{
    public function test_additive_upgrade_preserves_manual_issue_history_and_private_evidence(): void
    {
        $user = User::query()->create(['name' => 'Reporter', 'email' => 'reporter@example.test', 'password' => 'test-only']);
        Employee::query()->create(['user_id' => $user->id, 'name' => 'Reporter', 'email' => $user->email, 'role' => EmployeeRole::Staff, 'status' => true]);
        $report = app(IssueManagement::class)->submit($user->load('employee'), ['category' => 'inventory', 'description' => 'Existing inventory report with evidence.', 'screenshot' => UploadedFile::fake()->image('screen.png')], request());
        $reference = $report->reference;
        $path = $report->attachments()->sole()->path;
        (require base_path('database/migrations/2026_12_18_180000_add_automatic_issue_detection.php'))->up();
        (require base_path('database/migrations/2026_12_18_190000_extend_issue_monitoring_and_assurance.php'))->up();
        $report->refresh();
        $this->assertSame($reference, $report->reference);
        $this->assertSame('manual', $report->source);
        $this->assertSame($user->id, $report->reporter_user_id);
        $this->assertSame(1, $report->events()->count());
        $this->assertSame($path, $report->attachments()->sole()->path);
        Storage::disk('local')->assertExists($path);
    }
}
