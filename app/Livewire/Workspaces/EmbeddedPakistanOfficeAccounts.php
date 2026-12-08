<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\PakistanOfficeAccounts;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedPakistanOfficeAccounts extends PakistanOfficeAccounts
{
    use AuthorizesWorkspacePanel;
}
