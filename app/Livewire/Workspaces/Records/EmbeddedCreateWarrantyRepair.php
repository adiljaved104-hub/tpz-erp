<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\WarrantyRepairs\Pages\CreateWarrantyRepair;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedCreateWarrantyRepair extends CreateWarrantyRepair
{
    use AuthorizesWorkspaceRecordPage;
}
