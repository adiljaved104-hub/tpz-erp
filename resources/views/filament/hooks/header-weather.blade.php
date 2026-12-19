@auth
    <span hidden data-tpz-header-weather data-weather="{{ json_encode(app(\App\Services\Weather\HeaderWeather::class)->state(auth()->user())) }}"></span>
    <x-filament::dropdown placement="bottom-end" width="md" max-height="70vh" shift teleport>
        <x-slot name="trigger">
            <x-filament::button type="button" color="gray" size="xs" aria-label="Weather information and disclaimer">Weather info</x-filament::button>
        </x-slot>
        <div class="p-4">
            @include('filament.partials.weather-disclaimer')
        </div>
    </x-filament::dropdown>
    @once
        @vite('resources/js/app.js')
    @endonce
@endauth
