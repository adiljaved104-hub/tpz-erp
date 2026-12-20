<?php

namespace Tests\Feature\Authentication;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeeRole;
use App\Enums\QcPermission;
use App\Http\Responses\Auth\LoginResponse;
use App\Models\Employee;
use App\Models\QcInspection;
use App\Models\User;
use App\Services\Authorization\QcAuthorization;
use App\Services\Portal\PortalAccess;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PortalAccessTest extends TestCase
{
    public static function portals(): array
    {
        return [['management'], ['employee']];
    }

    #[DataProvider('portals')]
    public function test_guest_portal_visits_redirect_to_existing_login_and_json_remains_unauthenticated(string $portal): void
    {
        $this->get(route('portal.'.$portal))->assertRedirect(route('filament.admin.auth.login'));
        $this->assertGuest();
        $this->getJson(route('portal.'.$portal))->assertUnauthorized();
    }

    public static function roles(): array
    {
        return [
            'owner' => [EmployeeRole::Owner, 'management'],
            'admin' => [EmployeeRole::Admin, 'management'],
            'manager' => [EmployeeRole::Manager, 'management'],
            'staff' => [EmployeeRole::Staff, 'employee'],
            'technician' => [EmployeeRole::Technician, 'employee'],
        ];
    }

    private function userFor(EmployeeRole $role): User
    {
        $employee = new Employee;
        $employee->forceFill(['id' => 71, 'role' => $role, 'status' => true]);
        $user = new User;
        $user->forceFill(['id' => 91, 'password_changed_at' => now()]);
        $user->setRelation('employee', $employee);

        return $user;
    }

    #[DataProvider('roles')]
    public function test_portal_routes_and_login_redirect_preserve_user_state(EmployeeRole $role, string $portal): void
    {
        $user = $this->userFor($role);
        $before = $user->getAttributes();
        $employeeBefore = $user->employee->getAttributes();
        $this->assertSame($portal, app(PortalAccess::class)->portalFor($user));
        $this->actingAs($user)->get(route('portal.'.$portal))
            ->assertRedirect(filament()->getPanel('admin')->getUrl());
        $other = $portal === 'management' ? 'employee' : 'management';
        $this->get(route('portal.'.$other))->assertForbidden();
        $request = Request::create('/admin/login');
        $request->setUserResolver(fn () => $user);
        $this->assertSame(route('portal.'.$portal), app(LoginResponse::class)->toResponse($request)->getTargetUrl());
        $this->assertSame($before, $user->getAttributes());
        $this->assertSame($employeeBefore, $user->employee->getAttributes());
    }

    public function test_technician_portal_preserves_qc_permissions_and_assigned_record_scope(): void
    {
        $user = $this->userFor(EmployeeRole::Technician);
        $this->mock(EmployeePermissionOverrideResolver::class, function ($mock): void {
            $mock->shouldReceive('decision')->andReturnNull();
        });
        $qc = app(QcAuthorization::class);
        $inspection = new QcInspection;
        $inspection->forceFill(['technician_user_id' => $user->id]);
        $this->assertTrue($qc->allows($user, QcPermission::View, $inspection));
        $this->assertTrue($qc->allows($user, QcPermission::Update, $inspection));
        $this->assertFalse($qc->allows($user, QcPermission::ViewAll));
        $otherInspection = new QcInspection;
        $otherInspection->forceFill(['technician_user_id' => $user->id + 1]);
        $this->assertFalse($qc->allows($user, QcPermission::Update, $otherInspection));
        $this->actingAs($user)->get(route('portal.employee'))->assertRedirect();
        $this->assertTrue($qc->allows($user, QcPermission::Update, $inspection));
        $this->assertFalse($qc->allows($user, QcPermission::ViewAll));
        $this->assertFalse($qc->allows($user, QcPermission::Update, $otherInspection));
    }
}
