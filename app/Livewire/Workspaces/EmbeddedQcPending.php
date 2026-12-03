<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Inventory\QcPending;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedQcPending extends QcPending
{
    use AuthorizesWorkspacePanel;
}
