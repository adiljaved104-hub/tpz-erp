<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\WarrantyRepairs\Pages\EditWarrantyRepair;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditWarrantyRepair extends EditWarrantyRepair
{
    use AuthorizesWorkspaceRecordPage;
}
