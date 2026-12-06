<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\CustomerReturns\Pages\CreateCustomerReturn;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

/** Reuses the original form, authorization, save options and domain lifecycle. */
class EmbeddedCreateCustomerReturn extends CreateCustomerReturn
{
    use AuthorizesWorkspaceRecordPage;
}
