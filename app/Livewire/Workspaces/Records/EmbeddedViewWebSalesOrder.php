<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\WebSalesOrders\Pages\ViewWebSalesOrder;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the authorized record view and its existing operational actions. */
class EmbeddedViewWebSalesOrder extends ViewWebSalesOrder
{
    use AuthorizesWorkspaceRecordPage;
}
