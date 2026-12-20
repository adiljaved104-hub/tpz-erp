<?php

namespace Tests\Feature\Authentication;

use App\Enums\AuthenticationOtpPurpose;
use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuthenticationOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PortalOtpLoginTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return PortalAccessTest::roles();
    }

    #[DataProvider('roles')]
    public function test_verified_otp_uses_employee_portal_or_preserves_required_management_mfa(EmployeeRole $role, string $portal): void
    {
        $user = User::factory()->create(['email' => 'portal@techpointzone.com', 'password_changed_at' => now()]);
        Employee::factory()->role($role)->create(['user_id' => $user->id, 'email' => $user->email]);
        $this->mock(AuthenticationOtpService::class, function ($mock) use ($user): void {
            $mock->shouldReceive('verify')->once()->with('portal-challenge', AuthenticationOtpPurpose::Login, '123456')->andReturn($user);
        });
        $response = $this->withSession([
            'auth_otp.login_challenge' => 'portal-challenge',
            'url.intended' => route('portal.management'),
        ])->post(route('auth.otp.verify.submit'), ['code' => '123456']);

        $response->assertSessionMissing('auth_otp.login_challenge');
        if ($portal === 'management') {
            $response->assertRedirect(route('filament.admin.auth.login'))
                ->assertSessionHas('auth_security.passwordless_mfa_proof.user_id', $user->id);
            $this->assertGuest();
        } else {
            $response->assertRedirect(route('portal.employee'))
                ->assertSessionMissing('url.intended');
            $this->assertAuthenticatedAs($user);
            $this->get($response->headers->get('Location'))->assertRedirect(filament()->getPanel('employee')->getUrl());
        }
    }
}
