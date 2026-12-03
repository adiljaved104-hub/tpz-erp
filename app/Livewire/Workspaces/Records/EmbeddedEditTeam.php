<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Teams\Pages\EditTeam;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditTeam extends EditTeam
{
    use AuthorizesWorkspaceRecordPage;
}
