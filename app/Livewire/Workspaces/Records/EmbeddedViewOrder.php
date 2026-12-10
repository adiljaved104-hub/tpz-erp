<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use App\Support\NativeSalesRecordLayout;
use Filament\Schemas\Schema;

/** Reuses the authorized record view and its existing operational actions. */
class EmbeddedViewOrder extends ViewOrder
{
    use AuthorizesWorkspaceRecordPage;

    public function infolist(Schema $schema): Schema
    {
        return NativeSalesRecordLayout::configure(parent::infolist($schema));
    }
}
