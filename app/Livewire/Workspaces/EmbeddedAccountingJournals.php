<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\AccountingJournals;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedAccountingJournals extends AccountingJournals
{
    use AuthorizesWorkspacePanel;
}
