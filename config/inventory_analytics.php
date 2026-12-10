<?php

return [
    'read_enabled' => env('INVENTORY_ANALYTICS_READ_ENABLED', false),
    'scheduled_enabled' => env('INVENTORY_ANALYTICS_SCHEDULED_ENABLED', false),
    'staging_database' => 'tpz_erp_staging',
    'max_gap_minutes' => 90,
    'schema_version' => 1,
    'calculation_version' => 1,
];
