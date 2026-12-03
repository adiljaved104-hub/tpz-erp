<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Hr\CompOff;
use App\Livewire\Workspaces\Concerns\AuthorizesEmbeddedHrPage;

class EmbeddedCompOff extends CompOff
{
    use AuthorizesEmbeddedHrPage;
}
