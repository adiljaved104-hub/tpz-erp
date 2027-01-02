<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\QcInspections\Pages\EditQcInspection;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use Illuminate\Contracts\View\View;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedEditQcInspection extends EditQcInspection
{
    use AuthorizesWorkspaceRecordPage;

    public function getHeader(): ?View
    {
        return view('filament.pages.partials.operational-record-header', ['title' => 'QC Inspection']);
    }

    public function getView(): string
    {
        return 'filament.pages.partials.qc-record';
    }
}
