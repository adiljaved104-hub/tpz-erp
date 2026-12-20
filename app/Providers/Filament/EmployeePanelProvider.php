<?php

namespace App\Providers\Filament;

class EmployeePanelProvider extends AdminPanelProvider
{
    protected function portalId(): string
    {
        return 'employee';
    }
}
