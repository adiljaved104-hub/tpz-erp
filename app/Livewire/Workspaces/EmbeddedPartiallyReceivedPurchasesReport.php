<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Purchasing\PartiallyReceivedPurchasesReport;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedPartiallyReceivedPurchasesReport extends PartiallyReceivedPurchasesReport
{
    use AuthorizesWorkspacePanel;
}
