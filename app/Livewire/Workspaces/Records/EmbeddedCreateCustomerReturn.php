<?php

namespace App\Livewire\Workspaces\Records;

use App\Enums\OrderStatus;
use App\Filament\Resources\CustomerReturns\Pages\CreateCustomerReturn;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use App\Services\Orders\AfterSalesOrderReferenceService;

/** Reuses the original form, authorization, save options and domain lifecycle. */
class EmbeddedCreateCustomerReturn extends CreateCustomerReturn
{
    use AuthorizesWorkspaceRecordPage;

    public function mount(?int $sourceOrderId = null): void
    {
        parent::mount();
        if ($sourceOrderId !== null) {
            abort_unless(app(AfterSalesOrderReferenceService::class)->findAuthorized(
                auth()->user(), $sourceOrderId, [OrderStatus::Fulfilled],
            ), 403);
            // Same initial selection as the canonical create route's order_id
            // default. The original form and service still validate submission.
            $this->form->fill([...($this->data ?? []), 'order_id' => $sourceOrderId]);
        }
    }
}
