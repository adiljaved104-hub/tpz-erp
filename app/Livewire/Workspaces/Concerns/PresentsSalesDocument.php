<?php

namespace App\Livewire\Workspaces\Concerns;

use App\Support\WorkspaceRecordPages;
use Filament\Actions\ActionGroup;
use Illuminate\Contracts\View\View;

/** Shared document chrome only; original resource actions and schemas remain authoritative. */
trait PresentsSalesDocument
{
    public function getView(): string
    {
        return 'filament.pages.partials.native-sales-document';
    }

    public function getHeader(): ?View
    {
        [$module, $operation] = WorkspaceRecordPages::contextFor(static::class);
        [$title, $icon] = match ($module) {
            'sales-reservations' => ['Reservation Details', 'heroicon-o-bookmark'],
            'tax-invoices' => ['Tax Invoice Details', 'heroicon-o-document-currency-dollar'],
            default => [$operation === 'edit' ? 'Edit Quotation' : 'Quotation Details', 'heroicon-o-document-text'],
        };

        return view('filament.pages.partials.native-sales-document-header', compact('title', 'icon'));
    }

    protected function presentDocumentActions(array $actions): array
    {
        $primary = $remaining = [];
        foreach ($actions as $action) {
            if (in_array($action->getName(), ['edit', 'pdf', 'download', 'print', 'copyWhatsApp', 'editCustomerDetails', 'email', 'accept', 'convertOrder', 'convertInvoice'], true)) {
                $primary[] = $action;
            } else {
                $remaining[] = $action;
            }
        }

        return [...$primary, ...($remaining ? [ActionGroup::make($remaining)->label('More Actions')->button()->color('primary')] : [])];
    }
}
