<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Components\Pages\CreateComponent;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedCreateComponent extends CreateComponent
{
    use AuthorizesWorkspaceRecordPage;
}
