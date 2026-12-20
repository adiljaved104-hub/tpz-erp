<?php

namespace Tests\Feature\Authentication;

use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MainPortalCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return PortalAccessTest::roles();
    }

    #[DataProvider('roles')]
    public function test_main_weather_and_health_center_keep_existing_role_boundaries(EmployeeRole $role, string $portal): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $user = User::factory()->create([
            'email' => fake()->unique()->userName().'@techpointzone.com',
            'password_changed_at' => now(),
        ]);
        Employee::factory()->role($role)->create(['user_id' => $user->id, 'email' => $user->email]);
        $this->actingAs($user);

        if ($role === EmployeeRole::Technician) {
            $this->get('/employee/issue-center')->assertOk();
            $this->get('/employee/issue-center?section=health')->assertForbidden();
            $this->get('/employee/administration/header-weather-settings')->assertForbidden();
            $this->get('/employee/qc-inspections')->assertOk();
        } else {
            $this->get('/'.$portal.'/sales-workspace')->assertOk()
                ->assertSee('data-tpz-header-weather', false)
                ->assertSee('href="'.url('/'.$portal.'/issue-center?new=1').'"', false);
            $this->get('/'.$portal.'/issue-center')->assertOk();
            $health = $this->get('/'.$portal.'/issue-center?section=health');
            $weather = $this->get('/'.$portal.'/administration/header-weather-settings');
            if ($role === EmployeeRole::Owner) {
                $health->assertOk();
                $weather->assertOk();
            } else {
                $health->assertForbidden();
                $weather->assertForbidden();
            }
            $this->get('/admin/issue-center?section=health')
                ->assertRedirect(url('/'.$portal.'/issue-center?section=health'));
        }

        Http::assertNothingSent();
    }
}
