<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\AccountingGeneralLedger;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedAccountingGeneralLedger extends AccountingGeneralLedger
{
    use AuthorizesWorkspacePanel;
}
