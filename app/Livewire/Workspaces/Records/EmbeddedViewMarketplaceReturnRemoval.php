<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\MarketplaceReturnRemovals\Pages\ViewMarketplaceReturnRemoval;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedViewMarketplaceReturnRemoval extends ViewMarketplaceReturnRemoval
{
    use AuthorizesWorkspaceRecordPage;
}
