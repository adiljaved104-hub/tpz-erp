<?php

namespace App\Services\Weather;

use App\Models\User;
use App\Services\Preferences\UserUiPreferenceService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class HeaderWeather
{
    public const MAX_AGE = 1800;

    public const CONDITIONS = ['sunny', 'cloudy', 'rainy', 'snowy', 'thunderstorm', 'foggy', 'clear-night'];

    public function offices(): array
    {
        $configured = app(HeaderWeatherSettings::class)->effective()['offices'];
        $offices = [];
        foreach (is_array($configured) ? array_slice($configured, 0, 16) : [] as $office) {
            $code = is_array($office) ? ($office['code'] ?? null) : null;
            if (! is_string($code) || ! preg_match('/^[a-z0-9_-]{1,40}$/D', $code) || ! is_array($office) || ($office['active'] ?? false) !== true) {
                continue;
            }
            $lat = filter_var($office['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
            $lon = filter_var($office['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
            if (! is_string($office['label'] ?? null) || trim($office['label']) === '' || mb_strlen($office['label']) > 80
                || $lat === false || $lon === false || abs($lat) > 90 || abs($lon) > 180) {
                continue;
            }
            $offices[$code] = ['label' => $office['label'], 'latitude' => round($lat, 2), 'longitude' => round($lon, 2)];
        }

        return $offices;
    }

    public function preference(User $user): array
    {
        $values = app(UserUiPreferenceService::class)->get($user, UserUiPreferenceService::HEADER_WEATHER);
        $office = collect($values)->first(fn ($value) => str_starts_with($value, 'office:'));

        return ['enabled' => in_array('enabled', $values, true), 'office' => $office ? substr($office, 7) : ''];
    }

    /** Cache-only presentation path. Never call a weather provider from a page request. */
    public function state(?User $user): ?array
    {
        try {
            $settings = app(HeaderWeatherSettings::class)->effective();
            if (! $settings['enabled'] || ! $settings['provider_approved'] || ! $user?->employee?->status) {
                return null;
            }
            $preference = $this->preference($user);
            $office = $this->offices()[$preference['office']] ?? null;
            if (! $preference['enabled'] || ! $office) {
                return null;
            }
            $cached = Cache::get($this->key($office));
            if (! is_array($cached) || ! in_array($cached['condition'] ?? null, self::CONDITIONS, true)
                || ! is_int($cached['expiresAt'] ?? null) || $cached['expiresAt'] <= now()->getTimestampMs()
                || $cached['expiresAt'] > now()->addSeconds(self::MAX_AGE)->getTimestampMs()) {
                return null;
            }

            return ['condition' => $cached['condition'], 'expiresAt' => $cached['expiresAt']];
        } catch (Throwable) {
            return null; // A decorative feature must never break the ERP header.
        }
    }

    /** Only the scheduler/explicit command calls this; shared by office, not employee. */
    public function refresh(string $code): void
    {
        try {
            $office = $this->offices()[$code] ?? null;
            $apiKey = config('header_weather.api_key');
            $settings = app(HeaderWeatherSettings::class)->effective();
            if (! $settings['enabled'] || ! $settings['provider_approved'] || ! $office || ! is_string($apiKey) || $apiKey === '') {
                return;
            }
            $key = $this->key($office);
            if (! Cache::add($key.':attempt', true, now()->addMinutes(30))) {
                return; // Atomic coalescing and failure backoff; no retries or stampede.
            }
            $response = Http::acceptJson()->connectTimeout(1)->timeout(3)->withoutRedirecting()
                ->withOptions(['stream' => true, 'read_timeout' => 2])
                ->get('https://customer-api.open-meteo.com/v1/forecast', [
                    'apikey' => $apiKey, 'latitude' => $office['latitude'], 'longitude' => $office['longitude'],
                    'current' => 'weather_code,is_day', 'timeformat' => 'unixtime', 'forecast_days' => 1,
                ]);
            if (! $response->successful()) {
                return;
            }
            $body = $response->toPsrResponse()->getBody();
            try {
                $raw = $body->read(65537);
            } finally {
                $body->close();
            }
            if (strlen($raw) > 65536) {
                return;
            }
            $current = json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['current'] ?? null;
            if (! is_array($current) || ! is_int($current['weather_code'] ?? null)
                || ! in_array($current['is_day'] ?? null, [0, 1], true) || ! is_int($current['time'] ?? null)) {
                return;
            }
            $condition = self::condition($current['weather_code'], $current['is_day'] === 1);
            $observed = $current['time'];
            if (! $condition || $observed > now()->timestamp + 300 || $observed <= now()->timestamp - self::MAX_AGE) {
                return;
            }
            $expires = now()->timestamp + self::MAX_AGE;
            Cache::put($key, ['condition' => $condition, 'expiresAt' => $expires * 1000], now()->setTimestamp($expires));
        } catch (Throwable) {
            // No API keys, office coordinates, response bodies or user data in logs.
        }
    }

    public static function condition(int $code, bool $day): ?string
    {
        return match (true) {
            in_array($code, [0, 1], true) => $day ? 'sunny' : 'clear-night',
            in_array($code, [2, 3], true) => 'cloudy',
            in_array($code, [45, 48], true) => 'foggy',
            in_array($code, [71, 73, 75, 77, 85, 86], true) => 'snowy',
            in_array($code, [51, 53, 55, 56, 57, 61, 63, 65, 66, 67, 80, 81, 82], true) => 'rainy',
            in_array($code, [95, 96, 99], true) => 'thunderstorm',
            default => null,
        };
    }

    private function key(array $office): string
    {
        return 'header-weather:'.hash('sha256', json_encode([$office['latitude'], $office['longitude']]));
    }
}
