<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Purchasing\ReceivingHistoryReport;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedReceivingHistoryReport extends ReceivingHistoryReport
{
    use AuthorizesWorkspacePanel;
}
