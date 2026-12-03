<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Employees\Pages\CreateEmployee;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedCreateEmployee extends CreateEmployee
{
    use AuthorizesWorkspaceRecordPage;
}
