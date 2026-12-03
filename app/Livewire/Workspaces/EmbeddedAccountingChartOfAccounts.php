<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\AccountingChartOfAccounts;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedAccountingChartOfAccounts extends AccountingChartOfAccounts
{
    use AuthorizesWorkspacePanel;
}
