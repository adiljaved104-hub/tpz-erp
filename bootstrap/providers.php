<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\IssueMonitoringServiceProvider;
use App\Providers\MobileServiceProvider;

return [
    AppServiceProvider::class,
    IssueMonitoringServiceProvider::class,
    MobileServiceProvider::class,
    AdminPanelProvider::class,
];
