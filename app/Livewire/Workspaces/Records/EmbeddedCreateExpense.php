<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Expenses\Pages\CreateExpense;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedCreateExpense extends CreateExpense
{
    use AuthorizesWorkspaceRecordPage;
}
