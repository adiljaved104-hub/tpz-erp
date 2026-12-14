<?php

return [
    // Activation/provider credentials and real office coordinates need Owner approval.
    // No free/non-commercial endpoint, device geolocation, or guessed office fallback.
    'api_key' => env('OPEN_METEO_API_KEY'),
    // Coarse city centres, not building/device locations. Owner can edit/deactivate.
    'offices' => [
        ['code' => 'islamabad', 'label' => 'Islamabad, Pakistan', 'latitude' => 33.69, 'longitude' => 73.05, 'active' => true],
        ['code' => 'dubai', 'label' => 'Dubai, UAE', 'latitude' => 25.20, 'longitude' => 55.27, 'active' => true],
    ],
];
