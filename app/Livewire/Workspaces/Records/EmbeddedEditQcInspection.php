<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\QcInspections\Pages\EditQcInspection;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditQcInspection extends EditQcInspection
{
    use AuthorizesWorkspaceRecordPage;
}
