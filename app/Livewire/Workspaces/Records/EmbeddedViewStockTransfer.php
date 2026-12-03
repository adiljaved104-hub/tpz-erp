<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\StockTransfers\Pages\ViewStockTransfer;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedViewStockTransfer extends ViewStockTransfer
{
    use AuthorizesWorkspaceRecordPage;
}
