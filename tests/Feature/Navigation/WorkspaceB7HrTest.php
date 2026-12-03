<?php

namespace Tests\Feature\Navigation;

use App\Enums\EmployeeRole;
use App\Filament\Pages\TeamHrWorkspace;
use App\Livewire\Workspaces\EmbeddedAttendance;
use App\Livewire\Workspaces\EmbeddedLeaveManagement;
use App\Models\AttendancePolicy;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Services\Navigation\NavigationPreferenceService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkspaceB7HrTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_tabs_embed_existing_tools_without_a_second_panel_shell(): void
    {
        $owner = Employee::factory()->role(EmployeeRole::Owner)->create()->user;
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($owner, true);
        $workspace = Livewire::test(TeamHrWorkspace::class);
        $tabs = $workspace->viewData('moduleTabs');
        $attendance = $tabs->search(fn (array $tab): bool => $tab['label'] === 'Attendance');
        $leave = $tabs->search(fn (array $tab): bool => $tab['label'] === 'Leave Management');
        $this->assertNotFalse($attendance);
        $this->assertNotFalse($leave);
        $workspace->call('selectModule', (string) $attendance)
            ->assertSee('Record Manual Attendance')->assertSee('tpz-operational-form-dialog', escape: false);
        $this->assertSame(EmbeddedAttendance::class, $workspace->viewData('selectedModuleData')['embeddedPage']);
        $workspace->call('selectModule', (string) $leave)->assertSee('Leave');
        $this->assertSame(EmbeddedLeaveManagement::class, $workspace->viewData('selectedModuleData')['embeddedPage']);
        Livewire::test(EmbeddedAttendance::class)->assertDontSee('class="fi-sidebar"', escape: false);
        Livewire::test(EmbeddedLeaveManagement::class)->assertDontSee('class="fi-sidebar"', escape: false);
    }

    public function test_embedded_attendance_preserves_own_scope_and_rechecks_workspace_authorization(): void
    {
        $staff = Employee::factory()->role(EmployeeRole::Staff)->create()->user;
        $other = Employee::factory()->role(EmployeeRole::Staff)->create()->user;
        $date = now('Asia/Karachi')->toDateString();
        foreach ([$staff, $other] as $user) {
            EmployeeAttendance::query()->create([
                'employee_id' => $user->employee->id, 'attendance_date' => $date,
                'attendance_policy_id' => AttendancePolicy::query()->value('id'), 'status' => 'present',
                'late_minutes' => 0, 'early_departure_minutes' => 0,
                'source' => 'system_derived', 'is_overridden' => false, 'calculated_at' => now(),
            ]);
        }
        $this->actingAs($staff);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(NavigationPreferenceService::class)->setWorkspaceMode($staff, true);
        $page = Livewire::test(EmbeddedAttendance::class)->assertSee('My Attendance')->assertDontSee($other->employee->name);
        $this->assertSame([$staff->employee->id], $page->viewData('rows')->pluck('employee_id')->all());
        $otherRecord = EmployeeAttendance::query()->where('employee_id', $other->employee->id)->sole();
        try {
            Livewire::test(EmbeddedAttendance::class)->call('openCorrection', $otherRecord->id);
            $this->fail('Another employee attendance record must not resolve through this scope.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(EmployeeAttendance::class, $exception->getModel());
        }
        app(NavigationPreferenceService::class)->setWorkspaceMode($staff, false);
        $page->call('$refresh')->assertForbidden();
        $this->assertDatabaseCount('attendance_corrections', 0);
        $this->assertDatabaseCount('employee_attendances', 2);
    }
}
