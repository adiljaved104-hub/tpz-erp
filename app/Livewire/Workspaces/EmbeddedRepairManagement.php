<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Service\RepairManagement;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedRepairManagement extends RepairManagement
{
    use AuthorizesWorkspacePanel;
}
