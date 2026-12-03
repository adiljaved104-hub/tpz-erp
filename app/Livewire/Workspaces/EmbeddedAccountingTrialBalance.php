<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\AccountingTrialBalance;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedAccountingTrialBalance extends AccountingTrialBalance
{
    use AuthorizesWorkspacePanel;
}
