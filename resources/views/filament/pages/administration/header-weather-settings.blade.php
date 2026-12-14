<x-filament-panels::page>
    <x-filament::section heading="Weather administration" description="Owner only. No paid service is purchased or activated automatically. Credentials remain server-side.">
        <form wire:submit="save" class="space-y-5">
            <label class="flex gap-3"><input type="checkbox" wire:model="enabled" /><span>Enable header weather globally</span></label>
            @error('enabled')<p class="text-sm text-danger-600">{{ $message }}</p>@enderror
            <label class="flex gap-3"><input type="checkbox" wire:model="providerApproved" /><span>I approve use of WeatherAPI (Free plan supports commercial use)</span></label>
            @error('provider_approved')<p class="text-sm text-danger-600">{{ $message }}</p>@enderror
            <p class="text-sm text-gray-500">Provider credentials: {{ filled(config('header_weather.api_key')) ? 'Configured server-side' : 'Not configured — activation unavailable' }}. Only coarse office coordinates reach the provider; employee identities and browser IP addresses are not sent. The provider sees the server IP and API subscription identity.</p>
            @foreach($offices as $index => $office)
                <fieldset wire:key="weather-office-{{ $index }}" class="grid gap-3 rounded-lg border p-4 sm:grid-cols-2 lg:grid-cols-4">
                    <legend>Office {{ $index + 1 }}</legend>
                    @foreach(['code' => 'Stable office code', 'label' => 'Office / city', 'latitude' => 'Latitude (city centre)', 'longitude' => 'Longitude (city centre)'] as $field => $label)
                        <label class="space-y-1 text-sm"><span>{{ $label }}</span><x-filament::input.wrapper><x-filament::input wire:model="offices.{{ $index }}.{{ $field }}" /></x-filament::input.wrapper>@error("offices.$index.$field")<span class="text-danger-600">{{ $message }}</span>@enderror</label>
                    @endforeach
                    <label class="flex gap-2"><input type="checkbox" wire:model="offices.{{ $index }}.active" /><span>Office active</span></label>
                </fieldset>
            @endforeach
            @error('offices')<p class="text-sm text-danger-600">{{ $message }}</p>@enderror
            <div class="flex flex-wrap gap-3"><x-filament::button type="button" color="gray" wire:click="addOffice">Add office</x-filament::button><x-filament::button type="submit">Save global settings</x-filament::button></div>
            <p class="text-sm text-gray-500">Existing tabs update on navigation; cached effects expire within 30 minutes. No browser polling is used. A deactivated office is unavailable for new selections and weather refreshes.</p>
            <p class="text-sm"><a href="https://www.weatherapi.com/" target="_blank" rel="noopener noreferrer">Weather data by WeatherAPI.com</a>. No paid plan is required; verify the account remains on the Free plan.</p>
            @include('filament.partials.weather-disclaimer')
        </form>
    </x-filament::section>
</x-filament-panels::page>
