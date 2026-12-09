<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the authorized record view and its existing operational actions. */
class EmbeddedViewOrder extends ViewOrder
{
    use AuthorizesWorkspaceRecordPage;
}
