<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Components\Pages\EditComponent;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedEditComponent extends EditComponent
{
    use AuthorizesWorkspaceRecordPage;
}
