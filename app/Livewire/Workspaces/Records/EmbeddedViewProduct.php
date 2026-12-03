<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedViewProduct extends ViewProduct
{
    use AuthorizesWorkspaceRecordPage;
}
