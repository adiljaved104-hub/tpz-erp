<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Quotations\Pages\ViewQuotation;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedViewQuotation extends ViewQuotation
{
    use AuthorizesWorkspaceRecordPage;
}
