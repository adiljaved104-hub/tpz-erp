<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\StockRequests\Pages\CreateStockRequest;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original form, authorization, save options and domain lifecycle. */
class EmbeddedCreateStockRequest extends CreateStockRequest
{
    use AuthorizesWorkspaceRecordPage;
}
