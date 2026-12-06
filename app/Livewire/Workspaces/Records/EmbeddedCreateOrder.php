<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use Filament\Schemas\Schema;

/** Reuses the original form, authorization, save options and domain lifecycle. */
class EmbeddedCreateOrder extends CreateOrder
{
    use AuthorizesWorkspaceRecordPage;

    public function form(Schema $schema): Schema
    {
        return parent::form($schema)->columns(1);
    }
}
