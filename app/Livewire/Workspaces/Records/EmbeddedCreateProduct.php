<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedCreateProduct extends CreateProduct
{
    use AuthorizesWorkspaceRecordPage;
}
