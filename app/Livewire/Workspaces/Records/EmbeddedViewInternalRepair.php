<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\InternalRepairs\Pages\ViewInternalRepair;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedViewInternalRepair extends ViewInternalRepair
{
    use AuthorizesWorkspaceRecordPage;
}
