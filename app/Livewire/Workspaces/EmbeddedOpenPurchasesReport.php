<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Purchasing\OpenPurchasesReport;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedOpenPurchasesReport extends OpenPurchasesReport
{
    use AuthorizesWorkspacePanel;
}
