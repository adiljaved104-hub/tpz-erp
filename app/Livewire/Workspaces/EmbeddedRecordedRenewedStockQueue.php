<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Qc\RecordedRenewedStockQueue;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedRecordedRenewedStockQueue extends RecordedRenewedStockQueue
{
    use AuthorizesWorkspacePanel;
}
