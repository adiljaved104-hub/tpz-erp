<?php

namespace Tests\Feature\Authentication;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\OrderPermission;
use App\Filament\Pages\SalesWorkspace;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RolePortalWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public static function roles(): array
    {
        return PortalAccessTest::roles();
    }

    private function actor(EmployeeRole $role): User
    {
        $user = User::factory()->create(['email' => fake()->unique()->userName().'@techpointzone.com', 'password_changed_at' => now()]);
        Employee::factory()->role($role)->create(['user_id' => $user->id, 'email' => $user->email]);

        return $user->fresh();
    }

    #[DataProvider('roles')]
    public function test_actual_portal_pages_navigation_and_cross_portal_isolation(EmployeeRole $role, string $portal): void
    {
        $user = $this->actor($role);
        $this->actingAs($user);
        $other = $portal === 'employee' ? 'management' : 'employee';
        $this->get('/'.$other.'/sales-workspace')->assertForbidden();
        if ($role === EmployeeRole::Technician) {
            $this->get('/employee/sales-workspace')->assertForbidden();
            $this->get('/employee')->assertRedirect('/employee/qc-inspections');
            $this->get('/employee/qc-inspections')->assertOk();
        } else {
            $page = $this->get('/'.$portal.'/sales-workspace?tab=overview')->assertOk()->assertSee('Sales Overview');
            if ($role !== EmployeeRole::Owner) {
                $page->assertDontSee('Total (AED)');
            }
            $this->get('/'.$portal)->assertOk();
            $this->assertSame(url('/'.$portal.'/sales-workspace'), SalesWorkspace::getUrl());
        }
        $walk = function ($items) use (&$walk, $portal): void {
            foreach ($items as $item) {
                if ($url = $item->getUrl()) {
                    $this->assertStringStartsWith('/'.$portal.'/', parse_url($url, PHP_URL_PATH).'/');
                }
                $walk($item->getChildItems());
            }
        };
        foreach (Filament::getNavigation() as $group) {
            $walk($group->getItems());
        }
        $this->get('/admin/sales-workspace?tab=orders&search=TEST')->assertRedirect(url('/'.$portal.'/sales-workspace?tab=orders&search=TEST'));
        $this->get('/'.$other)->assertForbidden();
    }

    public function test_guest_workspace_routes_use_their_existing_panel_login(): void
    {
        foreach (['employee', 'management'] as $portal) {
            $this->get('/'.$portal.'/sales-workspace')->assertRedirect(route('filament.'.$portal.'.auth.login'));
        }
    }

    public function test_livewire_update_rechecks_role_after_page_was_loaded(): void
    {
        $user = $this->actor(EmployeeRole::Owner);
        $page = $this->actingAs($user)->get('/management/sales-workspace')->assertOk();
        preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshot = collect($matches[1])->map(fn ($value) => html_entity_decode($value, ENT_QUOTES))
            ->first(fn ($value) => data_get(json_decode($value, true), 'memo.name') === 'app.filament.pages.sales-workspace');
        $this->assertNotNull($snapshot);
        $payload = ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => 'setTab', 'params' => ['overview']]]]]];
        $this->postJson(Livewire::getUpdateUri(), $payload, ['X-Livewire' => 'true'])->assertOk();
        // Emulate a server-signed snapshot issued before /admin became legacy.
        $legacy = json_decode($snapshot, true);
        unset($legacy['checksum']);
        $legacy['memo']['path'] = 'admin/sales-workspace';
        $legacy['checksum'] = Checksum::generate($legacy);
        $oldPayload = $payload;
        $oldPayload['components'][0]['snapshot'] = json_encode($legacy);
        $this->postJson(Livewire::getUpdateUri(), $oldPayload, ['X-Livewire' => 'true'])->assertForbidden();
        $user->employee->update(['role' => EmployeeRole::Staff]);
        $this->actingAs($user->fresh());
        $this->postJson(Livewire::getUpdateUri(), $payload, ['X-Livewire' => 'true'])->assertForbidden();
    }

    public function test_existing_permission_denials_remain_enforced_in_employee_portal_and_legacy_bookmarks(): void
    {
        $user = $this->actor(EmployeeRole::Staff);
        $page = $this->actingAs($user)->get('/employee/sales-workspace?tab=orders')->assertOk();
        preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshot = collect($matches[1])->map(fn ($value) => html_entity_decode($value, ENT_QUOTES))
            ->first(fn ($value) => data_get(json_decode($value, true), 'memo.name') === 'app.filament.pages.sales-workspace');
        $this->assertNotNull($snapshot);
        EmployeePermissionOverride::query()->create([
            'employee_id' => $user->employee->id, 'permission_key' => OrderPermission::View->value,
            'granted_by_user_id' => $this->actor(EmployeeRole::Owner)->id,
            'effect' => EmployeePermissionEffect::Deny, 'reason' => 'Synthetic portal regression denial',
        ]);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($user->employee->id);
        $payload = ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => 'setTab', 'params' => ['orders']]]]]];
        $this->postJson(Livewire::getUpdateUri(), $payload, ['X-Livewire' => 'true'])->assertForbidden();
        $this->get('/employee/sales-workspace?tab=orders')->assertForbidden();
        $this->get('/admin/sales-workspace?tab=orders')->assertRedirect(url('/employee/sales-workspace?tab=orders'));
        $this->get('/employee/orders')->assertForbidden();
        $this->post('/admin/logout')->assertForbidden();
        $this->assertAuthenticatedAs($user);
    }
}
