<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Purchasing\ExpectedDeliveriesReport;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedExpectedDeliveriesReport extends ExpectedDeliveriesReport
{
    use AuthorizesWorkspacePanel;
}
