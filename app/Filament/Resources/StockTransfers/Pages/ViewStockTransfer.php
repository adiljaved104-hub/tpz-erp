<?php

namespace App\Filament\Resources\StockTransfers\Pages;

use App\Actions\StockTransfers\CancelStockTransfer;
use App\Actions\StockTransfers\DispatchStockTransfer;
use App\Actions\StockTransfers\ReceiveStockTransfer;
use App\Actions\StockTransfers\ReturnStockTransferToSource;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryPermission;
use App\Enums\QcPermission;
use App\Enums\StockTransferPermission;
use App\Enums\StockTransferStatus;
use App\Exceptions\InsufficientInventoryException;
use App\Exceptions\InvalidStockTransferTransitionException;
use App\Exceptions\InventoryInvariantException;
use App\Filament\Pages\Qc\RecordedRenewedStockQueue;
use App\Filament\Resources\StockTransfers\StockTransferResource;
use App\Models\QcStockTransferAssignment;
use App\Models\QcStockTransferException;
use App\Models\StockTransferMarketplaceLoss;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\QcAuthorization;
use App\Services\Authorization\StockTransferAuthorization;
use App\Services\Inventory\InventoryAllocationService;
use App\Services\Qc\QcExceptionSettingsService;
use App\Services\Qc\QcStockTransferAssignmentService;
use App\Services\Qc\QcStockTransferReadinessService;
use App\Services\StockTransfers\StockTransferAdvancedService;
use App\Services\StockTransfers\StockTransferReservationService;
use App\Services\StockTransfers\StockTransferService;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use Throwable;

class ViewStockTransfer extends ViewRecord
{
    protected static string $resource = StockTransferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reserveStockSources')
                ->label('Reserve Stock Sources')->color('primary')->icon('heroicon-o-lock-closed')
                ->requiresConfirmation()->modalHeading(fn (): string => "Reserve stock sources — {$this->record->reference}")
                ->modalDescription('Select authorized allocation holders for every product. Quantities must match the transfer. This reserves stock without changing ownership, shipping it or approving QC. Handled By does not select the stock owner.')
                ->visible(fn (): bool => $this->canReserveStockSources() && ! $this->record->reservations()->where('status', 'active')->exists())
                ->authorize(fn (): bool => $this->canReserveStockSources())
                ->schema(fn (): array => $this->stockSourceFields())
                ->action(function (array $data): void {
                    try {
                        $sources = [];
                        foreach ($this->record->items as $item) {
                            $sources[$item->id] = [];
                            foreach ($data['sources_'.$item->id] ?? [] as $row) {
                                $account = (int) $row['account_id'];
                                if (isset($sources[$item->id][$account])) {
                                    throw ValidationException::withMessages(['sources_'.$item->id => 'Select each stock source only once.']);
                                }
                                $sources[$item->id][$account] = (int) $row['quantity'];
                            }
                        }
                        app(StockTransferReservationService::class)->reserve($this->record, $data['idempotency_key'], auth()->user(), $sources);
                    } catch (ValidationException $exception) {
                        $this->failActionValidation($exception, 'Stock sources not reserved');
                    } catch (InsufficientInventoryException|InventoryInvariantException|InvalidStockTransferTransitionException $exception) {
                        Notification::make()->danger()->title('Stock sources not reserved')->body($exception->getMessage())->persistent()->send();
                        throw new Halt;
                    }
                    $this->record->refresh();
                    Notification::make()->success()->title('Stock sources reserved; ownership and QC requirements unchanged.')->send();
                }),
            Action::make('partialShip')
                ->label('Ship Selected Quantities')
                ->color('primary')
                ->schema(fn (): array => $this->quantityFields('ship'))
                ->visible(fn (): bool => in_array($this->record->status, [StockTransferStatus::Draft, StockTransferStatus::Dispatched], true)
                    && auth()->user()->can('dispatch', $this->record)
                    && $this->record->items()->whereColumn('dispatched_quantity', '<', 'quantity')->exists())
                ->disabled(fn (): bool => $this->qcPartialDispatchBlocked())
                ->tooltip(fn (): ?string => $this->qcPartialDispatchBlocked()
                    ? 'No remaining units have valid physical QC or approved QC-exempt coverage.'
                    : null)
                ->action(fn (array $data) => $this->runTransferAction('Cannot ship transfer quantities', fn () => app(StockTransferAdvancedService::class)->ship($this->record, $this->lineQuantities($data, 'ship'), (string) str()->uuid(), auth()->user()))),
            Action::make('dispatch')
                ->label('Ship')
                ->color('primary')
                ->requiresConfirmation()
                ->modalDescription('Confirm all Transfer lines physically left the source location.')
                ->visible(fn (): bool => $this->record->status === StockTransferStatus::Draft && auth()->user()->can('dispatch', $this->record))
                ->disabled(fn (): bool => $this->qcDispatchBlocked())
                ->tooltip(fn (): ?string => $this->qcDispatchBlocked() ? 'Dispatch requires current physical QC or approved QC-exempt coverage for all Renewed units.' : null)
                ->action(fn () => $this->runTransferAction(
                    'Cannot ship transfer',
                    fn () => app(DispatchStockTransfer::class)->handle($this->record, (string) str()->uuid(), auth()->user()),
                    appendSourceLocation: true,
                )),
            Action::make('receive')
                ->label('Receive')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription('Confirm all In Transit lines physically arrived at the destination.')
                ->visible(fn (): bool => $this->hasInTransitUnits() && auth()->user()->can('receive', $this->record))
                ->action(fn () => $this->runTransferAction(
                    'Cannot receive transfer',
                    fn () => app(ReceiveStockTransfer::class)->handle($this->record, (string) str()->uuid(), auth()->user()),
                )),
            Action::make('partialReceive')
                ->label('Receive Selected Quantities')
                ->color('success')
                ->schema(fn (): array => $this->quantityFields('receive'))
                ->visible(fn (): bool => $this->hasInTransitUnits() && auth()->user()->can('receive', $this->record))
                ->action(fn (array $data) => $this->runTransferAction('Cannot receive transfer quantities', fn () => app(StockTransferAdvancedService::class)->receive($this->record, $this->lineQuantities($data, 'receive'), (string) str()->uuid(), auth()->user()))),
            Action::make('reportMarketplaceLoss')
                ->label('Report Marketplace Loss')->color('danger')
                ->schema([
                    Select::make('item_id')->label('Received item')->options(fn (): array => $this->record->items()->where('received_quantity', '>', 0)->get()->mapWithKeys(fn ($item): array => [$item->id => "{$item->sku} — received {$item->received_quantity}"])->all())->required(),
                    TextInput::make('quantity')->numeric()->integer()->minValue(1)->required(),
                    TextInput::make('marketplace_reference')->label('Marketplace reference')->maxLength(255),
                    Textarea::make('notes')->maxLength(2000),
                ])
                ->visible(fn (): bool => $this->record->status === StockTransferStatus::Received && auth()->user()->can('receive', $this->record))
                ->action(fn (array $data) => $this->runTransferAction('Cannot report marketplace loss', fn () => app(StockTransferAdvancedService::class)->reportMarketplaceLoss($this->record, (int) $data['item_id'], (int) $data['quantity'], (string) str()->uuid(), auth()->user(), $data['marketplace_reference'] ?? null, $data['notes'] ?? null))),
            Action::make('investigateMarketplaceLoss')
                ->label('Start Loss Investigation')->color('warning')
                ->schema([
                    $this->lossSelector('pending'),
                    Textarea::make('notes')->maxLength(2000),
                ])
                ->visible(fn (): bool => auth()->user()->can('receive', $this->record) && $this->record->marketplaceLosses()->where('status', 'pending')->exists())
                ->action(fn (array $data) => $this->runTransferAction('Cannot start loss investigation', function () use ($data) {
                    $loss = $this->record->marketplaceLosses()->where('status', 'pending')->findOrFail((int) $data['loss_id']);

                    return app(StockTransferAdvancedService::class)->investigateMarketplaceLoss($loss, auth()->user(), $data['notes'] ?? null);
                })),
            Action::make('submitMarketplaceClaim')
                ->label('Submit Marketplace Claim')->color('primary')
                ->schema([$this->lossSelector('investigating'), TextInput::make('claim_reference')->required()->maxLength(255), TextInput::make('claim_amount')->numeric()->minValue(0), Textarea::make('notes')->maxLength(2000)])
                ->visible(fn (): bool => auth()->user()->can('receive', $this->record) && $this->record->marketplaceLosses()->where('status', 'investigating')->exists())
                ->action(fn (array $data) => $this->runTransferAction('Cannot submit marketplace claim', function () use ($data) {
                    $loss = $this->record->marketplaceLosses()->where('status', 'investigating')->findOrFail((int) $data['loss_id']);

                    return app(StockTransferAdvancedService::class)->submitMarketplaceClaim($loss, auth()->user(), $data['claim_reference'], $data['notes'] ?? null, $data['claim_amount'] ?? null);
                })),
            Action::make('closeMarketplaceClaim')
                ->label('Close Marketplace Claim')->color('success')
                ->schema([$this->lossSelector('claim_submitted'), Select::make('outcome')->options(['reimbursed' => 'Reimbursed', 'rejected' => 'Rejected', 'resolved' => 'Resolved'])->required(), TextInput::make('reimbursed_amount')->numeric()->minValue(0), Textarea::make('notes')->maxLength(2000)])
                ->visible(fn (): bool => auth()->user()->can('receive', $this->record) && $this->record->marketplaceLosses()->where('status', 'claim_submitted')->exists())
                ->action(fn (array $data) => $this->runTransferAction('Cannot close marketplace claim', function () use ($data) {
                    $loss = $this->record->marketplaceLosses()->where('status', 'claim_submitted')->findOrFail((int) $data['loss_id']);

                    return app(StockTransferAdvancedService::class)->closeMarketplaceClaim($loss, auth()->user(), $data['outcome'], $data['notes'] ?? null, $data['reimbursed_amount'] ?? null);
                })),
            Action::make('cancel')
                ->label('Cancel Draft')
                ->color('danger')
                ->requiresConfirmation()
                ->schema([Textarea::make('reason')->required()->maxLength(2000)])
                ->visible(fn (): bool => $this->record->status === StockTransferStatus::Draft && auth()->user()->can('cancel', $this->record))
                ->action(fn (array $data) => $this->runTransferAction(
                    'Cannot cancel transfer',
                    fn () => app(CancelStockTransfer::class)->handle($this->record, $data['reason'], (string) str()->uuid(), auth()->user()),
                )),
            Action::make('qcExceptionSettings')
                ->label('QC Exception Settings')->icon('heroicon-o-adjustments-horizontal')
                ->visible(fn (): bool => app(QcExceptionSettingsService::class)->ownerCanManage(auth()->user()))
                ->tooltip('Owner-controlled activation is shared with Purchasing.')
                ->url(fn (): string => RecordedRenewedStockQueue::getUrl()),
            Action::make('approveQcException')
                ->label('Approve QC Exception')->color('primary')->icon('heroicon-o-exclamation-triangle')
                ->requiresConfirmation()->modalHeading(fn (): string => "Approve QC exception — {$this->record->reference}")
                ->modalDescription('Uses the existing Purchasing QC exception activation and Release Without QC permission. No inspection, QC pass or certificate will be created. Only the approved quantity may ship; normal stock, ownership and dispatch controls still apply. An exception cannot be revoked after dispatch begins.')
                ->visible(fn (): bool => auth()->user() !== null && app(QcStockTransferAssignmentService::class)->canApproveException(auth()->user(), $this->record))
                ->schema([
                    Select::make('stock_transfer_item_id')->label('Renewed Transfer Item')->required()->options(fn (): array => collect(app(QcStockTransferReadinessService::class)->forTransfer($this->record)['lines'])
                        ->filter(fn (array $line): bool => $line['required'] > 0 && $line['remaining'] > 0 && $line['status'] !== 'attention_required')
                        ->mapWithKeys(fn (array $line): array => [$line['stock_transfer_item_id'] => "{$line['sku']} · {$line['remaining']} units without QC coverage"])->all()),
                    TextInput::make('quantity')->label('QC-exempt quantity')->numeric()->integer()->minValue(1)->required(),
                    Textarea::make('reason')->label('Exception reason')->required()->minLength(10)->maxLength(2000)->rows(3),
                    Hidden::make('idempotency_key')->default(fn (): string => (string) str()->uuid())->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        app(QcStockTransferAssignmentService::class)->approveException($this->record, (int) $data['stock_transfer_item_id'], (int) $data['quantity'], $data['reason'], $data['idempotency_key'], auth()->user());
                    } catch (ValidationException $exception) {
                        $this->failActionValidation($exception, 'QC exception not approved');
                    }
                    $this->record->refresh();
                    Notification::make()->warning()->title('QC-exempt quantity approved — no inspection or stock movement recorded.')->send();
                }),
            Action::make('revokeQcException')
                ->label('Revoke QC Exception')->color('danger')->requiresConfirmation()
                ->visible(fn (): bool => auth()->user() !== null && app(QcStockTransferAssignmentService::class)->canRevokeException(auth()->user(), $this->record) && $this->record->qcExceptions()->active()->exists())
                ->schema([
                    Select::make('exception_id')->label('Approval')->required()->options(fn (): array => $this->record->qcExceptions()->active()->with('transferItem')->get()
                        ->mapWithKeys(fn (QcStockTransferException $exception): array => [$exception->id => "#{$exception->id} · {$exception->transferItem->sku} · {$exception->quantity} QC-exempt units"])->all()),
                    Textarea::make('reason')->label('Revocation reason')->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    $exception = $this->record->qcExceptions()->findOrFail($data['exception_id']);
                    app(QcStockTransferAssignmentService::class)->revokeException($this->record, $exception, $data['reason'], auth()->user());
                    $this->record->refresh();
                    Notification::make()->success()->title('QC exception revoked; history retained.')->send();
                }),
            Action::make('releaseQcAssignment')
                ->label('Release QC Device')
                ->color('danger')
                ->schema([
                    Select::make('assignment_id')->label('Assigned QC Device')->required()->options(fn (): array => $this->record->qcAssignments()
                        ->active()->with('device')->orderBy('id')->get()
                        ->mapWithKeys(fn (QcStockTransferAssignment $assignment): array => [$assignment->id => $assignment->device->reference.' · '.$assignment->device->serial])->all()),
                    Textarea::make('release_reason')->label('Reason')->required()->maxLength(2000),
                ])
                ->visible(fn (): bool => $this->record->status === StockTransferStatus::Draft
                    && auth()->user() !== null
                    && app(StockTransferAuthorization::class)->allows(auth()->user(), StockTransferPermission::Dispatch, $this->record)
                    && app(QcAuthorization::class)->allows(auth()->user(), QcPermission::ViewOrderAssignments)
                    && app(QcAuthorization::class)->allows(auth()->user(), QcPermission::ReleaseMarketplaceTransferDevice)
                    && app(QcStockTransferReadinessService::class)->isRequired($this->record)
                    && $this->record->qcAssignments()->active()->exists())
                ->action(function (array $data): void {
                    $assignment = QcStockTransferAssignment::query()->where('stock_transfer_id', $this->record->id)->findOrFail($data['assignment_id']);
                    app(QcStockTransferAssignmentService::class)->release($this->record, $assignment, $data['release_reason'], auth()->user());
                    $this->record->refresh();
                    Notification::make()->success()->title('QC device released from this Draft transfer.')->send();
                }),
            Action::make('closeUnshippedRemainder')
                ->label('Close Unshipped Remainder')->color('primary')
                ->modalHeading('Confirm remaining units stayed at the original source')
                ->modalDescription('Use only after all shipped units are received or returned. This releases the remaining source reservation; it does not receive or credit stock at either warehouse. Requested and shipped history is retained.')
                ->schema([
                    Toggle::make('confirmed_at_source')->label('I physically confirmed the unshipped units at the original source warehouse')->required()->rules(['accepted']),
                    Textarea::make('reason')->required()->minLength(10)->maxLength(2000),
                    Hidden::make('idempotency_key')->default(fn (): string => (string) str()->uuid())->required(),
                ])
                ->visible(fn (): bool => $this->record->status === StockTransferStatus::Dispatched && ! $this->hasInTransitUnits()
                    && $this->record->items->contains(fn ($item): bool => $item->dispatched_quantity < $item->quantity)
                    && auth()->user()->can('cancel', $this->record))
                ->action(fn (array $data) => $this->runTransferAction('Cannot close source remainder', fn () => app(StockTransferService::class)
                    ->closeUnshippedRemainder($this->record, $data['reason'], $data['idempotency_key'], auth()->user(), (bool) ($data['confirmed_at_source'] ?? false)))),
            Action::make('return')
                ->label('Confirm Returned to Source')
                ->color('danger')
                ->requiresConfirmation()
                ->schema([Textarea::make('reason')->required()->maxLength(2000)])
                ->modalDescription('Confirm only the outstanding in-transit units physically returned to the original source. Previously received destination stock is not returned again.')
                ->visible(fn (): bool => $this->hasInTransitUnits() && auth()->user()->can('cancel', $this->record))
                ->action(fn (array $data) => $this->runTransferAction(
                    'Cannot return transfer to source',
                    fn () => app(ReturnStockTransferToSource::class)->handle($this->record, $data['reason'], (string) str()->uuid(), auth()->user()),
                )),
        ];
    }

    private function hasInTransitUnits(): bool
    {
        return $this->record->status === StockTransferStatus::Dispatched
            && $this->record->items->contains(fn ($item): bool => $item->inTransitQuantity() > 0);
    }

    private function lossSelector(string $status): Select
    {
        return Select::make('loss_id')
            ->label('Marketplace Loss / Product / Quantity')
            ->options(fn (): array => $this->record->marketplaceLosses()
                ->where('status', $status)
                ->with('item')
                ->orderBy('id')
                ->get()
                ->mapWithKeys(fn (StockTransferMarketplaceLoss $loss): array => [
                    $loss->id => ($loss->item?->sku ?? 'Unknown SKU')
                        .' · '.($loss->item?->product_name ?? 'Product')
                        .' · Reported Qty: '.$loss->quantity
                        .($loss->marketplace_reference ? ' · '.$loss->marketplace_reference : ''),
                ])->all())
            ->searchable()
            ->required();
    }

    private function canReserveStockSources(): bool
    {
        $actor = auth()->user();

        return $actor !== null && $this->record->status === StockTransferStatus::Draft
            && $this->record->destinationWarehouse->location_type === InventoryLocationType::MarketplaceFulfilment
            && app(StockTransferAuthorization::class)->allows($actor, StockTransferPermission::Dispatch, $this->record)
            && app(InventoryAuthorization::class)->allows($actor, InventoryPermission::Reserve)
            && app(InventoryAllocationService::class)->canSelectOrderSources($actor);
    }

    private function stockSourceFields(): array
    {
        $fields = $this->record->items->map(fn ($item): Section => Section::make("{$item->sku} · {$item->quantity} units")
            ->description($item->product_name)
            ->schema([
                Repeater::make('sources_'.$item->id)->label('Stock Sources')->minItems(1)->defaultItems(1)
                    ->addActionLabel('Split Across Another Source')->columns(2)->schema([
                        Select::make('account_id')->label('Allocation Source')->required()->distinct()->searchable()
                            ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                            ->options(fn (): array => app(InventoryAllocationService::class)->orderSourceOptions($item->product_id, $this->record->source_warehouse_id, auth()->user())),
                        TextInput::make('quantity')->label('Source Quantity')->numeric()->integer()->minValue(1)->maxValue($item->quantity)->default($item->quantity)->required(),
                    ]),
            ]))->all();
        $fields[] = Hidden::make('idempotency_key')->default(fn (): string => (string) str()->uuid())->required()->uuid();

        return $fields;
    }

    private function failActionValidation(ValidationException $exception, string $title): never
    {
        $statePath = $this->getMountedActionSchema()->getStatePath();
        $errors = [];
        foreach ($exception->errors() as $field => $messages) {
            $errors[str_starts_with($field, "{$statePath}.") ? $field : "{$statePath}.{$field}"] = $messages;
        }
        Notification::make()->danger()->title($title)
            ->body(collect($exception->errors())->flatten()->unique()->implode(' '))->persistent()->send();

        throw ValidationException::withMessages($errors);
    }

    /** @param callable(): mixed $operation */
    private function runTransferAction(string $title, callable $operation, bool $appendSourceLocation = false): void
    {
        try {
            $operation();
            $this->record->refresh();
        } catch (InsufficientInventoryException|InventoryInvariantException|InvalidStockTransferTransitionException $exception) {
            Notification::make()
                ->danger()
                ->title($title)
                ->body($this->businessFailureMessage($exception, $appendSourceLocation))
                ->send();

            throw new Halt;
        }
    }

    private function businessFailureMessage(Throwable $exception, bool $appendSourceLocation): string
    {
        $message = rtrim($exception->getMessage(), ". \t\n\r\0\x0B");

        if ($appendSourceLocation && $exception instanceof InsufficientInventoryException) {
            $sourceName = $this->record->sourceWarehouse()->value('name');

            if (filled($sourceName)) {
                $message .= " at {$sourceName}";
            }
        }

        return "{$message}.";
    }

    private function qcDispatchBlocked(): bool
    {
        $readiness = app(QcStockTransferReadinessService::class)->forTransfer($this->record);

        return $readiness['required'] > 0 && $readiness['status'] !== 'ready';
    }

    private function qcPartialDispatchBlocked(): bool
    {
        return ! collect(app(QcStockTransferReadinessService::class)->forTransfer($this->record)['lines'])->contains(fn (array $line): bool => $line['quantity'] > $line['dispatched'] && ($line['required'] === 0 || ($line['status'] !== 'attention_required' && $line['dispatched'] < $line['valid'] + $line['exempt'])));
    }

    /** @return array<int, Section> */
    private function quantityFields(string $mode): array
    {
        $readiness = $mode === 'ship' ? collect(app(QcStockTransferReadinessService::class)->forTransfer($this->record)['lines'])->keyBy('stock_transfer_item_id')->all() : [];

        return $this->record->items()->get()
            ->filter(fn ($item): bool => $this->eligibleQuantity($item, $mode, $readiness) > 0)
            ->map(function ($item) use ($mode, $readiness): Section {
                $eligible = $this->eligibleQuantity($item, $mode, $readiness);

                return Section::make("{$item->sku} · {$item->product_name}")
                    ->description("Requested: {$item->quantity} · Shipped: {$item->dispatched_quantity} · Received: {$item->received_quantity} · Eligible now: {$eligible}")
                    ->schema([
                        TextInput::make('quantity_'.$item->id)
                            ->label($mode === 'ship' ? 'Ship Now' : 'Receive Now')
                            ->numeric()->integer()->minValue(0)->maxValue($eligible)
                            ->default($eligible)->required(),
                    ])->compact();
            })->values()->all();
    }

    private function eligibleQuantity(mixed $item, string $mode, array $readiness = []): int
    {
        $line = $readiness[$item->id] ?? null;
        if ($mode === 'ship' && $line !== null && $line['required'] > 0) {
            return $line['status'] === 'attention_required' ? 0 : max(0, min((int) $item->quantity, $line['valid'] + $line['exempt']) - (int) $item->dispatched_quantity);
        }

        return $mode === 'ship'
            ? max(0, (int) $item->quantity - (int) $item->dispatched_quantity)
            : max(0, (int) $item->inTransitQuantity());
    }

    /** @return array<int,int> */
    private function lineQuantities(array $data, string $mode): array
    {
        $quantities = [];
        $validKeys = [];

        foreach ($this->record->items()->get() as $item) {
            $key = 'quantity_'.$item->id;
            $validKeys[] = $key;
            $eligible = $this->eligibleQuantity($item, $mode);
            $raw = $data[$key] ?? 0;

            if (! is_numeric($raw) || (int) $raw < 0 || (int) $raw > $eligible || (float) $raw !== (float) (int) $raw) {
                throw ValidationException::withMessages([$key => 'Quantity must be a whole number within the eligible transfer balance.']);
            }

            if ((int) $raw > 0) {
                $quantities[$item->id] = (int) $raw;
            }
        }

        foreach (array_keys($data) as $key) {
            if (str_starts_with((string) $key, 'quantity_') && ! in_array($key, $validKeys, true)) {
                throw ValidationException::withMessages(['quantities' => 'Unknown transfer product quantity.']);
            }
        }

        if ($quantities === []) {
            throw ValidationException::withMessages(['quantities' => 'Enter a positive quantity for at least one product.']);
        }

        return $quantities;
    }
}
