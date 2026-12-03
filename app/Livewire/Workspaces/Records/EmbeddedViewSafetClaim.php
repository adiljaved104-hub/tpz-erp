<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\SafetClaims\Pages\ViewSafetClaim;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedViewSafetClaim extends ViewSafetClaim
{
    use AuthorizesWorkspaceRecordPage;
}
