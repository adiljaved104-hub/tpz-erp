<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\SupplierPayables;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedSupplierPayables extends SupplierPayables
{
    use AuthorizesWorkspacePanel;
}
