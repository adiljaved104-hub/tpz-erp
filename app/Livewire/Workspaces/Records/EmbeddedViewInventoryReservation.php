<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\InventoryReservations\Pages\ViewInventoryReservation;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedViewInventoryReservation extends ViewInventoryReservation
{
    use AuthorizesWorkspaceRecordPage;
}
