<?php

namespace App\Filament\Concerns;

use App\Enums\OrderStatus;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Widgets\ErpDashboardOverview;
use App\Services\Orders\OrderReferenceSearchService;
use App\Support\WorkspaceModules;
use App\Support\WorkspaceRecordPages;
use Filament\Actions\Action;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

trait OpensWorkspaceRecordDialog
{
    #[Locked]
    public ?string $recordDialogModule = null;

    #[Locked]
    public ?string $recordDialogOperation = null;

    #[Locked]
    public ?int $recordDialogId = null;

    #[Locked]
    public bool $recordDialogEditRequested = false;

    #[Locked]
    public ?int $recordDialogSourceOrderId = null;

    #[On('workspace-record-page-open')]
    public function openWorkspaceRecordDialog(string $module, string $operation, ?int $recordId = null, bool $edit = false, ?int $sourceOrderId = null): void
    {
        abort_unless(static::canAccess(), 403);
        $this->recordDialogModule = $module;
        $this->recordDialogOperation = $operation;
        $this->recordDialogId = $recordId;
        abort_if($sourceOrderId !== null && ($module !== 'customer-returns' || $operation !== 'create'), 403);
        $this->recordDialogSourceOrderId = $sourceOrderId;
        abort_if($edit && ($operation !== 'process' || ! in_array($module, ['orders', 'web-sales-orders'], true)), 403);
        $this->recordDialogEditRequested = $edit;
        $this->authorizedWorkspaceDialog();
        // Replace a native View/Edit panel rather than stacking another copy.
        // Validate the destination before dismissing the current record.
        if (! empty($this->mountedActions)) {
            $this->unmountAction(true);
        }
        $this->mountAction('workspaceRecordDialog');
    }

    private function authorizedWorkspaceDialog(): array
    {
        abort_unless(static::canAccess(), 403);
        $module = $this->recordDialogModule ?? '';
        $operation = $this->recordDialogOperation ?? '';
        $component = WorkspaceRecordPages::componentFor($module, $operation);
        $resource = WorkspaceModules::resourceFor($module);
        $workspace = WorkspaceModules::workspaceFor($module);
        abort_unless($component && $resource && $workspace && $workspace::canAccess() && $resource::canViewAny(), 403);
        if ($operation === 'create') {
            abort_unless($resource::canCreate(), 403);
            if ($this->recordDialogSourceOrderId !== null) {
                abort_unless(app(OrderReferenceSearchService::class)->findAuthorized(
                    auth()->user(), $this->recordDialogSourceOrderId, [OrderStatus::Fulfilled],
                ), 403);
            }
        } else {
            $record = WorkspaceModules::recordQuery($module)->whereKey($this->recordDialogId)->firstOrFail();
            abort_unless($resource::canView($record), 403);
            abort_if($operation === 'edit' && ! $resource::canEdit($record), 403);
            if ($operation === 'receive') {
                abort_unless(auth()->user()->can('receive', $record) && $record->status->isOpenForReceiving(), 403);
            }
        }

        return ['component' => $component, 'parameters' => $operation === 'create'
            ? ['dashboardAfterSave' => $this instanceof ErpDashboardOverview, ...($this->recordDialogSourceOrderId !== null ? ['sourceOrderId' => $this->recordDialogSourceOrderId] : [])]
            : ['record' => $this->recordDialogId, ...($this->recordDialogEditRequested ? ['workspaceEditRequested' => true] : [])]];
    }

    protected function workspaceRecordDialogAction(): Action
    {
        return Action::make('workspaceRecordDialog')->label('Record Details')
            ->extraAttributes(['class' => 'hidden'])
            // The embedded transfer page owns its action forms. A second form
            // here also handles their bubbling submit events.
            ->formWrapper(fn (): bool => ! ($this->recordDialogModule === 'stock-transfers' && $this->recordDialogOperation === 'process'))
            ->modalWidth(fn (): string => $this->recordDialogModule === 'sales-reservations' ? '7xl' : '6xl')
            ->slideOver(fn (): bool => $this instanceof ReturnsQcWorkspace || $this->recordDialogOperation === 'process' && in_array($this->recordDialogModule, ['orders', 'web-sales-orders', 'sales-reservations', 'tax-invoices', 'quotations'], true))
            ->extraModalWindowAttributes(fn (): array => [
                'data-workspace-module' => $this->recordDialogModule,
                'class' => 'tpz-operational-form-dialog'.(in_array($this->recordDialogModule, ['customer-returns', 'qc-inspections'], true) ? ' tpz-return-record-dialog tpz-sales-record-dialog' : '').($this instanceof ErpDashboardOverview ? ' tpz-b74-dialog' : '')
                    .(in_array($this->recordDialogModule, ['orders', 'web-sales-orders', 'sales-reservations', 'tax-invoices', 'quotations'], true) && $this->recordDialogOperation === 'process' ? ' tpz-sales-record-dialog' : '')
                    .($this instanceof ErpDashboardOverview && $this->recordDialogModule === 'orders' && $this->recordDialogOperation === 'create' ? ' tpz-b74-sales-order-modal' : '')
                    .($this->recordDialogModule === 'stock-transfers' && $this->recordDialogOperation === 'create' ? ' tpz-b74-transfer-modal' : ''),
            ])
            ->modalHeading(fn (): string => $this->recordDialogModule === 'qc-inspections' ? ($this->recordDialogOperation === 'create' ? 'Create QC Inspection' : 'QC Inspection') : ($this instanceof ErpDashboardOverview || ($this->recordDialogModule === 'stock-transfers' && $this->recordDialogOperation === 'create') ? match ($this->recordDialogModule) {
                'orders' => 'Create Sales Order', 'purchases' => 'Create Purchase',
                'stock-requests' => 'Create Stock Request', 'stock-transfers' => 'Create Stock Transfer',
                'customer-returns' => 'Record Customer Return', default => 'Record Details',
            } : ($this->recordDialogOperation === 'process' ? match ($this->recordDialogModule) {
                'orders' => 'View Sales Order', 'web-sales-orders' => 'View Web Sale', default => 'Record Details'
            } : 'Record Details')))
            ->modalSubmitAction(false)
            ->modalCancelAction(fn (Action $action): Action|bool => $this->recordDialogOperation === 'process'
                ? $action->label('Back to Workspace') : false)
            ->modalContent(fn () => view('filament.pages.partials.workspace-record-page', $this->authorizedWorkspaceDialog()));
    }

    #[On('workspace-record-page-finished')]
    public function closeWorkspaceRecordDialog(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->unmountAction();
        $this->recordDialogModule = null;
        $this->recordDialogOperation = null;
        $this->recordDialogId = null;
        $this->recordDialogEditRequested = false;
        $this->recordDialogSourceOrderId = null;
    }
}
