<?php

namespace App\Filament\Pages\Administration;

use App\Models\User;
use App\Services\Preferences\UserUiPreferenceService;
use App\Services\Weather\HeaderWeather;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\Rule;

class HeaderWeatherPreferences extends Page
{
    protected string $view = 'filament.pages.administration.header-weather-preferences';

    protected static ?string $slug = 'administration/header-weather-preferences';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'Header Weather';

    public bool $enabled = false;

    public string $officeCode = '';

    public static function canAccess(): bool
    {
        return auth()->user() instanceof User && auth()->user()->employee?->status === true;
    }

    public function mount(HeaderWeather $weather): void
    {
        abort_unless(static::canAccess(), 403);
        $preference = $weather->preference(auth()->user());
        $this->enabled = $preference['enabled'];
        $this->officeCode = $preference['office'];
    }

    public function save(HeaderWeather $weather, UserUiPreferenceService $preferences): void
    {
        abort_unless(static::canAccess(), 403);
        // An office deactivation must never prevent an employee switching off.
        if (! $this->enabled && ! isset($weather->offices()[$this->officeCode])) {
            $this->officeCode = '';
        }
        $data = $this->validate([
            'enabled' => ['boolean'],
            'officeCode' => [Rule::requiredIf($this->enabled), 'nullable', 'string', Rule::in(array_keys($weather->offices()))],
        ]);
        $preferences->put(auth()->user(), UserUiPreferenceService::HEADER_WEATHER, [
            $data['enabled'] ? 'enabled' : 'disabled',
            ...($data['officeCode'] !== '' ? ['office:'.$data['officeCode']] : []),
        ]);
        $this->dispatch('header-weather-settings-saved', state: $weather->state(auth()->user()));
        Notification::make()->success()->title('Header weather preferences saved')->send();
    }
}
