<?php

namespace App\Filament\Pages\Administration;

use App\Services\Weather\HeaderWeather;
use App\Services\Weather\HeaderWeatherCredentials;
use App\Services\Weather\HeaderWeatherSettings as Settings;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use SensitiveParameter;
use Throwable;

class HeaderWeatherSettings extends Page
{
    protected string $view = 'filament.pages.administration.header-weather-settings';

    protected static ?string $slug = 'administration/header-weather-settings';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'Weather Administration';

    public bool $enabled = false;

    public bool $providerApproved = false;

    public array $offices = [];

    public static function canAccess(): bool
    {
        return Settings::owner(auth()->user());
    }

    public function mount(Settings $settings): void
    {
        abort_unless(static::canAccess(), 403);
        $current = $settings->effective();
        $this->enabled = $current['enabled'];
        $this->providerApproved = $current['provider_approved'];
        $this->offices = $current['offices'];
    }

    public function addOffice(): void
    {
        abort_unless(static::canAccess(), 403);
        if (count($this->offices) < 16) {
            $this->offices[] = ['code' => '', 'label' => '', 'latitude' => '', 'longitude' => '', 'active' => true];
        }
    }

    public function save(Settings $settings, HeaderWeather $weather): void
    {
        abort_unless(static::canAccess(), 403);
        $settings->save(auth()->user(), ['enabled' => $this->enabled, 'provider_approved' => $this->providerApproved, 'offices' => $this->offices]);
        $this->dispatch('header-weather-settings-saved', state: $weather->state(auth()->user()));
        Notification::make()->success()->title('Weather settings saved')->send();
    }

    public function saveApiKey(#[SensitiveParameter] mixed $key): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            app(HeaderWeatherCredentials::class)->save(auth()->user(), $key);
            Notification::make()->success()->title('API key saved securely')->send();
        } catch (Throwable) {
            Notification::make()->danger()->title('Unable to save key. Check the key format and try again.')->send();
        }
        // No key property, validation payload, return value or exception message is rendered.
    }

    public function removeApiKey(): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            app(HeaderWeatherCredentials::class)->remove(auth()->user());
            Notification::make()->success()->title('Saved key removed; environment fallback retained')->send();
        } catch (Throwable) {
            Notification::make()->danger()->title('Unable to remove saved key')->send();
        }
    }

    public function testConnection(): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $status = app(HeaderWeather::class)->testConnection(auth()->user());
            Notification::make()->title('WeatherAPI: '.$status)->send();
        } catch (Throwable) {
            Notification::make()->danger()->title('Connection test unavailable')->send();
        }
    }
}
