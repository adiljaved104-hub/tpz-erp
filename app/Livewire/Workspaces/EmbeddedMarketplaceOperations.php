<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\MarketplaceOperations;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedMarketplaceOperations extends MarketplaceOperations
{
    use AuthorizesWorkspacePanel;
}
