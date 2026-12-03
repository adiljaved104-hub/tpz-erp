<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditProduct extends EditProduct
{
    use AuthorizesWorkspaceRecordPage;
}
