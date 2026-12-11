<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Quotations\Pages\EditQuotation;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use App\Livewire\Workspaces\Concerns\PresentsSalesDocument;
use App\Support\NativeQuotationFormLayout;
use Filament\Actions\Action;
use Filament\Schemas\Schema;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditQuotation extends EditQuotation
{
    use AuthorizesWorkspaceRecordPage;
    use PresentsSalesDocument;

    public function form(Schema $schema): Schema
    {
        return NativeQuotationFormLayout::configure(parent::form($schema));
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Save Changes');
    }
}
