<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Reports;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedReports extends Reports
{
    use AuthorizesWorkspacePanel;
}
