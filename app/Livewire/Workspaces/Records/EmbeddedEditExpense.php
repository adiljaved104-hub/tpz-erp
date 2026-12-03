<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Expenses\Pages\EditExpense;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedEditExpense extends EditExpense
{
    use AuthorizesWorkspaceRecordPage;
}
