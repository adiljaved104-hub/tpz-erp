<?php

namespace App\Filament\Pages;

use App\Actions\Returns\CreateMarketplaceReturnRemoval as CreateMarketplaceRemovalAction;
use App\DTOs\Returns\CreateMarketplaceReturnRemovalData;
use App\DTOs\Returns\InspectCustomerReturnItemData;
use App\DTOs\Returns\MarketplaceRemovalItemData;
use App\Enums\CustomerReturnPermission;
use App\Enums\CustomerReturnStatus;
use App\Enums\MarketplaceRemovalSourceStockType;
use App\Enums\MarketplaceReturnPermission;
use App\Exceptions\CustomerReturnException;
use App\Filament\Pages\Service\RepairManagement;
use App\Filament\Resources\Complaints\ComplaintResource;
use App\Filament\Resources\CustomerReturns\CustomerReturnResource;
use App\Filament\Resources\CustomerReturns\Schemas\CustomerReturnForm;
use App\Filament\Resources\InternalRepairs\InternalRepairResource;
use App\Filament\Resources\MarketplaceReturnRemovals\MarketplaceReturnRemovalResource;
use App\Filament\Resources\QcInspections\QcInspectionResource;
use App\Filament\Resources\SafetClaims\SafetClaimResource;
use App\Filament\Resources\WarrantyRepairs\WarrantyRepairResource;
use App\Models\CustomerReturn;
use App\Models\MarketplaceReturnRemoval;
use App\Models\User;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Authorization\MarketplaceReturnAuthorization;
use App\Services\Dashboard\DashboardTrendSeries;
use App\Services\Dashboard\ReturnQuantityMetrics;
use App\Services\Returns\CustomerReturnUnifiedWorkflowService;
use App\Services\Returns\MarketplaceReturnService;
use App\Services\UserTimezoneResolver;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class ReturnsQcWorkspace extends BaseOperationalWorkspace
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static string|\UnitEnum|null $navigationGroup = 'Returns & Service';

    protected static ?string $navigationLabel = 'Return & QC';

    protected static ?string $slug = 'returns-qc-workspace';

    #[Locked]
    public ?string $returnSubmissionKey = null;

    #[Locked]
    public ?string $removalSubmissionKey = null;

    #[Locked]
    public ?int $quickViewId = null;

    #[Locked]
    public ?string $quickViewKind = null;

    public function openReturnQuickView(string $kind, int $id): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(in_array($kind, ['customer', 'removal'], true) && $id > 0, 404);
        $this->loadQuickViewRecord($kind, $id);
        $this->quickViewKind = $kind;
        $this->quickViewId = $id;
        $this->mountAction('quickViewReturn');
    }

    /**
     * A new scoped query is required every time the modal renders: IDs sent
     * from the browser must never bypass the resource policy or row scope.
     */
    private function loadQuickViewRecord(string $kind, int $id): CustomerReturn|MarketplaceReturnRemoval
    {
        $resource = $kind === 'customer'
            ? CustomerReturnResource::class : MarketplaceReturnRemovalResource::class;
        abort_unless($resource::canViewAny(), 403);
        $record = $resource::getEloquentQuery()->whereKey($id)->first();
        abort_if($record === null, 404);
        abort_unless($resource::canView($record), 403);
        if ($record instanceof CustomerReturn) {
            $record->loadMissing(['displayItems', 'platform:id,name',
                'fulfillmentWarehouse:id,name', 'receivingWarehouse:id,name']);
        } else {
            $record->loadMissing(['displayItems', 'platform:id,name',
                'sourceWarehouse:id,name', 'destinationWarehouse:id,name']);
        }

        return $record;
    }

    private function quickViewContent(): View
    {
        abort_unless($this->quickViewKind !== null && $this->quickViewId !== null, 404);
        $record = $this->loadQuickViewRecord($this->quickViewKind, $this->quickViewId);
        $isCustomer = $record instanceof CustomerReturn;
        $status = $record->status;
        $removalSummary = $isCustomer ? null : app(MarketplaceReturnService::class)->quantitySummary($record);
        $actionLabel = 'Open full record';
        if ($isCustomer && $status === CustomerReturnStatus::Draft
            && (auth()->user()->can('return.receive', $record)
                || auth()->user()->can('return.record_marketplace_disposition', $record))) {
            $actionLabel = 'Open to Process Return';
        } elseif ($isCustomer && $status === CustomerReturnStatus::QcPending
            && auth()->user()->can('return.inspect', $record)) {
            $actionLabel = 'Open to Continue QC';
        } elseif (! $isCustomer && $removalSummary['pending_dispatch'] > 0
            && auth()->user()->can('marketplace_return.dispatch_to_company', $record)) {
            $actionLabel = 'Open to Process Dispatch';
        } elseif (! $isCustomer && $removalSummary['in_transit'] > 0
            && auth()->user()->can('marketplace_return.receive_company', $record)) {
            $actionLabel = 'Open to Process Receipt';
        } elseif (! $isCustomer && $removalSummary['pending_qc'] > 0
            && auth()->user()->can('return.inspect')) {
            $actionLabel = 'Open to Process QC';
        }

        return view('filament.pages.partials.returns-quick-view', [
            'record' => $record,
            'isCustomer' => $isCustomer,
            'removalSummary' => $removalSummary,
            'canDispatch' => ! $isCustomer && $removalSummary['pending_dispatch'] > 0 && auth()->user()->can('marketplace_return.dispatch_to_company', $record),
            'canReceive' => ! $isCustomer && $removalSummary['in_transit'] > 0 && auth()->user()->can('marketplace_return.receive_company', $record),
            'canCancel' => ! $isCustomer && $removalSummary['pending_dispatch'] > 0 && auth()->user()->can('marketplace_return.cancel_undispatched', $record),
            'canInspect' => ! $isCustomer && $removalSummary['pending_qc'] > 0 && auth()->user()->can('return.inspect'),
            'actionLabel' => $actionLabel,
            'fullUrl' => $isCustomer
                ? CustomerReturnResource::getUrl('view', ['record' => $record])
                : MarketplaceReturnRemovalResource::getUrl('view', ['record' => $record]),
        ]);
    }

    public function mount(): void
    {
        parent::mount();
        $this->returnSubmissionKey = (string) Str::uuid();
        $this->removalSubmissionKey = (string) Str::uuid();
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->workspaceRecordDialogAction(),
            Action::make('quickViewReturn')
                ->label('Quick View')
                ->modalHeading('Return / Removal Details')
                ->modalWidth('5xl')
                ->modalContent(fn (): View => $this->quickViewContent())
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->visible(fn (): bool => static::canAccess()),
            $this->removalProcessAction('dispatch'),
            $this->removalProcessAction('receive'),
            $this->removalProcessAction('cancel'),
            $this->removalProcessAction('inspect'),
            Action::make('createCustomerReturn')
                ->label('Create Customer Return')
                ->modalHeading('Create Customer Return')
                ->modalWidth('6xl')
                ->extraModalWindowAttributes(['class' => 'tpz-return-workspace-modal'])
                ->modalSubmitAction(false)
                ->extraModalFooterActions(fn (Action $action): array => [
                    $action->makeModalSubmitAction('savePending', arguments: ['complete' => false])
                        ->label('Save Pending'),
                    $action->makeModalSubmitAction('receiveAndQc', arguments: ['complete' => true])
                        ->label('Receive & Complete QC')
                        ->color('success')
                        ->visible(fn (): bool => ! CustomerReturnForm::requiresMarketplaceDisposition($this->mountedActions[0]['data']['order_id'] ?? null) && app(CustomerReturnAuthorization::class)->allows(auth()->user(), CustomerReturnPermission::Receive)
                            && app(CustomerReturnAuthorization::class)->allows(auth()->user(), CustomerReturnPermission::Inspect)),
                ])
                ->model(CustomerReturn::class)
                ->visible(fn (): bool => static::canAccess() && CustomerReturnResource::canCreate())
                ->schema(fn (Schema $schema): Schema => CustomerReturnResource::form($schema))
                ->action(function (array $data, array $arguments): void {
                    abort_unless(static::canAccess() && CustomerReturnResource::canCreate(), 403);
                    $complete = (bool) ($arguments['complete'] ?? false);
                    if ($complete) {
                        abort_unless(app(CustomerReturnAuthorization::class)->allows(auth()->user(), CustomerReturnPermission::Receive)
                            && app(CustomerReturnAuthorization::class)->allows(auth()->user(), CustomerReturnPermission::Inspect), 403);
                    }

                    try {
                        $record = app(CustomerReturnUnifiedWorkflowService::class)->submit(
                            $data, auth()->user(), $complete, $this->returnSubmissionKey ?? (string) Str::uuid(),
                        );
                    } catch (CustomerReturnException $exception) {
                        Notification::make()->danger()->title('Cannot process return')
                            ->body($exception->getMessage())->send();

                        throw new Halt;
                    }

                    $this->returnSubmissionKey = (string) Str::uuid();
                    Notification::make()->success()
                        ->title($complete ? 'Return received and QC recorded' : 'Return saved pending')
                        ->body('Return '.($record->reference ?? '#'.$record->id).' created.')->send();
                    $this->dispatch('workspace-records-updated');
                }),
            Action::make('createMarketplaceRemoval')
                ->label('Create Marketplace Removal')
                ->modalHeading('Create Marketplace Return Removal')
                ->modalWidth('6xl')
                ->model(MarketplaceReturnRemoval::class)
                ->visible(fn (): bool => static::canAccess() && MarketplaceReturnRemovalResource::canCreate())
                ->schema(fn (Schema $schema): Schema => MarketplaceReturnRemovalResource::form($schema))
                ->action(function (array $data): void {
                    abort_unless(static::canAccess() && MarketplaceReturnRemovalResource::canCreate(), 403);
                    try {
                        $record = app(CreateMarketplaceRemovalAction::class)->handle(
                            new CreateMarketplaceReturnRemovalData(
                                (int) $data['marketplace_platform_id'],
                                (int) $data['source_warehouse_id'],
                                (int) $data['destination_warehouse_id'],
                                array_map(fn (array $item): MarketplaceRemovalItemData => new MarketplaceRemovalItemData(
                                    (int) $item['product_id'],
                                    MarketplaceRemovalSourceStockType::from($item['source_stock_type']),
                                    (int) $item['quantity'],
                                    isset($item['customer_return_item_id']) ? (int) $item['customer_return_item_id'] : null,
                                ), $data['items']),
                                $this->removalSubmissionKey ?? (string) Str::uuid(),
                                $data['external_removal_reference'] ?? null,
                                $data['notes'] ?? null,
                            ),
                            auth()->user(),
                        );
                    } catch (CustomerReturnException $exception) {
                        Notification::make()->danger()->title('Cannot request Marketplace Removal')
                            ->body($exception->getMessage())->send();
                        throw new Halt;
                    }

                    $this->removalSubmissionKey = (string) Str::uuid();
                    Notification::make()->success()->title('Marketplace Removal created')
                        ->body('Removal '.($record->reference ?? '#'.$record->id).' created.')->send();
                    $this->dispatch('workspace-records-updated');
                }),
        ];
    }

    public function mountRemovalAction(string $type): void
    {
        abort_unless(static::canAccess(), 403);
        $removal = $this->authorizedQuickViewRemoval();
        $summary = app(MarketplaceReturnService::class)->quantitySummary($removal);
        $permission = match ($type) {
            'dispatch' => MarketplaceReturnPermission::DispatchToCompany,
            'receive' => MarketplaceReturnPermission::ReceiveCompany,
            'cancel' => MarketplaceReturnPermission::CancelUndispatched,
            'inspect' => null,
            default => abort(404),
        };
        if ($permission instanceof MarketplaceReturnPermission) {
            app(MarketplaceReturnAuthorization::class)->authorize(auth()->user(), $permission, $removal);
        } else {
            abort_unless(auth()->user()->can('return.inspect'), 403);
            app(MarketplaceReturnAuthorization::class)->authorize(auth()->user(), MarketplaceReturnPermission::View, $removal);
        }
        abort_if(match ($type) {
            'dispatch', 'cancel' => $summary['pending_dispatch'] < 1,
            'receive' => $summary['in_transit'] < 1,
            'inspect' => $summary['pending_qc'] < 1,
        }, 409);

        $action = match ($type) {
            'dispatch' => 'processRemovalDispatch',
            'receive' => 'processRemovalReceive',
            'cancel' => 'processRemovalCancel',
            'inspect' => 'processRemovalInspect',
        };
        $this->unmountAction();
        $this->mountAction($action);
    }

    private function removalProcessAction(string $type): Action
    {
        $label = match ($type) {
            'dispatch' => 'Partial Dispatch', 'receive' => 'Partial Receiving', 'cancel' => 'Cancel Outstanding Quantity', default => 'QC Marketplace Removal',
        };

        return Action::make('processRemoval'.str($type)->studly()->toString())
            ->label($label)
            ->modalHeading($label)
            ->modalWidth('6xl')
            ->extraModalWindowAttributes(['class' => 'tpz-operational-form-dialog tpz-return-workspace-modal'])
            ->extraAttributes(['class' => 'hidden'])
            ->modalSubmitActionLabel(match ($type) {
                'dispatch' => 'Record Dispatch', 'receive' => 'Record Receiving', 'cancel' => 'Cancel Quantity', default => 'Record QC',
            })
            ->schema(fn (): array => match ($type) {
                'dispatch' => [$this->removalQuantityRepeater('dispatch'), TextInput::make('external_reference')->label('Shipment / Carrier Reference')->maxLength(255), $this->operationKeyField()],
                'receive' => [$this->removalQuantityRepeater('receive'), TextInput::make('external_reference')->label('Delivery / Receiving Reference')->maxLength(255), $this->operationKeyField()],
                'cancel' => [$this->removalQuantityRepeater('cancel'), Textarea::make('reason')->label('Cancellation reason')->required()->maxLength(2000), $this->operationKeyField()],
                default => [
                    Select::make('item_id')->label('Product awaiting QC')->searchable()->options(fn (): array => $this->quickViewQcOptions())->required(),
                    TextInput::make('sellable_quantity')->label('Sellable Qty')->integer()->minValue(0)->default(0)->required(),
                    TextInput::make('damaged_quantity')->label('Damaged Qty')->integer()->minValue(0)->default(0)->required(),
                    Textarea::make('notes')->maxLength(2000),
                    $this->operationKeyField(),
                ],
            })
            ->action(fn (array $data) => $this->processQuickViewRemoval($type, $data));
    }

    private function operationKeyField(): Hidden
    {
        return Hidden::make('idempotency_key')->default(fn (): string => (string) Str::uuid())->required();
    }

    private function removalQuantityRepeater(string $type): Repeater
    {
        $removal = $this->authorizedQuickViewRemoval();

        return Repeater::make('quantities')
            ->label(match ($type) {
                'dispatch' => 'Shipment quantities', 'receive' => 'Received quantities', default => 'Cancellation quantities',
            })
            ->default(fn (): array => $removal->items()->with('product')->get()->map(function ($item) use ($type): array {
                $cancelled = (int) $item->quantityEvents()->where('event_type', 'cancel')->sum('quantity');
                $remaining = match ($type) {
                    'dispatch', 'cancel' => max(0, (int) $item->quantity - (int) $item->dispatched_quantity - $cancelled),
                    'receive' => max(0, (int) $item->dispatched_quantity - (int) $item->received_quantity),
                };

                return ['item_id' => $item->id, 'product_label' => $item->product->sku.' · '.$item->product->name, 'quantity' => $remaining];
            })->filter(fn (array $line): bool => $line['quantity'] > 0)->values()->all())
            ->minItems(0)->addable(false)->deletable(false)->reorderable(false)
            ->schema([
                Hidden::make('item_id')->required(),
                TextInput::make('product_label')->label('Product')->disabled()->dehydrated(false),
                TextInput::make('quantity')->label('Qty')->integer()->minValue(0)->required(),
            ])->columns(2);
    }

    /** @return array<int, int> */
    private function removalQuantityMap(array $data): array
    {
        return collect($data['quantities'] ?? [])->mapWithKeys(fn (array $line): array => [(int) $line['item_id'] => (int) $line['quantity']])->all();
    }

    /** @return array<int, string> */
    private function quickViewQcOptions(): array
    {
        $removal = $this->authorizedQuickViewRemoval();

        return $removal->items()->with('product')->get()->mapWithKeys(function ($item): array {
            $pending = app(MarketplaceReturnService::class)->pendingRemovalQcQuantity($item);
            if ($pending < 1 || $item->destination_product_inventory_id === null) {
                return [];
            }

            $product = $item->product;
            $specifications = collect([$product->model, $product->processor_model ?: $product->processor, $product->ram, $product->storage, $product->screen_size])->filter()->implode(' · ');
            $label = trim(($product->model ? $product->model.' · ' : '').$product->sku.' · '.$product->name);

            return [$item->id => $label.($specifications !== '' ? ' · '.$specifications : '').' · Pending QC: '.$pending];
        })->all();
    }

    private function authorizedQuickViewRemoval(): MarketplaceReturnRemoval
    {
        abort_unless($this->quickViewKind === 'removal' && $this->quickViewId !== null, 404);
        $removal = $this->loadQuickViewRecord('removal', $this->quickViewId);
        abort_unless($removal instanceof MarketplaceReturnRemoval, 404);

        return $removal;
    }

    private function processQuickViewRemoval(string $type, array $data): void
    {
        $removal = $this->authorizedQuickViewRemoval();
        $service = app(MarketplaceReturnService::class);
        $actor = auth()->user();
        $key = (string) $data['idempotency_key'];
        try {
            match ($type) {
                'dispatch' => $service->dispatch($removal, $key, $actor, $this->removalQuantityMap($data), $data['external_reference'] ?? null),
                'receive' => $service->receive($removal, $key, $actor, $this->removalQuantityMap($data), $data['external_reference'] ?? null),
                'cancel' => $service->cancelOutstanding($removal, $key, $actor, (string) $data['reason'], $this->removalQuantityMap($data)),
                'inspect' => $this->inspectQuickViewRemoval($service, $removal, $actor, $data, $key),
            };
        } catch (CustomerReturnException $exception) {
            Notification::make()->danger()->title('Cannot process Marketplace Removal')->body($exception->getMessage())->send();
            throw new Halt;
        }

        Notification::make()->success()->title($type === 'inspect' ? 'QC quantity recorded' : 'Marketplace Removal updated')
            ->body($removal->reference.' quantity history updated.')->send();
        $this->dispatch('workspace-records-updated');
    }

    private function inspectQuickViewRemoval(MarketplaceReturnService $service, MarketplaceReturnRemoval $removal, User $actor, array $data, string $key): void
    {
        $item = $removal->items()->findOrFail((int) $data['item_id']);
        abort_unless(array_key_exists($item->id, $this->quickViewQcOptions()), 409);
        $service->inspectRemovalItem($item, new InspectCustomerReturnItemData(
            (int) $data['sellable_quantity'], (int) $data['damaged_quantity'], $key, $data['notes'] ?? null,
        ), $actor);
    }

    #[Url]
    public string $period = 'month';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function setOverviewPeriod(string $period): void
    {
        abort_unless(static::canAccess() && in_array($period, ['today', 'week', 'month', 'custom'], true), 403);
        $this->period = $period;
    }

    protected function overviewMetrics(): Collection
    {
        if ($this->activeModule !== 'overview') {
            return collect();
        }
        $today = CarbonImmutable::now(app(UserTimezoneResolver::class)->resolve(auth()->user()))->startOfDay();
        [$start, $end] = match ($this->period) {
            'today' => [$today, $today->addDay()],
            'week' => [$today->startOfWeek(), $today->startOfWeek()->addWeek()],
            'custom' => [$today, $today],
            default => [$today->startOfMonth(), $today->startOfMonth()->addMonth()],
        };
        if ($this->period === 'custom') {
            if (! validator(['from' => $this->from, 'to' => $this->to], ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']])->passes()) {
                return collect();
            }
            $start = CarbonImmutable::parse($this->from, $today->timezone)->startOfDay();
            $end = CarbonImmutable::parse($this->to, $today->timezone)->startOfDay()->addDay();
        }

        $summary = CustomerReturnResource::canViewAny()
            ? app(ReturnQuantityMetrics::class)->summary(CustomerReturnResource::getEloquentQuery(), $start, $end) : [];
        $metrics = collect([
            ['label' => 'Customer Returns', 'class' => CustomerReturnResource::class, 'icon' => 'heroicon-o-arrow-uturn-left'],
            ['label' => 'Marketplace Return Removals', 'class' => MarketplaceReturnRemovalResource::class, 'icon' => 'heroicon-o-truck'],
            ['label' => 'Safe-T Claims', 'class' => SafetClaimResource::class, 'icon' => 'heroicon-o-shield-check'],
            ['label' => 'QC Inspection Records', 'class' => QcInspectionResource::class, 'icon' => 'heroicon-o-magnifying-glass'],
            ['label' => 'Internal Repairs', 'class' => InternalRepairResource::class, 'icon' => 'heroicon-o-wrench-screwdriver'],
            ['label' => 'Warranty Repairs', 'class' => WarrantyRepairResource::class, 'icon' => 'heroicon-o-cog-6-tooth'],
        ])->filter(fn (array $item): bool => $item['class']::canViewAny())->values()->map(function (array $item, int $index) use ($start, $end, $summary): array {
            $query = $item['class']::getEloquentQuery();

            return $item + ($item['class'] === CustomerReturnResource::class ? $summary['total']
                : app(DashboardTrendSeries::class)->summarize($query, $query->getModel()->qualifyColumn('created_at'), $start, $end)) + [
                    'url' => static::moduleUrlFor($item['class']::getUrl()),
                    'tone' => ['blue', 'green', 'amber', 'violet', 'rose'][$index % 5],
                ];
        })->values();

        if (! CustomerReturnResource::canViewAny()) {
            return $metrics;
        }
        $metrics = $metrics->map(fn (array $metric): array => $metric['class'] === CustomerReturnResource::class
            ? array_replace($metric, ['displayLabel' => 'Total Returns', 'value' => $summary['total']['records'], 'units' => $summary['total']['units'],
                'note' => 'All records; units exclude cancelled returns']) : $metric);
        $url = static::moduleUrlFor(CustomerReturnResource::getUrl());
        $quantities = collect([
            ['pending', 'Pending Returns', 'amber'], ['received', 'Received Returns', 'blue'],
            ['qc_pending', 'QC Pending', 'violet'], ['qc_completed', 'QC Completed', 'green'],
            ['sellable', 'Sellable Returns', 'green'], ['damaged', 'Damaged Returns', 'rose'],
            ['completed', 'Completed Returns', 'green'],
        ])->map(fn (array $definition): array => [
            'label' => $definition[1], ...$summary[$definition[0]],
            'tone' => $definition[2], 'icon' => 'heroicon-o-arrow-uturn-left', 'url' => $url,
        ]);

        return $metrics->take(1)->concat($quantities)->concat($metrics->skip(1))->values();
    }

    protected static function metricResources(): array
    {
        return [
            ['label' => 'Customer Returns', 'class' => CustomerReturnResource::class, 'icon' => 'heroicon-o-arrow-uturn-left'],
            ['label' => 'QC Inspections', 'class' => QcInspectionResource::class, 'icon' => 'heroicon-o-clipboard-document-check'],
        ];
    }

    protected static function recentResources(): array
    {
        return [CustomerReturnResource::class];
    }

    protected static function workspaceDefinition(): array
    {
        return [
            'title' => 'Returns & QC Workspace',
            'eyebrow' => 'Evidence & quality operations',
            'description' => 'Customer returns, inspections, claims and repairs using existing custody and approval workflows.',
            'icon' => 'heroicon-o-squares-2x2',
            'sections' => [
                [
                    'title' => 'Returns & evidence',
                    'description' => 'Review authorized returns and marketplace recovery workflows',
                    'links' => [
                        ['label' => 'Customer Returns', 'class' => CustomerReturnResource::class, 'icon' => 'heroicon-o-arrow-uturn-left'],
                        ['label' => 'Marketplace Return Removals', 'class' => MarketplaceReturnRemovalResource::class, 'icon' => 'heroicon-o-truck'],
                        ['label' => 'Safe-T Claims', 'class' => SafetClaimResource::class, 'icon' => 'heroicon-o-shield-check'],
                    ],
                ],
                [
                    'title' => 'Quality & repair',
                    'description' => 'Existing inspection and service modules',
                    'links' => [
                        ['label' => 'QC Inspections', 'class' => QcInspectionResource::class, 'icon' => 'heroicon-o-clipboard-document-check'],
                        ['label' => 'Internal Repairs', 'class' => InternalRepairResource::class, 'icon' => 'heroicon-o-wrench-screwdriver'],
                        ['label' => 'Warranty Repairs', 'class' => WarrantyRepairResource::class, 'icon' => 'heroicon-o-cog-6-tooth'],
                        ['label' => 'Repair Management', 'class' => RepairManagement::class, 'icon' => 'heroicon-o-wrench-screwdriver'],
                        ['label' => 'Complaints', 'class' => ComplaintResource::class, 'icon' => 'heroicon-o-chat-bubble-left-right'],
                    ],
                ],
            ],
        ];
    }
}
