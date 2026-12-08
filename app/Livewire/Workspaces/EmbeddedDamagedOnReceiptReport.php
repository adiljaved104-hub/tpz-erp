<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Purchasing\DamagedOnReceiptReport;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedDamagedOnReceiptReport extends DamagedOnReceiptReport
{
    use AuthorizesWorkspacePanel;
}
