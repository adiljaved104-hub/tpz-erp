<?php

namespace Tests\Feature\Notifications;

use App\DTOs\Tasks\CreateTaskData;
use App\Enums\EmployeeRole;
use App\Enums\TaskAssignmentMode;
use App\Enums\TaskPriority;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Models\WarningCategory;
use App\Notifications\CriticalAlertMailNotification;
use App\Services\Hr\EmployeeWarningService;
use App\Services\Hr\HrNoticeService;
use App\Services\Notifications\EmailConfigurationService;
use App\Services\Tasks\TaskService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecipientPortalLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        $this->mock(EmailConfigurationService::class, function ($mock): void {
            $mock->shouldReceive('enabled')->andReturnTrue();
            $mock->shouldReceive('apply')->andReturnTrue();
        });
    }

    public function test_manager_task_email_opens_in_staff_portal_and_retains_assignment_scope(): void
    {
        $team = Team::query()->create(['name' => 'Operations', 'status' => true]);
        $manager = $this->actor(EmployeeRole::Manager, $team);
        $staff = $this->actor(EmployeeRole::Staff, $team);
        $other = $this->actor(EmployeeRole::Staff, $team);
        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('management'));
        $task = app(TaskService::class)->create(new CreateTaskData(
            title: 'Recipient portal regression', description: null, priority: TaskPriority::Normal,
            assignedEmployeeId: null, assignedTeamId: null, dueAt: null, followUpAt: null,
            linkedType: null, linkedRecordId: null, idempotencyKey: (string) Str::uuid(),
            assignedEmployeeIds: [$staff->employee->id], assignmentMode: TaskAssignmentMode::SingleEmployee,
        ), $manager);

        $mail = $this->mail($staff, '/employee/tasks/'.$task->id);
        $this->assertSame('management', Filament::getCurrentPanel()->getId());
        $this->assertTrue($mail->shouldSend($staff, 'mail'));
        $this->assertFalse($mail->shouldSend($other, 'mail'));
        $this->actingAs($staff)->get($mail->toMail($staff)->actionUrl)->assertOk();
        $this->get('/management/tasks/'.$task->id)->assertForbidden();
        $this->actingAs($other)->get('/employee/tasks/'.$task->id)->assertForbidden();

        app(TaskService::class)->assign($task, $other->employee->id, null, $manager);
        $this->assertFalse($mail->shouldSend($staff, 'mail'));
        $this->actingAs($staff)->get('/employee/tasks/'.$task->id)->assertForbidden();
    }

    public function test_employee_submission_email_opens_in_management_for_approver(): void
    {
        $team = Team::query()->create(['name' => 'Operations', 'status' => true]);
        $manager = $this->actor(EmployeeRole::Manager, $team);
        $staff = $this->actor(EmployeeRole::Staff, $team);
        $task = app(TaskService::class)->create(new CreateTaskData(
            title: 'Completion portal regression', description: null, priority: TaskPriority::Normal,
            assignedEmployeeId: null, assignedTeamId: null, dueAt: null, followUpAt: null,
            linkedType: null, linkedRecordId: null, idempotencyKey: (string) Str::uuid(),
            assignedEmployeeIds: [$staff->employee->id], assignmentMode: TaskAssignmentMode::SingleEmployee,
        ), $manager);
        $this->actingAs($staff);
        Filament::setCurrentPanel(Filament::getPanel('employee'));
        app(TaskService::class)->start($task, $staff);
        app(TaskService::class)->submitForCompletion($task->fresh(), 'Completed', $staff);

        $mail = $this->mail($manager, '/management/tasks/'.$task->id);
        $this->assertSame('employee', Filament::getCurrentPanel()->getId());
        $this->assertTrue($mail->shouldSend($manager, 'mail'));
        $this->actingAs($manager)->get($mail->toMail($manager)->actionUrl)->assertOk();
        $this->get('/employee/tasks/'.$task->id)->assertForbidden();
    }

    public static function recipientRoles(): array
    {
        return [
            'Owner' => [EmployeeRole::Owner, 'management'],
            'Admin' => [EmployeeRole::Admin, 'management'],
            'Manager' => [EmployeeRole::Manager, 'management'],
            'Staff' => [EmployeeRole::Staff, 'employee'],
        ];
    }

    #[DataProvider('recipientRoles')]
    public function test_warning_notice_and_announcement_mail_use_each_recipient_portal(EmployeeRole $role, string $portal): void
    {
        $team = Team::query()->create(['name' => 'Operations', 'status' => true]);
        $owner = $this->actor(EmployeeRole::Owner, $team);
        $recipient = $this->actor($role, $team);
        $other = $this->actor(EmployeeRole::Staff, $team);
        $this->actingAs($owner);
        $senderPanel = $portal === 'management' ? 'employee' : 'management';
        Filament::setCurrentPanel(Filament::getPanel($senderPanel));
        $category = WarningCategory::query()->create(['name' => 'Attendance', 'normalized_name' => 'attendance', 'status' => true, 'created_by_user_id' => $owner->id]);
        $warning = app(EmployeeWarningService::class)->issue([
            'employee_id' => $recipient->employee->id, 'warning_level' => 'written',
            'warning_category_id' => $category->id, 'title' => 'Portal warning',
            'description' => 'Synthetic recipient regression', 'issued_date' => now()->toDateString(),
            'acknowledgment_required' => true,
        ], $owner);
        $paths = ['employee-warnings/'.$warning->id];
        foreach (['publish' => 'hr-notices', 'publishAnnouncement' => 'announcements'] as $method => $slug) {
            $notice = app(HrNoticeService::class)->{$method}([
                'audience_type' => 'selected', 'team_id' => null,
                'employee_ids' => [$recipient->employee->id], 'title' => 'Portal communication',
                'content' => 'Synthetic published content.', 'priority' => 'important',
                'published_at' => now()->toDateTimeString(), 'expires_at' => null,
                'acknowledgment_required' => true,
            ], $owner);
            $paths[] = $slug.'/'.$notice->id;
        }
        $this->assertSame($senderPanel, Filament::getCurrentPanel()->getId());
        foreach ($paths as $path) {
            $mail = $this->mail($recipient, '/'.$portal.'/'.$path);
            $this->assertTrue($mail->shouldSend($recipient, 'mail'));
            $this->assertFalse($mail->shouldSend($other, 'mail'));
            $this->actingAs($recipient)->get($mail->toMail($recipient)->actionUrl)->assertOk();
            $this->get('/'.($portal === 'management' ? 'employee' : 'management').'/'.$path)->assertForbidden();
            $this->actingAs($other)->get('/employee/'.$path)->assertForbidden();
        }
    }

    private function mail(User $recipient, string $path): CriticalAlertMailNotification
    {
        $sent = Notification::sent($recipient, CriticalAlertMailNotification::class)
            ->filter(fn ($mail): bool => parse_url($mail->toMail($recipient)->actionUrl, PHP_URL_PATH) === $path);
        $this->assertCount(1, $sent, 'Expected one email action for '.$path);

        return $sent->first();
    }

    private function actor(EmployeeRole $role, Team $team): User
    {
        $user = User::factory()->create(['email' => fake()->unique()->userName().'@techpointzone.com', 'password_changed_at' => now()]);
        Employee::factory()->role($role)->create(['user_id' => $user->id, 'email' => $user->email, 'team_id' => $team->id]);

        return $user->fresh();
    }
}
