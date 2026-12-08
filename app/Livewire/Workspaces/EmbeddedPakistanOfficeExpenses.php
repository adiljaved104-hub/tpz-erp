<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\PakistanOfficeExpenses;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedPakistanOfficeExpenses extends PakistanOfficeExpenses
{
    use AuthorizesWorkspacePanel;
}
