<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Inventory\DamagedItems;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedDamagedItems extends DamagedItems
{
    use AuthorizesWorkspacePanel;

    public function redirect($url, $navigate = false)
    {
        // Canonical Send to Repair already commits and reports the reference.
        // Stay in the queue instead of leaving the workspace after that action.
        abort_unless(static::canAccess(), 403);
        $this->dispatch('workspace-records-updated');
    }
}
