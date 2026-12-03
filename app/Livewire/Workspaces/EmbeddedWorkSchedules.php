<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Hr\WorkSchedules;
use App\Livewire\Workspaces\Concerns\AuthorizesEmbeddedHrPage;

class EmbeddedWorkSchedules extends WorkSchedules
{
    use AuthorizesEmbeddedHrPage;
}
