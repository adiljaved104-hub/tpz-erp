@auth
    <span hidden data-tpz-header-weather data-weather="{{ json_encode(app(\App\Services\Weather\HeaderWeather::class)->state(auth()->user())) }}"></span>
    @once
        @vite('resources/js/app.js')
    @endonce
@endauth
