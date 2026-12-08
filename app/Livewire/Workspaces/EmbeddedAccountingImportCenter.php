<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\AccountingImportCenter;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedAccountingImportCenter extends AccountingImportCenter
{
    use AuthorizesWorkspacePanel;
}
