<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\WarrantyRepairs\Pages\ViewWarrantyRepair;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedViewWarrantyRepair extends ViewWarrantyRepair
{
    use AuthorizesWorkspaceRecordPage;
}
