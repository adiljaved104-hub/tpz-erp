<?php

namespace App\Console\Commands;

use App\Models\UserUiPreference;
use App\Services\Preferences\UserUiPreferenceService;
use App\Services\Weather\HeaderWeather;
use App\Services\Weather\HeaderWeatherCredentials;
use App\Services\Weather\HeaderWeatherSettings;
use Illuminate\Console\Command;

class RefreshHeaderWeather extends Command
{
    protected $signature = 'weather:refresh-header';

    protected $description = 'Refresh shared office weather cache; no employee or browser tracking';

    public function handle(HeaderWeather $weather): int
    {
        $settings = app(HeaderWeatherSettings::class)->effective();
        if (! $settings['enabled'] || ! $settings['provider_approved'] || ! app(HeaderWeatherCredentials::class)->configured()) {
            return self::SUCCESS;
        }
        $needed = [];
        foreach (UserUiPreference::query()->where('preference_key', UserUiPreferenceService::HEADER_WEATHER)
            ->whereJsonContains('preference_value', 'enabled')->whereHas('user.employee', fn ($query) => $query->where('status', true))->cursor() as $preference) {
            foreach ($preference->preference_value as $value) {
                if (str_starts_with($value, 'office:')) {
                    $needed[substr($value, 7)] = true;
                }
            }
        }
        foreach (array_intersect(array_keys($weather->offices()), array_keys($needed)) as $office) {
            $weather->refresh($office);
        }

        return self::SUCCESS;
    }
}
