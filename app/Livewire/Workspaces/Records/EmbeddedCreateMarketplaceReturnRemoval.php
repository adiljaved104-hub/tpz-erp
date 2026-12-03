<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\MarketplaceReturnRemovals\Pages\CreateMarketplaceReturnRemoval;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedCreateMarketplaceReturnRemoval extends CreateMarketplaceReturnRemoval
{
    use AuthorizesWorkspaceRecordPage;
}
