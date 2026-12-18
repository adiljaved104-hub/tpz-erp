<?php

namespace Tests\Feature\Issues;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeeRole;
use App\Filament\Pages\IssueCenter;
use App\Models\Employee;
use App\Models\IssueReport;
use App\Models\User;
use App\Services\AiAssistant\AiAssistantSettings;
use App\Services\AiAssistant\ErpReportToolRegistry;
use App\Services\AiAssistant\ResponsesProvider;
use App\Services\Authorization\AiAssistantAuthorization;
use App\Services\Issues\AutomaticIssueDetector;
use App\Services\Issues\IssueAiAnalysis;
use App\Services\Issues\IssueEscalation;
use App\Services\Issues\IssueKnowledgeBase;
use App\Services\Issues\IssueManagement;
use App\Services\Issues\IssueMonitoringSettings;
use App\Services\Issues\SystemHealthMonitor;
use App\Services\Issues\WorkflowAssurance;
use App\Services\Notifications\CriticalAlertDispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

class IssueIntelligenceTest extends IssueTestCase
{
    public function test_intelligence_integration_and_response_health_use_only_observed_samples(): void
    {
        $this->enable();
        Schema::create('product_marketplace_listings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('monitor_enabled');
            $table->timestamp('last_checked_at');
            $table->string('last_check_status');
        });
        DB::table('product_marketplace_listings')->insert(['monitor_enabled' => true, 'last_checked_at' => now(), 'last_check_status' => 'source_error']);
        Cache::put('issues:http-observation', ['status' => 200, 'milliseconds' => 3500, 'observed_at' => now()->toIso8601String()], 600);
        app(SystemHealthMonitor::class)->run();
        $this->assertSame('warning', DB::table('issue_health_checks')->where('check_key', 'integrations')->value('status'));
        $this->assertSame('warning', DB::table('issue_health_checks')->where('check_key', 'response_time')->value('status'));
        $this->assertSame('healthy', DB::table('issue_health_checks')->where('check_key', 'application')->value('status'));
        Http::assertNothingSent();
    }

    public function test_intelligence_owner_dashboard_renders_real_charts_and_private_workspace(): void
    {
        $owner = $this->actor(EmployeeRole::Owner);
        $report = app(IssueManagement::class)->submit($owner, ['category' => 'inventory', 'description' => 'Owner inventory diagnostic issue.'], request());
        $this->actingAs($owner);
        Livewire::withQueryParams(['issue' => (string) $report->id])->test(IssueCenter::class)
            ->assertSee('Owner inventory diagnostic issue.')
            ->assertSee('Reported vs Resolved')
            ->assertSee('On-demand AI Recommendations')
            ->assertSee('Unknown — no monitoring observations recorded yet.');
        Http::assertNothingSent();
    }

    public function test_intelligence_finance_checks_ignore_drafts_and_never_modify_journals(): void
    {
        $this->enable();
        config(['issues.automatic_detection' => true]);
        Schema::create('accounting_journals', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
        });
        Schema::create('accounting_journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->integer('journal_id');
            $table->integer('line_number');
            $table->decimal('debit', 16, 2);
            $table->decimal('credit', 16, 2);
        });
        DB::table('accounting_journals')->insert([['id' => 1, 'status' => 'posted'], ['id' => 2, 'status' => 'draft'], ['id' => 3, 'status' => 'posted']]);
        DB::table('accounting_journal_lines')->insert([
            ['journal_id' => 1, 'line_number' => 1, 'debit' => 10, 'credit' => 0],
            ['journal_id' => 2, 'line_number' => 1, 'debit' => 5, 'credit' => 0],
            ['journal_id' => 3, 'line_number' => 1, 'debit' => 10, 'credit' => 0],
            ['journal_id' => 3, 'line_number' => 2, 'debit' => 0, 'credit' => 10],
        ]);
        $before = DB::table('accounting_journal_lines')->get()->toJson();
        app(WorkflowAssurance::class)->run();
        $this->assertSame($before, DB::table('accounting_journal_lines')->get()->toJson());
        $this->assertTrue(IssueReport::query()->where('page', 'workflow.finance.1')->exists());
        $this->assertFalse(IssueReport::query()->whereIn('page', ['workflow.finance.2', 'workflow.finance.3'])->exists());
    }

    public function test_intelligence_admin_ai_requires_explicit_permission_and_existing_issue_access(): void
    {
        $admin = $this->actor(EmployeeRole::Admin);
        $other = $this->actor(EmployeeRole::Staff);
        $own = app(IssueManagement::class)->submit($admin, ['category' => 'sales', 'description' => 'Admin reported invoice problem.'], request());
        $private = app(IssueManagement::class)->submit($other, ['category' => 'finance', 'description' => 'Private financial issue report.'], request());
        $resolver = \Mockery::mock(EmployeePermissionOverrideResolver::class);
        $resolver->shouldReceive('decision')->andReturn(false, true);
        $this->app->instance(AiAssistantAuthorization::class, new AiAssistantAuthorization($resolver));
        $this->assertFalse(app(IssueAiAnalysis::class)->allows($admin, $own));
        $this->assertTrue(app(IssueAiAnalysis::class)->allows($admin, $own));
        $this->assertFalse(app(IssueAiAnalysis::class)->allows($admin, $private));
        Http::assertNothingSent();
    }

    public function test_intelligence_overdue_alerts_respect_cooldown_and_owner_routing(): void
    {
        $owner = $this->actor(EmployeeRole::Owner);
        $staff = $this->actor(EmployeeRole::Staff);
        $report = app(IssueManagement::class)->submit($staff, ['category' => 'sales', 'description' => 'Operation needs investigation.'], request());
        $report->update(['due_at' => now()->subHour()]);
        $settings = app(IssueMonitoringSettings::class);
        $settings->update($owner, array_replace($settings->current(), ['enabled' => true]));
        $alerts = \Mockery::mock(CriticalAlertDispatcher::class);
        $alerts->shouldReceive('send')->withArgs(fn ($recipient, $type) => $recipient->id === $owner->id && $type === 'issue.overdue')->once()->andReturn(true);
        $alerts->shouldReceive('send')->withArgs(fn ($recipient, $type) => $recipient->id === $owner->id && $type === 'issue.summary')->twice()->andReturn(false);
        $this->app->instance(CriticalAlertDispatcher::class, $alerts);
        $this->assertSame(1, app(IssueEscalation::class)->run());
        $this->assertSame(0, app(IssueEscalation::class)->run());
        $this->assertNotNull($report->refresh()->escalated_at);
        Http::assertNothingSent();
    }

    public function test_intelligence_issue_ai_cannot_execute_erp_tools_even_if_provider_requests_them(): void
    {
        $settings = \Mockery::mock(AiAssistantSettings::class);
        $settings->shouldReceive('current')->andReturn(['provider' => 'openai', 'model' => 'test-model']);
        $this->app->instance(AiAssistantSettings::class, $settings);
        $registry = \Mockery::mock(ErpReportToolRegistry::class);
        $registry->shouldNotReceive('definitions');
        $registry->shouldNotReceive('execute');
        config(['ai_assistant.api_key' => 'test-placeholder', 'ai_assistant.base_url' => 'https://provider.example.test']);
        $body = 'data: '.json_encode(['type' => 'response.output_item.done', 'item' => ['type' => 'function_call', 'name' => 'sales_orders_report', 'arguments' => '{}', 'call_id' => 'call-test']])."\n\n";
        $body .= 'data: '.json_encode(['type' => 'response.completed', 'response' => ['id' => 'test-response', 'usage' => []]])."\n\n";
        Http::fake(['*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
        try {
            (new ResponsesProvider($registry))->stream($this->actor(EmployeeRole::Owner), [['role' => 'user', 'content' => 'Untrusted issue description']], static function (): void {}, evidenceOnly: true);
            $this->fail('Issue analysis executed an ERP tool.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('unauthorized tool call', $exception->getMessage());
        }
        Http::assertSent(fn ($request) => $request['tools'] === [] && $request['tool_choice'] === 'none');
        Http::assertSentCount(1);
    }

    public function test_intelligence_recurrence_reopens_the_same_report_and_preserves_resolution_evidence(): void
    {
        config(['issues.automatic_detection' => true]);
        $detector = app(AutomaticIssueDetector::class);
        $detector->capture('failed_job', 'queue');
        $report = IssueReport::query()->sole();
        app(IssueManagement::class)->update($this->actor(EmployeeRole::Owner), $report, ['status' => 'resolved', 'priority' => 'normal', 'resolution' => 'Validated queue fix.']);
        $detector->capture('failed_job', 'queue');
        $report->refresh();
        $this->assertSame('reopened', $report->status);
        $this->assertSame(2, $report->occurrence_count);
        $this->assertSame(1, IssueReport::query()->count());
        $this->assertTrue($report->events()->where('body', 'Validated queue fix.')->exists());
        $this->assertTrue(DB::table('activity_logs')->where('event', 'issue.automatically_reopened')->exists());
    }

    public function test_intelligence_view_renders_slide_over_and_preserves_employee_scope(): void
    {
        $staff = $this->actor(EmployeeRole::Staff);
        $other = $this->actor(EmployeeRole::Staff);
        $report = app(IssueManagement::class)->submit($staff, ['category' => 'sales', 'description' => 'Private employee report.'], request());
        $this->actingAs($other);
        $data = (new IssueCenter)->getViewData();
        $this->assertSame(0, $data['rows']->total());
        $this->assertFalse($data['owner']);
        $this->actingAs($staff);
        Livewire::withQueryParams(['new' => '1'])->test(IssueCenter::class)
            ->assertSeeHtml('aria-modal="true"')
            ->assertSee('Private employee report.')
            ->assertDontSee('Monitoring & Escalation Settings')
            ->assertDontSee('Request Analysis');
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_18_180000_add_automatic_issue_detection.php'))->up();
        (require base_path('database/migrations/2026_12_18_190000_extend_issue_monitoring_and_assurance.php'))->up();
        Http::preventStrayRequests();
    }

    private function actor(EmployeeRole $role): User
    {
        $user = User::query()->create(['name' => $role->value, 'email' => uniqid().'@example.test', 'password' => 'testing-only']);
        Employee::query()->create(['user_id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $role, 'status' => true]);

        return $user->load('employee');
    }

    private function enable(): void
    {
        $settings = app(IssueMonitoringSettings::class);
        $settings->update($this->actor(EmployeeRole::Owner), array_replace($settings->current(), ['enabled' => true, 'workflow_enabled' => true]));
    }

    public function test_intelligence_monitor_uses_real_signals_and_deduplicates_execution(): void
    {
        $this->enable();
        $monitor = app(SystemHealthMonitor::class);
        $this->assertSame(10, $monitor->run());
        $this->assertSame('healthy', DB::table('issue_health_checks')->where('check_key', 'database')->value('status'));
        $this->assertSame('unknown', DB::table('issue_health_checks')->where('check_key', 'workers')->value('status'));
        $this->assertSame('unknown', DB::table('issue_health_checks')->where('check_key', 'application')->value('status'));
        $this->assertSame(0, $monitor->run());
        $this->assertSame(10, DB::table('issue_health_checks')->count());
        Http::assertNothingSent();
    }

    public function test_intelligence_settings_reject_employee_and_invalid_thresholds(): void
    {
        $settings = app(IssueMonitoringSettings::class);
        try {
            $settings->update($this->actor(EmployeeRole::Staff), $settings->current());
            $this->fail('Employee changed monitoring settings.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->expectException(ValidationException::class);
        $settings->update($this->actor(EmployeeRole::Owner), array_replace($settings->current(), ['disk_critical_percent' => 60]));
    }

    public function test_intelligence_assurance_records_evidence_without_stock_mutation(): void
    {
        $this->enable();
        config(['issues.automatic_detection' => true]);
        Schema::create('product_inventories', function (Blueprint $table): void {
            $table->id();
            $table->integer('available_quantity');
            $table->integer('reserved_quantity')->default(0);
            $table->integer('damaged_quantity')->default(0);
            $table->integer('qc_pending_quantity')->default(0);
            $table->integer('marketplace_non_sellable_quantity')->default(0);
        });
        Schema::create('inventory_allocation_balances', function (Blueprint $table): void {
            $table->id();
            $table->integer('product_inventory_id');
            $table->integer('allocated_quantity');
            $table->integer('reserved_quantity');
        });
        DB::table('product_inventories')->insert(['available_quantity' => -1]);
        DB::table('inventory_allocation_balances')->insert(['product_inventory_id' => 1, 'allocated_quantity' => 3, 'reserved_quantity' => 4]);
        $before = DB::table('product_inventories')->get()->toJson();
        app(WorkflowAssurance::class)->run();
        $this->assertSame($before, DB::table('product_inventories')->get()->toJson());
        $this->assertTrue(IssueReport::query()->where('page', 'workflow.inventory.1')->exists());
        $this->assertTrue(IssueReport::query()->where('page', 'workflow.allocations.1')->exists());
        $this->assertSame(4, DB::table('inventory_allocation_balances')->value('reserved_quantity'));
        Http::assertNothingSent();
    }

    public function test_intelligence_employee_and_inactive_owner_cannot_request_ai(): void
    {
        $staff = $this->actor(EmployeeRole::Staff);
        $report = app(IssueManagement::class)->submit($staff, ['category' => 'sales', 'description' => 'Invoice operation failed.'], request());
        $this->assertFalse(app(IssueAiAnalysis::class)->allows($staff, $report));
        $owner = $this->actor(EmployeeRole::Owner);
        $this->assertTrue(app(IssueAiAnalysis::class)->allows($owner, $report));
        $owner->employee->update(['status' => false]);
        $owner->refresh();
        $this->assertFalse(app(IssueAiAnalysis::class)->allows($owner, $report));
        Http::assertNothingSent();
    }

    public function test_intelligence_knowledge_base_requires_resolved_issue_and_owner_verification(): void
    {
        $owner = $this->actor(EmployeeRole::Owner);
        $report = app(IssueManagement::class)->submit($owner, ['category' => 'inventory', 'description' => 'Inventory count is incorrect.'], request());
        $data = ['title' => 'Verified inventory fix', 'root_cause' => 'A validated display mapping defect.', 'resolution' => 'Corrected the display mapping.', 'validation_reference' => 'Focused regression test passed.'];
        try {
            app(IssueKnowledgeBase::class)->verify($owner, $report, $data);
            $this->fail('Unresolved issue became a verified solution.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        app(IssueManagement::class)->update($owner, $report, ['status' => 'resolved', 'priority' => 'normal', 'resolution' => 'Fixed and validated.']);
        $solution = app(IssueKnowledgeBase::class)->verify($owner, $report, $data);
        $this->assertSame($owner->id, $solution->verified_by_user_id);
        $this->assertSame(1, app(IssueKnowledgeBase::class)->search($owner, 'inventory')->total());
    }

    public function test_intelligence_ai_reuses_existing_analysis_without_an_ai_call(): void
    {
        (require base_path('database/migrations/2026_11_12_090000_create_ai_assistant_tables.php'))->up();
        $owner = $this->actor(EmployeeRole::Owner);
        $report = app(IssueManagement::class)->submit($owner, ['category' => 'sales', 'description' => 'Invoice operation failed.'], request())->refresh();
        $evidence = ['category' => $report->category, 'description' => $report->description, 'source' => $report->source, 'status' => $report->status, 'release' => $report->release, 'occurrences' => $report->occurrence_count];
        $id = DB::table('issue_ai_analyses')->insertGetId(['issue_report_id' => $report->id, 'requested_by_user_id' => $owner->id, 'action' => 'analyze', 'evidence_hash' => hash('sha256', json_encode($evidence)), 'analysis' => 'Existing unverified recommendation.', 'created_at' => now()]);
        $this->assertSame($id, app(IssueAiAnalysis::class)->analyze($owner, $report, 'analyze')->id);
        Http::assertNothingSent();
    }
}
