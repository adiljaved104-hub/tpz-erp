<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\PakistanOfficeLoans;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedPakistanOfficeLoans extends PakistanOfficeLoans
{
    use AuthorizesWorkspacePanel;
}
