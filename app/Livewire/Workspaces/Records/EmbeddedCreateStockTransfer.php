<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\StockTransfers\Pages\CreateStockTransfer;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedCreateStockTransfer extends CreateStockTransfer
{
    use AuthorizesWorkspaceRecordPage;
}
