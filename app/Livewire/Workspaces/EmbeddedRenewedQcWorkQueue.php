<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Inventory\RenewedQcWorkQueue;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedRenewedQcWorkQueue extends RenewedQcWorkQueue
{
    use AuthorizesWorkspacePanel;
}
