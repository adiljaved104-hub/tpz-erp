<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\PakistanOfficeFinanceDashboard;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedPakistanOfficeFinanceDashboard extends PakistanOfficeFinanceDashboard
{
    use AuthorizesWorkspacePanel;
}
