<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Quotations\Pages\EditQuotation;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditQuotation extends EditQuotation
{
    use AuthorizesWorkspaceRecordPage;
}
