<?php

namespace App\Services\Weather;

use App\Models\User;
use App\Services\ActivityLogger;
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
        $this->refreshOffice($code);
    }

    public function testConnection(User $actor): string
    {
        abort_unless(HeaderWeatherSettings::owner($actor), 403);
        $code = array_key_first($this->offices());
        if ($code !== null) {
            $this->refreshOffice($code, true);
        }
        $status = app(HeaderWeatherCredentials::class)->status();
        app(ActivityLogger::class)->log('weather.connection_tested', $actor, properties: ['result' => $status]);

        return $status;
    }

    private function refreshOffice(string $code, bool $ownerTest = false): void
    {
        $apiKey = null;
        $attempted = false;
        $connected = false;
        try {
            $office = $this->offices()[$code] ?? null;
            $apiKey = app(HeaderWeatherCredentials::class)->key();
            $settings = app(HeaderWeatherSettings::class)->effective();
            if ((! $ownerTest && (! $settings['enabled'] || ! $settings['provider_approved'])) || ! $office || ! is_string($apiKey) || $apiKey === '') {
                return;
            }
            $key = $this->key($office);
            if (! Cache::add($key.':attempt', true, now()->addMinutes(30))) {
                return; // Atomic coalescing and failure backoff; no retries or stampede.
            }
            $attempted = true;
            $deadline = hrtime(true) + 3_000_000_000;
            $response = Http::acceptJson()->connectTimeout(1)->timeout(3)->withoutRedirecting()
                ->withOptions(['stream' => true, 'read_timeout' => 2])
                ->get('https://api.weatherapi.com/v1/current.json', [
                    'key' => $apiKey, 'q' => $office['latitude'].','.$office['longitude'],
                ]);
            if (! $response->successful()) {
                return;
            }
            $body = $response->toPsrResponse()->getBody();
            try {
                $raw = '';
                // PSR-7 read() returns up to the requested length, not necessarily
                // the whole JSON document. Bound total bytes and elapsed time.
                while (! $body->eof() && strlen($raw) <= 65536) {
                    if (hrtime(true) >= $deadline) {
                        return;
                    }
                    $chunk = $body->read(65537 - strlen($raw));
                    if (hrtime(true) >= $deadline || ($chunk === '' && ! $body->eof())) {
                        return;
                    }
                    $raw .= $chunk;
                }
            } finally {
                $body->close();
            }
            if (strlen($raw) > 65536) {
                return;
            }
            $current = json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['current'] ?? null;
            if (! is_array($current) || ! is_int($current['condition']['code'] ?? null)
                || ! in_array($current['is_day'] ?? null, [0, 1], true) || ! is_int($current['last_updated_epoch'] ?? null)) {
                return;
            }
            $condition = self::condition($current['condition']['code'], $current['is_day'] === 1);
            $observed = $current['last_updated_epoch'];
            if (! $condition || $observed > now()->timestamp + 300 || $observed <= now()->timestamp - self::MAX_AGE) {
                return;
            }
            $expires = now()->timestamp + self::MAX_AGE;
            Cache::put($key, ['condition' => $condition, 'expiresAt' => $expires * 1000], now()->setTimestamp($expires));
            $connected = true;
        } catch (Throwable) {
            // No API keys, office coordinates, response bodies or user data in logs.
        } finally {
            if ($attempted && is_string($apiKey)) {
                try {
                    app(HeaderWeatherCredentials::class)->recordConnection($apiKey, $connected);
                } catch (Throwable) {
                    // Decorative connectivity status must also fail silently.
                }
            }
        }
    }

    public static function condition(int $code, bool $day): ?string
    {
        return match (true) {
            $code === 1000 => $day ? 'sunny' : 'clear-night',
            in_array($code, [1003, 1006, 1009], true) => 'cloudy',
            // The existing mist-style animation also represents documented
            // reduced-visibility conditions; this is not a fog/safety alert.
            in_array($code, [1012, 1015, 1018, 1021, 1024, 1027, 1030, 1033, 1036, 1039, 1042, 1045, 1048, 1135, 1147], true) => 'foggy',
            in_array($code, [1066, 1069, 1114, 1117, 1204, 1207, 1210, 1213, 1216, 1219, 1222, 1225, 1237, 1249, 1252, 1255, 1258, 1261, 1264], true) => 'snowy',
            in_array($code, [1063, 1072, 1150, 1153, 1168, 1171, 1180, 1183, 1186, 1189, 1192, 1195, 1198, 1201, 1240, 1243, 1246], true) => 'rainy',
            in_array($code, [1087, 1273, 1276, 1279, 1282], true) => 'thunderstorm',
            default => null,
        };
    }

    private function key(array $office): string
    {
        return 'header-weather:weatherapi:'.hash('sha256', json_encode([$office['latitude'], $office['longitude']]));
    }
}
