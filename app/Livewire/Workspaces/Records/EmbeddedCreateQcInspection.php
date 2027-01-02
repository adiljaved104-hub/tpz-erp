<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\QcInspections\Pages\CreateQcInspection;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use Illuminate\Contracts\View\View;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedCreateQcInspection extends CreateQcInspection
{
    use AuthorizesWorkspaceRecordPage;

    public function getHeader(): ?View
    {
        return view('filament.pages.partials.operational-record-header', ['title' => 'Create QC Inspection']);
    }

    public function getView(): string
    {
        return 'filament.pages.partials.qc-record';
    }
}
