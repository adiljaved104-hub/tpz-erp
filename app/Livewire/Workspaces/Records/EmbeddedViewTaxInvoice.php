<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\TaxInvoices\Pages\ViewTaxInvoice;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedViewTaxInvoice extends ViewTaxInvoice
{
    use AuthorizesWorkspaceRecordPage;
}
