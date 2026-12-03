<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\QcInspections\Pages\ViewQcInspection;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedViewQcInspection extends ViewQcInspection
{
    use AuthorizesWorkspaceRecordPage;
}
