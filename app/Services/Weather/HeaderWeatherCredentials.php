<?php

namespace App\Services\Weather;

use App\Models\HeaderWeatherSetting;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

class HeaderWeatherCredentials
{
    /** Internal provider use only. Never bind this value to a view or Livewire property. */
    public function key(): ?string
    {
        try {
            $row = HeaderWeatherSetting::query()->find(1);
            if ($row && filled($row->getRawOriginal('api_key_encrypted'))) {
                return $row->api_key_encrypted; // Decryption errors fail closed, not silent fallback.
            }
            $fallback = config('header_weather.api_key');

            return is_string($fallback) && $fallback !== '' ? $fallback : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function configured(): bool
    {
        return $this->key() !== null;
    }

    public function status(): string
    {
        $key = $this->key();
        if ($key === null) {
            return 'Not Configured';
        }
        $status = Cache::get($this->statusKey($key));

        return in_array($status, ['Connected', 'Failed'], true) ? $status : 'Not Tested';
    }

    public function recordConnection(#[SensitiveParameter] string $key, bool $connected): void
    {
        Cache::put($this->statusKey($key), $connected ? 'Connected' : 'Failed', now()->addMinutes(30));
    }

    public function hasSavedKey(): bool
    {
        return filled(HeaderWeatherSetting::query()->find(1)?->getRawOriginal('api_key_encrypted'));
    }

    public function save(User $actor, #[SensitiveParameter] mixed $key): void
    {
        abort_unless(HeaderWeatherSettings::owner($actor), 403);
        if (! is_string($key) || ! preg_match('/^[A-Za-z0-9_-]{16,256}$/D', $key)) {
            throw ValidationException::withMessages(['apiKey' => 'Enter a valid WeatherAPI key.']);
        }
        DB::transaction(function () use ($actor, $key): void {
            DB::table('header_weather_settings')->insertOrIgnore([
                'id' => 1, 'enabled' => false, 'provider_approved' => false,
                'offices' => json_encode(config('header_weather.offices', [])),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $row = HeaderWeatherSetting::query()->lockForUpdate()->findOrFail(1);
            $row->api_key_encrypted = $key;
            $row->updated_by_user_id = $actor->id;
            $row->save();
            app(ActivityLogger::class)->log('weather.api_key_saved', $actor, $row);
        });
    }

    public function remove(User $actor): void
    {
        abort_unless(HeaderWeatherSettings::owner($actor), 403);
        DB::transaction(function () use ($actor): void {
            $row = HeaderWeatherSetting::query()->lockForUpdate()->find(1);
            if ($row) {
                $row->api_key_encrypted = null;
                $row->updated_by_user_id = $actor->id;
                $row->save();
                app(ActivityLogger::class)->log('weather.api_key_removed', $actor, $row);
            }
        });
    }

    private function statusKey(#[SensitiveParameter] string $key): string
    {
        // Internal cache identity only; never return this identifier to users or logs.
        return 'header-weather:connection:'.hash_hmac('sha256', $key, (string) config('app.key'));
    }
}
