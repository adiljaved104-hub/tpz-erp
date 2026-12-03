<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditEmployee extends EditEmployee
{
    use AuthorizesWorkspaceRecordPage;
}
