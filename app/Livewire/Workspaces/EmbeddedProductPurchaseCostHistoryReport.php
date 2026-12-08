<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Purchasing\ProductPurchaseCostHistoryReport;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedProductPurchaseCostHistoryReport extends ProductPurchaseCostHistoryReport
{
    use AuthorizesWorkspacePanel;
}
