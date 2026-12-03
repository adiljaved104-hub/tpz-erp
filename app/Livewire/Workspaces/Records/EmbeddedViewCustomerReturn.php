<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\CustomerReturns\Pages\ViewCustomerReturn;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedViewCustomerReturn extends ViewCustomerReturn
{
    use AuthorizesWorkspaceRecordPage;
}
