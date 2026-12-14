<x-filament-panels::page>
    <x-filament::section heading="Header weather" description="A subtle, optional effect confined to the top header. Reduced-motion preferences always take priority.">
        <form wire:submit="save" class="space-y-4">
            <label class="flex items-center gap-3"><input type="checkbox" wire:model="enabled" class="rounded" /><span>Enable weather effects for my account</span></label>
            <label class="block space-y-2"><span>My configured office</span>
                <x-filament::input.wrapper><x-filament::input.select wire:model="officeCode">
                    <option value="">Select your office</option>
                    @foreach(app(\App\Services\Weather\HeaderWeather::class)->offices() as $code => $office)
                        <option value="{{ $code }}">{{ $office['label'] }}</option>
                    @endforeach
                </x-filament::input.select></x-filament::input.wrapper>
                @error('officeCode')<span class="text-sm text-danger-600">{{ $message }}</span>@enderror
            </label>
            <p class="text-sm text-gray-500">No device location, tracking, or browser weather requests. Only configured city-level office coordinates are used by the server. Missing or expired weather leaves the header unchanged.</p>
            @if(! app(\App\Services\Weather\HeaderWeatherSettings::class)->effective()['enabled'] || app(\App\Services\Weather\HeaderWeather::class)->offices() === [])
                <p class="text-sm text-gray-500">Office/weather provider setup is pending Owner approval. No weather requests or effects are active yet.</p>
            @endif
            @if(\App\Services\Weather\HeaderWeatherSettings::owner(auth()->user()))
                <a class="text-sm underline" href="{{ \App\Filament\Pages\Administration\HeaderWeatherSettings::getUrl() }}">Manage global weather and offices</a>
            @endif
            <p class="text-xs text-gray-500">Weather data: <a href="https://open-meteo.com/" rel="noopener noreferrer" target="_blank">Open-Meteo</a>, CC BY 4.0. Effects are decorative, not operational weather alerts.</p>
            <x-filament::button type="submit">Save my preferences</x-filament::button>
        </form>
    </x-filament::section>
</x-filament-panels::page>
