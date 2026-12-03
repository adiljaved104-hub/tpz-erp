<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\StockRequests\Pages\ViewStockRequest;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedViewStockRequest extends ViewStockRequest
{
    use AuthorizesWorkspaceRecordPage;
}
