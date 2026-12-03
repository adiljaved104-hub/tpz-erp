<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Purchases\Pages\EditPurchase;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditPurchase extends EditPurchase
{
    use AuthorizesWorkspaceRecordPage;
}
