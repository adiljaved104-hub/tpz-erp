<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\CustomerReturns\Pages\ViewCustomerReturn;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use Illuminate\Contracts\View\View;

/** Reuses the original page's form, lifecycle and domain operations. */
class EmbeddedViewCustomerReturn extends ViewCustomerReturn
{
    use AuthorizesWorkspaceRecordPage;

    public function getHeader(): ?View
    {
        return view('filament.pages.partials.operational-record-header', ['title' => 'Return Details']);
    }

    public function getView(): string
    {
        return 'filament.pages.partials.return-record';
    }
}
