<?php

namespace Tests\Feature\Issues;

use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\IssueReport;
use App\Models\User;
use App\Services\Issues\IssueEscalation;
use App\Services\Issues\IssueMonitoringSettings;
use App\Services\Notifications\CriticalAlertDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IssueMonitoringSettingsTypeTest extends IssueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_18_180000_add_automatic_issue_detection.php'))->up();
        (require database_path('migrations/2026_12_18_190000_extend_issue_monitoring_and_assurance.php'))->up();
        Http::preventStrayRequests();
    }

    private function uiValues(): array
    {
        return ['enabled' => '1', 'workflow_enabled' => '1', 'interval_minutes' => '5', 'slow_database_ms' => '1000', 'disk_warning_percent' => '80', 'disk_critical_percent' => '95', 'heartbeat_minutes' => '15', 'cooldown_minutes' => '60', 'resolution_hours' => '48', 'batch_size' => '100', 'notification_mode' => 'owner_in_app'];
    }

    private function owner(): User
    {
        $user = User::create(['name' => 'Owner', 'email' => 'owner-types@example.test', 'password' => 'test-only']);
        Employee::create(['user_id' => $user->id, 'name' => 'Owner', 'email' => $user->email, 'role' => EmployeeRole::Owner, 'status' => true]);

        return $user->load('employee');
    }

    public function test_legacy_ui_strings_support_real_escalation_deadlines_without_ai(): void
    {
        $owner = $this->owner();
        DB::table('issue_monitor_settings')->insert(['id' => 1, 'settings' => json_encode($this->uiValues())]);
        $report = IssueReport::create(['reference' => (string) Str::uuid(), 'reporter_user_id' => $owner->id, 'category' => 'system', 'description' => 'Controlled deadline regression.', 'status' => 'open', 'priority' => 'normal']);
        $this->mock(CriticalAlertDispatcher::class)->shouldReceive('send')->once()->andReturn(false);
        self::assertSame(0, app(IssueEscalation::class)->run());
        self::assertSame(48, (int) $report->created_at->diffInHours($report->fresh()->due_at));
        self::assertSame(48, app(IssueMonitoringSettings::class)->current()['resolution_hours']);
        Http::assertNothingSent();
    }

    public function test_form_updates_store_booleans_and_integers_and_preserve_delivery(): void
    {
        app(IssueMonitoringSettings::class)->update($this->owner(), $this->uiValues());
        $stored = json_decode(DB::table('issue_monitor_settings')->where('id', 1)->value('settings'), true);
        self::assertTrue($stored['enabled']);
        self::assertTrue($stored['workflow_enabled']);
        foreach (['interval_minutes', 'slow_database_ms', 'disk_warning_percent', 'disk_critical_percent', 'heartbeat_minutes', 'cooldown_minutes', 'resolution_hours', 'batch_size'] as $key) {
            self::assertIsInt($stored[$key]);
        }
        self::assertSame('owner_in_app', $stored['notification_mode']);
        Http::assertNothingSent();
    }

    public function test_invalid_input_is_rejected_before_coercion(): void
    {
        $data = $this->uiValues();
        $data['resolution_hours'] = 'not-an-integer';
        try {
            app(IssueMonitoringSettings::class)->update($this->owner(), $data);
            self::fail('Invalid input passed existing validation.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('resolution_hours', $exception->errors());
        }
        self::assertSame(0, DB::table('issue_monitor_settings')->count());
    }

    public function test_daily_log_rotation_uses_private_shared_application_permissions(): void
    {
        $directory = storage_path('framework/testing/monitor-log-'.Str::uuid());
        File::ensureDirectoryExists($directory, 0700);
        $logger = Log::build(array_replace(config('logging.channels.daily'), ['path' => $directory.'/app.log']));
        $logger->warning('Controlled monitoring logging regression.');
        $handler = $logger->getLogger()->getHandlers()[0];
        self::assertSame(0660, (new \ReflectionProperty($handler, 'filePermission'))->getValue($handler));
        $path = $handler->getUrl();
        self::assertFileExists($path);
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0660, fileperms($path) & 0777);
        }
        $handler->close();
        unlink($path);
        rmdir($directory);
        Http::assertNothingSent();
    }
}
