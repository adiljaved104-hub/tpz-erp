<?php

namespace Tests\Feature\Weather;

use App\Enums\EmployeeRole;
use App\Filament\Pages\Administration\HeaderWeatherPreferences;
use App\Filament\Pages\Administration\HeaderWeatherSettings as OwnerPage;
use App\Models\Employee;
use App\Models\HeaderWeatherSetting;
use App\Models\User;
use App\Services\Preferences\UserUiPreferenceService;
use App\Services\Weather\HeaderWeather;
use App\Services\Weather\HeaderWeatherSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class HeaderWeatherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Focused disposable SQLite fixture, never an operational database.
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Weather tests require disposable SQLite :memory:.');
        }
        config(['cache.default' => 'array', 'header_weather.api_key' => 'test-server-only-key']);
        Http::preventStrayRequests();
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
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
        Schema::create('user_ui_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('preference_key');
            $table->json('preference_value');
            $table->timestamps();
            $table->unique(['user_id', 'preference_key']);
        });
        Schema::create('activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('event');
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('properties')->nullable();
            $table->text('description')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_14_120000_create_header_weather_settings_table.php'))->up();
    }

    private function user(EmployeeRole $role = EmployeeRole::Staff): User
    {
        $n = User::query()->count() + 1;
        $user = User::query()->create(['name' => "Test $n", 'email' => "weather$n@example.test", 'password' => 'test-only-password']);
        Employee::query()->create(['user_id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $role, 'status' => true]);

        return $user;
    }

    private function enable(): void
    {
        HeaderWeatherSetting::query()->create(['id' => 1, 'enabled' => true, 'provider_approved' => true, 'offices' => config('header_weather.offices')]);
    }

    private function selectOffice(User $user, string $office = 'dubai'): void
    {
        app(UserUiPreferenceService::class)->put($user, UserUiPreferenceService::HEADER_WEATHER, ['enabled', 'office:'.$office]);
    }

    public function test_defaults_are_disabled_and_no_provider_or_browser_requests_are_triggered(): void
    {
        $user = $this->user();
        $this->selectOffice($user);
        $weather = app(HeaderWeather::class);
        $this->assertNull($weather->state($user));
        $weather->refresh('dubai');
        Http::assertNothingSent();
        $this->assertFalse(app(HeaderWeatherSettings::class)->effective()['enabled']);
        $this->assertSame(['islamabad', 'dubai'], array_keys($weather->offices()));
    }

    public function test_office_weather_is_shared_coalesced_and_credentials_never_enter_header_state(): void
    {
        $this->freezeTime();
        $this->enable();
        $one = $this->user();
        $two = $this->user();
        $this->selectOffice($one);
        $this->selectOffice($two);
        Http::fake(['api.weatherapi.com/*' => Http::response(['current' => ['last_updated_epoch' => now()->timestamp, 'condition' => ['code' => 1273], 'is_day' => 0]])]);
        $weather = app(HeaderWeather::class);
        $weather->refresh('dubai');
        $weather->refresh('dubai');
        $this->assertSame($weather->state($one), $weather->state($two));
        $this->assertSame('thunderstorm', $weather->state($one)['condition']);
        $this->assertSame(now()->addMinutes(30)->timestamp * 1000, $weather->state($one)['expiresAt']);
        $this->assertStringNotContainsString('test-server-only-key', json_encode($weather->state($one)));
        $this->assertSame(['condition', 'expiresAt'], array_keys($weather->state($one)));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.weatherapi.com/v1/current.json?')
            && array_keys($request->data()) === ['key', 'q']);
        $this->travel(31)->minutes();
        $this->assertNull($weather->state($one));
    }

    public function test_scheduler_jitter_does_not_require_waiting_another_thirty_minutes(): void
    {
        $this->freezeTime();
        $this->enable();
        $user = $this->user();
        $this->selectOffice($user);
        Http::fake(fn () => Http::response(['current' => ['last_updated_epoch' => now()->timestamp, 'condition' => ['code' => 1183], 'is_day' => 1]]));

        $this->artisan('weather:refresh-header')->assertSuccessful();
        $this->travel(1799)->seconds();
        $this->artisan('weather:refresh-header')->assertSuccessful();
        Http::assertSentCount(1);

        $this->travel(5)->minutes();
        $this->artisan('weather:refresh-header')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame('rainy', app(HeaderWeather::class)->state($user)['condition']);
    }

    public function test_provider_failure_is_silent_and_backed_off_without_retries(): void
    {
        $this->enable();
        $user = $this->user();
        $this->selectOffice($user);
        Http::fake(['*' => Http::response([], 503)]);
        app(HeaderWeather::class)->refresh('dubai');
        app(HeaderWeather::class)->refresh('dubai');
        $this->assertNull(app(HeaderWeather::class)->state($user));
        Http::assertSentCount(1);
    }

    public function test_scheduler_fetches_only_active_selected_offices_and_global_off_stops_cached_effects(): void
    {
        $this->enable();
        Http::fake(['*' => Http::response(['current' => ['last_updated_epoch' => now()->timestamp, 'condition' => ['code' => 1000], 'is_day' => 0]])]);
        $this->artisan('weather:refresh-header')->assertSuccessful();
        Http::assertNothingSent();
        $owner = $this->user(EmployeeRole::Owner);
        $employee = $this->user();
        $this->selectOffice($employee, 'islamabad');
        $this->artisan('weather:refresh-header')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame('clear-night', app(HeaderWeather::class)->state($employee)['condition']);
        app(HeaderWeatherSettings::class)->save($owner, ['enabled' => false, 'provider_approved' => true, 'offices' => config('header_weather.offices')]);
        $this->assertNull(app(HeaderWeather::class)->state($employee));
        Http::assertSentCount(1);
    }

    public function test_stale_unknown_malformed_and_oversize_weather_is_never_displayed(): void
    {
        $this->enable();
        $user = $this->user();
        $this->selectOffice($user);
        foreach ([['last_updated_epoch' => now()->subHour()->timestamp, 'condition' => ['code' => 1000], 'is_day' => 1],
            ['last_updated_epoch' => now()->timestamp, 'condition' => ['code' => 1234], 'is_day' => 1],
            ['last_updated_epoch' => now()->timestamp, 'condition' => ['code' => '1000'], 'is_day' => 1],
            ['last_updated_epoch' => now()->timestamp, 'condition' => ['code' => 1000], 'is_day' => null],
        ] as $current) {
            Cache::flush();
            Http::fake(['*' => Http::response(['current' => $current])]);
            app(HeaderWeather::class)->refresh('dubai');
            $this->assertNull(app(HeaderWeather::class)->state($user));
        }
        Cache::flush();
        Http::fake(['*' => Http::response(str_repeat('x', 65537))]);
        app(HeaderWeather::class)->refresh('dubai');
        $this->assertNull(app(HeaderWeather::class)->state($user));
    }

    public function test_deactivated_offices_and_unexpected_cache_fields_cannot_leak_into_the_header(): void
    {
        $this->enable();
        $owner = $this->user(EmployeeRole::Owner);
        $this->selectOffice($owner);
        $key = 'header-weather:weatherapi:'.hash('sha256', json_encode([25.20, 55.27]));
        Cache::put($key, ['condition' => 'snowy', 'expiresAt' => now()->addMinute()->timestamp * 1000, 'unexpected' => 'must-not-render']);
        $this->assertSame(['condition', 'expiresAt'], array_keys(app(HeaderWeather::class)->state($owner)));
        $offices = config('header_weather.offices');
        $offices[1]['active'] = false;
        app(HeaderWeatherSettings::class)->save($owner, ['enabled' => true, 'provider_approved' => true, 'offices' => $offices]);
        $this->assertNull(app(HeaderWeather::class)->state($owner));
        $this->artisan('weather:refresh-header')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_only_owner_can_manage_global_settings_and_offices(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $settings = app(HeaderWeatherSettings::class);
        $offices = config('header_weather.offices');
        $offices[0]['active'] = false;
        $offices[] = ['code' => 'new-office', 'label' => 'Owner configured office', 'latitude' => 30, 'longitude' => 60, 'active' => true];
        $settings->save($owner, ['enabled' => false, 'provider_approved' => false, 'offices' => $offices]);
        $this->assertSame(['dubai', 'new-office'], array_keys(app(HeaderWeather::class)->offices()));
        $this->assertDatabaseHas('activity_logs', ['event' => 'weather.settings_updated', 'actor_user_id' => $owner->id]);
        $this->expectException(HttpException::class);
        $settings->save($this->user(EmployeeRole::Admin), ['enabled' => true, 'provider_approved' => true, 'offices' => $offices]);
    }

    public function test_activation_needs_owner_commercial_approval_and_server_credentials(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        foreach ([[false, 'key'], [true, null]] as [$approved, $key]) {
            config(['header_weather.api_key' => $key]);
            try {
                app(HeaderWeatherSettings::class)->save($owner, ['enabled' => true, 'provider_approved' => $approved, 'offices' => config('header_weather.offices')]);
                $this->fail('Unapproved/unconfigured activation was allowed.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('header_weather_settings', 0);
            }
        }
        Http::assertNothingSent();
    }

    public function test_personal_office_selection_is_validated_and_cannot_change_another_employee(): void
    {
        $one = $this->user();
        $two = $this->user();
        Livewire::actingAs($one)->test(HeaderWeatherPreferences::class)
            ->set('enabled', true)->set('officeCode', 'dubai')->call('save')->assertHasNoErrors();
        $this->assertSame(['enabled' => true, 'office' => 'dubai'], app(HeaderWeather::class)->preference($one));
        $this->assertSame(['enabled' => false, 'office' => ''], app(HeaderWeather::class)->preference($two));
        Livewire::actingAs($one)->test(HeaderWeatherPreferences::class)
            ->set('officeCode', 'unconfigured-location')->call('save')->assertHasErrors('officeCode');
        $this->assertSame('dubai', app(HeaderWeather::class)->preference($one)['office']);
        Livewire::actingAs($one)->test(HeaderWeatherPreferences::class)
            ->set('enabled', false)->set('officeCode', 'deactivated-office')->call('save')->assertHasNoErrors();
        $this->assertFalse(app(HeaderWeather::class)->preference($one)['enabled']);
        Livewire::actingAs($one)->test(OwnerPage::class)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_weatherapi_conditions_use_actual_local_day_night_and_unknown_is_not_guessed(): void
    {
        foreach ([1000 => 'sunny', 1009 => 'cloudy', 1183 => 'rainy', 1213 => 'snowy', 1135 => 'foggy', 1273 => 'thunderstorm'] as $code => $condition) {
            $this->assertSame($condition, HeaderWeather::condition($code, true));
        }
        $this->assertSame('clear-night', HeaderWeather::condition(1000, false));
        $this->assertNull(HeaderWeather::condition(1234, true));
    }

    public function test_weather_disclaimer_is_accessible_in_header_and_preferences_without_provider_requests(): void
    {
        $user = $this->user();
        $this->actingAs($user)->withoutVite();
        $header = view('filament.hooks.header-weather')->render();
        $this->assertStringContainsString('Weather info', $header);
        $this->assertStringContainsString('Weather information and disclaimer', $header);
        $this->assertStringContainsString('data-weather-disclaimer', $header);
        $this->assertStringContainsString('WeatherAPI.com', $header);
        $this->assertStringContainsString('may differ', $header);
        $this->assertStringContainsString('safety-critical', $header);
        $this->assertStringContainsString('marine navigation', $header);
        $this->assertStringContainsString('official meteorological services', $header);
        $this->assertStringNotContainsString('test-server-only-key', $header);
        Livewire::actingAs($user)->test(HeaderWeatherPreferences::class)
            ->assertSee('Weather information notice')->assertSee('emergency planning');
        Http::assertNothingSent();
    }

    public function test_additive_schema_can_rollback_when_empty_but_retains_owner_configuration(): void
    {
        $migration = require database_path('migrations/2026_12_14_120000_create_header_weather_settings_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('header_weather_settings'));
        $migration->up();
        $this->enable();
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }
}
