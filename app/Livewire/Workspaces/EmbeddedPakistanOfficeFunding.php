<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Finance\PakistanOfficeFunding;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspacePanel;

class EmbeddedPakistanOfficeFunding extends PakistanOfficeFunding
{
    use AuthorizesWorkspacePanel;
}
