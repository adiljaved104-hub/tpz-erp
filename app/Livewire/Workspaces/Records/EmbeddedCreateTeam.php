<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Teams\Pages\CreateTeam;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedCreateTeam extends CreateTeam
{
    use AuthorizesWorkspaceRecordPage;
}
