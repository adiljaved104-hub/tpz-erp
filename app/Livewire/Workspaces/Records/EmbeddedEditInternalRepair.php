<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\InternalRepairs\Pages\EditInternalRepair;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditInternalRepair extends EditInternalRepair
{
    use AuthorizesWorkspaceRecordPage;
}
