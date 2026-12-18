<?php

namespace Tests\Feature\Issues;

use App\Enums\EmployeeRole;
use App\Filament\Pages\IssueCenter;
use App\Http\Middleware\EnforceWebSecurityPolicy;
use App\Models\Employee;
use App\Models\User;
use App\Services\Issues\IssueManagement;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class IssueManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Issue tests require disposable SQLite :memory:.');
        }
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('name');
            $table->string('email');
            $table->string('role');
            $table->boolean('status');
            $table->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id')->nullable();
            $table->string('event');
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->text('description')->nullable();
            $table->json('properties')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_12_18_120000_create_issue_management_tables.php'))->up();
        Storage::fake('local');
    }

    private function user(EmployeeRole $role): User
    {
        $user = User::query()->create(['name' => $role->value, 'email' => uniqid().'@example.test', 'password' => 'test-password']);
        Employee::query()->create(['user_id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $role, 'status' => true]);
        $user->load('employee');

        return $user;
    }

    public function test_report_stores_only_safe_diagnostics_and_private_screenshot(): void
    {
        $reporter = $this->user(EmployeeRole::Staff);
        $request = Request::create('https://example.test/admin/issues', 'POST', server: ['HTTP_REFERER' => 'https://example.test/admin/products/123?token=secret']);
        app(IssueManagement::class)->captureOrigin($request);
        $report = app(IssueManagement::class)->submit($reporter, [
            'category' => 'inventory', 'description' => 'Stock count is incorrect.',
            'screenshot' => UploadedFile::fake()->image('screen.png'),
        ], $request);

        $this->assertSame($reporter->id, $report->reporter_user_id);
        $this->assertSame('products', $report->page);
        $this->assertStringNotContainsString('secret', json_encode($report->toArray()));
        $this->assertCount(1, $report->events);
        $attachment = $report->attachments()->sole();
        Storage::disk('local')->assertExists($attachment->path);
        $this->assertStringStartsWith('issue-screenshots/', $attachment->path);
    }

    public function test_owner_resolves_and_reporter_confirms_with_immutable_events(): void
    {
        $reporter = $this->user(EmployeeRole::Staff);
        $owner = $this->user(EmployeeRole::Owner);
        $other = $this->user(EmployeeRole::Staff);
        $service = app(IssueManagement::class);
        $report = $service->submit($reporter, ['category' => 'sales', 'description' => 'Invoice save failed.'], Request::create('/admin/issues'));

        $this->assertFalse($service->view($other, $report));
        $this->assertTrue($service->view($owner, $report));
        $service->update($owner, $report, ['status' => 'resolved', 'priority' => 'high', 'resolution' => 'Fixed the invoice form.']);
        $report->refresh();
        $this->assertSame('resolved', $report->status);
        $service->confirm($reporter, $report, true);
        $this->assertSame('confirmed', $report->fresh()->status);
        $this->assertSame(['created', 'updated', 'confirmation'], $report->events()->orderBy('id')->pluck('type')->all());
    }

    public function test_non_owner_cannot_manage_or_read_another_report_or_attachment(): void
    {
        $reporter = $this->user(EmployeeRole::Staff);
        $other = $this->user(EmployeeRole::Staff);
        $report = app(IssueManagement::class)->submit($reporter, [
            'category' => 'other', 'description' => 'Unexpected screen error.',
            'screenshot' => UploadedFile::fake()->image('screen.png'),
        ], Request::create('/admin/issues'));
        $this->actingAs($other)->withoutMiddleware(EnforceWebSecurityPolicy::class);
        $this->get(route('issues.show', $report))->assertForbidden();
        $this->get(route('issues.attachment', $report->attachments()->sole()))->assertForbidden();
        $this->patch(route('issues.update', $report), ['status' => 'resolved', 'priority' => 'normal', 'resolution' => 'Done'])->assertForbidden();
        $inactiveOwner = $this->user(EmployeeRole::Owner);
        $inactiveOwner->employee->update(['status' => false]);
        $inactiveOwner->load('employee');
        $this->actingAs($inactiveOwner);
        $this->patch(route('issues.update', $report), ['status' => 'resolved', 'priority' => 'normal', 'resolution' => 'Done'])->assertForbidden();
        $this->actingAs($reporter)->get(route('issues.attachment', $report->attachments()->sole()))->assertOk();
        $owner = $this->user(EmployeeRole::Owner);
        $this->actingAs($owner)->get(route('issues.attachment', $report->attachments()->sole()))->assertOk();
    }

    public function test_dashboard_uses_scoped_real_counts(): void
    {
        $reporter = $this->user(EmployeeRole::Staff);
        $other = $this->user(EmployeeRole::Staff);
        $owner = $this->user(EmployeeRole::Owner);
        app(IssueManagement::class)->submit($reporter, ['category' => 'inventory', 'description' => 'Inventory count is wrong.'], Request::create('/admin/issues'));

        $this->actingAs($reporter);
        $mine = (new IssueCenter)->getViewData();
        $this->assertSame(1, $mine['rows']->total());
        $this->assertFalse($mine['owner']);

        $this->actingAs($other);
        $this->assertSame(0, (new IssueCenter)->getViewData()['rows']->total());

        $this->actingAs($owner);
        $dashboard = (new IssueCenter)->getViewData();
        $this->assertTrue($dashboard['owner']);
        $this->assertSame(1, $dashboard['rows']->total());
        $this->assertSame(1, (int) $dashboard['categories']['inventory']);
    }

    public function test_inactive_employee_and_malformed_diagnostics_fail_safely(): void
    {
        $reporter = $this->user(EmployeeRole::Staff);
        $service = app(IssueManagement::class);
        $request = Request::create('https://example.test/admin/issues', 'POST', server: ['HTTP_REFERER' => 'https://example.test:bad/admin/products/secret?token=private']);
        $report = $service->submit($reporter, ['category' => 'other', 'description' => 'The screen failed to load.'], $request);
        $this->assertNull($report->page);

        $reporter->employee->update(['status' => false]);
        $reporter->load('employee');
        $this->assertFalse($service->view($reporter, $report));
        $this->actingAs($reporter);
        $this->assertFalse(IssueCenter::canAccess());
        $this->get(route('issues.show', $report))->assertForbidden();
    }

    public function test_owner_metadata_edit_preserves_employee_confirmation(): void
    {
        $reporter = $this->user(EmployeeRole::Staff);
        $owner = $this->user(EmployeeRole::Owner);
        $service = app(IssueManagement::class);
        $report = $service->submit($reporter, ['category' => 'sales', 'description' => 'Invoice screen failed.'], Request::create('/admin/issues'));
        $service->update($owner, $report, ['status' => 'resolved', 'priority' => 'normal', 'resolution' => 'Fixed invoice screen.']);
        $service->confirm($reporter, $report, true);
        $confirmedAt = $report->fresh()->confirmed_at?->toDateTimeString();
        $resolvedAt = $report->fresh()->resolved_at?->toDateTimeString();
        $this->assertNotNull($confirmedAt);
        $this->assertNotNull($resolvedAt);
        $service->update($owner, $report, ['status' => 'confirmed', 'priority' => 'high', 'assigned_user_id' => $owner->id]);

        $this->assertSame('confirmed', $report->fresh()->status);
        $this->assertSame($confirmedAt, $report->fresh()->confirmed_at?->toDateTimeString());
        $this->assertSame($resolvedAt, $report->fresh()->resolved_at?->toDateTimeString());

        $service->update($owner, $report, ['status' => 'reopened', 'priority' => 'high']);
        $this->assertSame('reopened', $report->fresh()->status);
        $this->assertNull($report->fresh()->resolved_at);
        $this->assertNull($report->fresh()->confirmed_at);
    }
}
