<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\PakistanOfficeCashbook;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedPakistanOfficeCashbook extends PakistanOfficeCashbook
{
    use AuthorizesWorkspacePanel;
}
