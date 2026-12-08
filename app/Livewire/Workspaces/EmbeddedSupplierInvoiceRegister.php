<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Purchasing\SupplierInvoiceRegister;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedSupplierInvoiceRegister extends SupplierInvoiceRegister
{
    use AuthorizesWorkspacePanel;
}
