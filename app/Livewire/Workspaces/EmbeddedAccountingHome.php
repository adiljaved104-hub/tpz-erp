<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\AccountingHome;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedAccountingHome extends AccountingHome
{
    use AuthorizesWorkspacePanel;
}
