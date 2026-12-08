<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Purchasing\OutstandingQuantitiesReport;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedOutstandingQuantitiesReport extends OutstandingQuantitiesReport
{
    use AuthorizesWorkspacePanel;
}
