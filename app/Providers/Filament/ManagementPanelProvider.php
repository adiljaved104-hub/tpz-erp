<?php

namespace App\Providers\Filament;

class ManagementPanelProvider extends AdminPanelProvider
{
    protected function portalId(): string
    {
        return 'management';
    }
}
