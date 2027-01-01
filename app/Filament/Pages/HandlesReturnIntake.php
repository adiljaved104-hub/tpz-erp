<?php

namespace App\Filament\Pages;

use App\Enums\CustomerReturnPermission as Permission;
use App\Enums\MarketplaceReturnHandlingMode;
use App\Exceptions\CustomerReturnException;
use App\Filament\Resources\CustomerReturns\CustomerReturnResource;
use App\Filament\Resources\CustomerReturns\RefundAction;
use App\Filament\Resources\CustomerReturns\Schemas\CustomerReturnForm;
use App\Models\CustomerReturn;
use App\Models\OrderFulfillmentItem;
use App\Models\Warehouse;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Returns\CustomerReturnReadService;
use App\Services\Returns\CustomerReturnUnifiedWorkflowService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait HandlesReturnIntake
{
    #[Locked]
    public array $reviewIntake = [];

    #[Locked]
    public ?int $savedIntake = null;

    #[Locked]
    public ?int $refundTarget = null;

    public function openRefund(int $id): void
    {
        abort_unless(static::canAccess() && $this->canManageRefund($this->loadQuickViewRecord('customer', $id)), 403);
        $this->refundTarget = $id;
        $this->replaceMountedAction('workspaceRefund');
    }

    public bool $showAccounts = false;

    public string $refundFilter = '';

    public string $refundSearch = '';

    public int $refundAge = 0;

    public int $refundPage = 1;

    public function filterRefunds(string $filter): void
    {
        abort_unless($this->canReadRefunds(), 403);
        $this->refundPage = 1;
        $this->refundFilter = $filter;
        if ($filter === '') {
            $this->refundAge = 0;
            $this->refundSearch = '';
        }
    }

    public function updatedRefundAge(): void
    {
        $this->refundPage = 1;
    }

    public function updatedRefundSearch(): void
    {
        $this->refundPage = 1;
    }

    public function selectModule(string $index): void
    {
        $this->showAccounts = false;
        parent::selectModule($index);
    }

    protected function intakeActions(): array
    {
        return [
            Action::make('createCustomerReturn')->label('Create Customer Return')->modalHeading('Create Customer Return')->slideOver()->modalWidth('6xl')
                ->extraModalWindowAttributes(['class' => 'tpz-return-workspace-modal'])->modalSubmitAction(false)
                ->extraModalFooterActions(fn (Action $action) => [
                    $action->makeModalSubmitAction('savePending', arguments: ['intent' => 'pending'])->label('Save Pending')->color('gray'),
                    $action->makeModalSubmitAction('postReturn', arguments: ['intent' => 'post'])->label(fn () => CustomerReturnForm::requiresMarketplaceDisposition($this->mountedActions[0]['data']['order_id'] ?? null) ? 'Confirm Marketplace Return' : 'Receive at Company Warehouse'),
                ])->model(CustomerReturn::class)->visible(fn () => static::canAccess() && CustomerReturnResource::canCreate())
                ->schema(fn (Schema $schema) => CustomerReturnForm::configure($schema, true))
                ->action(function (array $data, array $arguments) {
                    abort_unless(static::canAccess() && CustomerReturnResource::canCreate(), 403);
                    $post = ($arguments['intent'] ?? 'pending') === 'post';
                    $market = CustomerReturnForm::requiresMarketplaceDisposition($data['order_id']);
                    if (! $post) {
                        $data['physical_received'] = false;
                        unset($data['received_date'],$data['disposition_date']);
                        foreach ($data['items'] as $i => $item) {
                            $data['items'][$i]['qc_outcome'] = 'pending';
                        }
                    } else {
                        app(CustomerReturnAuthorization::class)->authorize(auth()->user(), $market ? Permission::RecordMarketplaceDisposition : Permission::Receive);
                        if ($market ? empty($data['disposition_date']) : (empty($data['physical_received']) || empty($data['received_date']))) {
                            Notification::make()->danger()->title('Confirm actual arrival or marketplace disposition and enter its date.')->send();
                            throw new Halt;
                        }
                    }
                    if ($post && ! $market && collect($data['items'])->contains(fn ($item) => ($item['qc_outcome'] ?? 'pending') !== 'pending')) {
                        Notification::make()->danger()->title('Receive into pending QC first. Complete inspection in the return drawer.')->send();
                        throw new Halt;
                    }
                    $this->reviewIntake = ['data' => $data, 'post' => $post, 'summary' => $this->intakeSummary($data)];
                    $this->replaceMountedAction('confirmIntake');
                }),
            Action::make('confirmIntake')->visible(fn () => isset($this->reviewIntake['data']) && CustomerReturnResource::canCreate())->requiresConfirmation()
                ->modalHeading(fn () => ($this->reviewIntake['post'] ?? false) ? 'Confirm return posting' : 'Save pending return?')
                ->modalDescription(fn () => $this->reviewIntake['summary'] ?? '')
                ->action(function () {
                    abort_unless(static::canAccess() && CustomerReturnResource::canCreate() && $this->returnSubmissionKey, 403);
                    $data = $this->reviewIntake['data'];
                    if ($this->intakeSummary($data) !== $this->reviewIntake['summary']) {
                        Notification::make()->danger()->title('Routing changed. Reopen the return.')->send();
                        throw new Halt;
                    }
                    try {
                        $r = app(CustomerReturnUnifiedWorkflowService::class)->submit($data, auth()->user(), false, $this->returnSubmissionKey);
                    } catch (CustomerReturnException $e) {
                        Notification::make()->danger()->title('Cannot process return')->body($e->getMessage())->send();
                        throw new Halt;
                    }
                    $this->savedIntake = $r->id;
                    $this->reviewIntake = ['summary' => $this->reviewIntake['summary']];
                    $this->returnSubmissionKey = (string) Str::uuid();
                    $this->dispatch('workspace-records-updated');
                    $this->replaceMountedAction('returnSaved');
                }),
            Action::make('returnSaved')->visible(fn () => $this->savedIntake !== null)->modalHeading(fn () => 'Return saved · '.$this->savedReturn()->reference)
                ->modalDescription(fn () => ($this->reviewIntake['summary'] ?? '').' · '.($this->canManageRefund($this->savedReturn()) ? 'Record a refund or follow up later.' : 'Accounts can follow up separately.'))
                ->modalSubmitAction(false)->modalCancelActionLabel('Close')
                ->extraModalFooterActions(fn () => $this->canManageRefund($this->savedReturn()) ? [
                    Action::make('followRefund')->label('Record Refund / Already Refunded')->action(fn () => $this->openRefund($this->savedIntake)),
                    Action::make('later')->label('Refund Later')->color('gray')->action(fn () => $this->unmountAction())] : []),
            RefundAction::make('workspaceRefund', fn (array $arguments) => $this->refundTarget ? $this->loadQuickViewRecord('customer', $this->refundTarget) : null),
        ];
    }

    private function savedReturn(): CustomerReturn
    {
        return $this->loadQuickViewRecord('customer', (int) $this->savedIntake);
    }

    private function canManageRefund(CustomerReturn $r): bool
    {
        return app(CustomerReturnAuthorization::class)->allows(auth()->user(), Permission::RecordRefund, $r) && $this->canReadRefunds();
    }

    public function canReadRefunds(): bool
    {
        return CustomerReturnResource::canViewAny() && app(CustomerReturnAuthorization::class)->allows(auth()->user(), Permission::ViewRefundAmount);
    }

    private function intakeSummary(array $data): string
    {
        $source = CustomerReturnForm::fulfillmentWarehouse($data['order_id']);
        abort_unless($source, 403);
        $market = app(CustomerReturnReadService::class)->usesMarketplaceDisposition($source);
        $configured = $source->marketplacePlatform?->default_return_receiving_warehouse_id;
        if (! $market && $configured && (int) $configured !== (int) ($data['receiving_warehouse_id'] ?? 0)) {
            throw ValidationException::withMessages(['receiving_warehouse_id' => 'Select the configured receiving warehouse.']);
        }
        $destination = $market ? $source->name : Warehouse::query()->find($data['receiving_warehouse_id'] ?? null)?->name;
        $parts = [CustomerReturnForm::orderContext($data['order_id']), 'Return '.$data['return_date'], 'Destination '.$destination];
        if ($market && $configured && $source->marketplacePlatform?->return_handling_mode === MarketplaceReturnHandlingMode::AutoReturnNonSellableToCompany) {
            $parts[] = 'Non-sellable removal destination · '.Warehouse::find($configured)?->name.' · pending physical arrival';
        }
        $labels = OrderFulfillmentItem::query()->whereIn('id', collect($data['items'])->pluck('order_fulfillment_item_id'))->whereHas('orderItem', fn ($q) => $q->where('order_id', $data['order_id']))->with('orderItem:id,sku,product_name')->get()->keyBy('id');
        foreach ($data['items'] as $line) {
            $n = (int) $line['quantity'];
            $s = match ($line['condition'] ?? '') {
                'sellable' => $n,'mixed' => (int) ($line['initial_sellable'] ?? 0),default => 0
            };
            $label = $labels->get($line['order_fulfillment_item_id'])?->orderItem;
            abort_unless($label, 403);
            $parts[] = $label->sku.' '.$label->product_name." · $s sellable / ".($n - $s).' non-sellable'.(! empty($data['physical_received']) ? ' · QC '.($line['qc_outcome'] ?? 'pending') : '');
        }
        $parts[] = ! empty($data['disposition_date']) ? 'Disposition '.$data['disposition_date'].' · '.app(CustomerReturnReadService::class)->returnHandlingGuidance($source) : (! empty($data['physical_received']) ? 'Received '.$data['received_date'].' · only approved QC passes become available.' : 'Pending · no stock posting.');

        return implode(' · ', $parts);
    }
}
