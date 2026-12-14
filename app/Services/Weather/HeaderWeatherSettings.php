<?php

namespace App\Services\Weather;

use App\Enums\EmployeeRole;
use App\Models\HeaderWeatherSetting;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class HeaderWeatherSettings
{
    public static function owner(?User $user): bool
    {
        return $user?->employee?->status === true && $user->employee->role === EmployeeRole::Owner;
    }

    public function effective(): array
    {
        try {
            $row = HeaderWeatherSetting::query()->find(1);

            return $row ? $row->only(['enabled', 'provider_approved', 'offices'])
                : ['enabled' => false, 'provider_approved' => false, 'offices' => config('header_weather.offices', [])];
        } catch (Throwable) {
            return ['enabled' => false, 'provider_approved' => false, 'offices' => []];
        }
    }

    public function save(User $actor, array $data): void
    {
        abort_unless(self::owner($actor), 403);
        $valid = Validator::make($data, [
            'enabled' => ['required', 'boolean'],
            'provider_approved' => ['required', 'boolean'],
            'offices' => ['required', 'array', 'list', 'min:1', 'max:16'],
            'offices.*' => ['array:code,label,latitude,longitude,active'],
            'offices.*.code' => ['required', 'string', 'regex:/^[a-z0-9_-]{1,40}$/D', 'distinct'],
            'offices.*.label' => ['required', 'string', 'max:80'],
            'offices.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'offices.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'offices.*.active' => ['required', 'boolean'],
        ])->validate();
        if ($valid['enabled'] && ! $valid['provider_approved']) {
            throw ValidationException::withMessages(['provider_approved' => 'Owner approval of commercial provider use is required.']);
        }
        if ($valid['enabled'] && ! filled(config('header_weather.api_key'))) {
            throw ValidationException::withMessages(['enabled' => 'Configure approved commercial provider credentials server-side before enabling.']);
        }
        DB::transaction(function () use ($valid, $actor): void {
            DB::table('header_weather_settings')->insertOrIgnore([
                'id' => 1, 'enabled' => false, 'provider_approved' => false, 'offices' => '[]',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $row = HeaderWeatherSetting::query()->lockForUpdate()->findOrFail(1);
            $valid['offices'] = array_map(fn ($office) => [...$office, 'active' => (bool) $office['active']], $valid['offices']);
            $row->fill([...$valid, 'updated_by_user_id' => $actor->id])->save();
            app(ActivityLogger::class)->log('weather.settings_updated', $actor, $row, [
                'enabled' => $valid['enabled'], 'provider_approved' => $valid['provider_approved'],
                'offices' => array_column($valid['offices'], 'code'),
            ]);
        });
    }
}
