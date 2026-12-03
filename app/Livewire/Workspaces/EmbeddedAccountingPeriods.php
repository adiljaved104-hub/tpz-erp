<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\AccountingPeriods;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedAccountingPeriods extends AccountingPeriods
{
    use AuthorizesWorkspacePanel;
}
