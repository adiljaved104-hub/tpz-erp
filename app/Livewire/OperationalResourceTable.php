<?php

namespace App\Livewire;

use App\Enums\InvoicePermission;
use App\Services\Authorization\InvoiceAuthorization;
use App\Services\Products\OperationalProductDisplay;
use App\Services\UserTimezoneResolver;
use App\Support\WorkspaceCsvDownload;
use App\Support\WorkspaceModules;
use App\Support\WorkspaceRecordPages;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\ViewAction;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Explicitly audited resource adapters; mutations use shared domain-backed actions only. */
class OperationalResourceTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions {
        unmountAction as private unmountWorkspaceAction;
    }
    use InteractsWithSchemas;
    use InteractsWithTable;

    public static function moduleForResource(string $resource): ?string
    {
        return WorkspaceModules::moduleForResource($resource);
    }

    #[Locked]
    public string $module;

    #[Locked]
    public int $createdRecordId = 0;

    #[Locked]
    public array $dashboardDateRange = [];

    public function mount(string $module): void
    {
        $this->module = $module;
        $this->resource();
        $dates = request()->only(['from', 'to']);
        if (validator($dates, ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']])->passes()) {
            $this->dashboardDateRange = $dates;
        }
        $filters = request()->query('filters');
        if (is_array($filters)) {
            $this->tableFilters = $filters;
        }
    }

    private function resource(): string
    {
        $resource = WorkspaceModules::resourceFor($this->module);
        $workspace = WorkspaceModules::workspaceFor($this->module);
        abort_unless($resource !== null && $workspace !== null, 404);
        abort_unless($workspace::canAccess() && $resource::canViewAny(), 403);

        return $resource;
    }

    public function exportInvoicePage(): StreamedResponse
    {
        $resource = $this->resource();
        $authorization = app(InvoiceAuthorization::class);
        abort_unless($this->module === 'tax-invoices' && $authorization->allows(auth()->user(), InvoicePermission::Export), 403);
        $records = $this->getTableRecords();
        $records = $records instanceof Paginator ? collect($records->items()) : collect($records);
        $rows = $records->filter(fn ($record) => $resource::canView($record) && $authorization->allows(auth()->user(), InvoicePermission::Export, $record))
            ->map(fn ($record) => [$record->invoice_number, $record->order_reference, $record->customer_name, $record->invoice_date?->toDateString(), $record->grand_total, $record->payment_status, $record->status])->all();

        return WorkspaceCsvDownload::make('tax-invoices-current-page.csv', ['Invoice', 'Order', 'Customer', 'Date', 'Total (AED)', 'Payment', 'Status'], $rows);
    }

    public function table(Table $table): Table
    {
        $resource = $this->resource();
        $table = $resource::table($table);
        // Invoice table actions already delegate to the authorized invoice
        // services (payment disclosure, customer amendment, void, PDF). Reuse
        // them unchanged; do not introduce an alternative invoice workflow.
        $canonicalInvoiceActions = $this->module === 'tax-invoices'
            ? array_values(array_filter($table->getFlatRecordActions(), fn (Action $action): bool => $action->getName() !== 'view')) : [];
        $columns = [];
        foreach ($table->getColumns() as $column) {
            // Editable resource columns may depend on their original page's
            // handlers. Process through that page in a popup, not a second engine.
            // These audited resources use domain-authorized callbacks for
            // assignment/details. Keep them; their Process pages do not replace
            // every inline operation. Other editable columns remain read-only.
            if (($column instanceof TextInputColumn || $column instanceof SelectColumn)
                && ! in_array($this->module, ['safet-claims', 'internal-repairs', 'warranty-repairs', 'complaints'], true)) {
                $column = TextColumn::make($column->getName())->label($column->getLabel())->wrap();
            }
            if ($column instanceof TextColumn && $column->getName() === 'product.name') {
                $column->limit(null)->wrap()->formatStateUsing(fn (Model $record) => new HtmlString(
                    view('components.products.operational-display', ['product' => $record->product])->render(),
                ));
            }
            if ($column instanceof TextColumn && $column->getName() === 'product_snapshot.title') {
                $column->wrap()->formatStateUsing(fn (Model $record) => new HtmlString(
                    view('components.products.operational-snapshot', [
                        'snapshot' => $record->product_snapshot ?? [],
                        'originalTitle' => $record->product_snapshot['title'] ?? 'Product',
                    ])->render(),
                ));
            }
            if ($column instanceof TextColumn && $column->getName() === 'displayItems.product_name_snapshot') {
                $column->limit(null)->state(fn () => 'workspace-products')->formatStateUsing(fn (Model $record) => new HtmlString(
                    view('components.products.operational-return-items', ['items' => $record->displayItems])->render(),
                ));
            }
            if (! $column->isToggleable()) {
                $column->toggleable();
            }
            if (($this->module === 'customer-returns' && in_array($column->getName(), [
                'refund.return_type', 'refund.refund_date', 'refund.refund_amount', 'claim_recovery', 'net_refund_exposure',
            ], true)) || ($this->module === 'qc-inspections' && in_array($column->getName(), ['version', 'grade', 'completed_at'], true))) {
                $column->toggleable(isToggledHiddenByDefault: true);
            }
            if ($this->module === 'tax-invoices' && $column instanceof TextColumn) {
                if (in_array($column->getName(), ['created_at', 'createdBy.name'], true)) {
                    $column->toggleable(isToggledHiddenByDefault: true);
                }
                if (in_array($column->getName(), ['customer_name', 'order_reference'], true)) {
                    $column->wrap();
                }
            }
            if ($this->module === 'customer-returns') {
                if (in_array($column->getName(), ['displayItems.sku_snapshot', 'claims.status', 'received_at', 'identity_review_needed', 'qc_exception_needed', 'refund.warrantyRepair.reference'], true)) {
                    $column->toggleable(isToggledHiddenByDefault: true);
                }
                if ($column instanceof TextColumn && in_array($column->getName(), ['reference', 'order.reference'], true)) {
                    $column->wrap(false);
                }
                if ($column instanceof TextColumn && $column->getName() === 'platform.name') {
                    $column->wrap()->limit(24)->tooltip(fn ($record) => $record->platform?->name);
                }
            }
            $columns[] = $column;
        }
        $table->columns($columns);

        // Preserve existing search/queue/date/technician filters and financial
        // column gating. Do not inherit generic Eloquent mutation actions.
        return $table
            ->query(function () {
                $query = ($this->resource())::getEloquentQuery();
                if ($this->dashboardDateRange !== []) {
                    $timezone = app(UserTimezoneResolver::class)->resolve(auth()->user());
                    $query->where($query->getModel()->qualifyColumn('created_at'), '>=', CarbonImmutable::parse($this->dashboardDateRange['from'], $timezone)->startOfDay()->utc())
                        ->where($query->getModel()->qualifyColumn('created_at'), '<', CarbonImmutable::parse($this->dashboardDateRange['to'], $timezone)->startOfDay()->addDay()->utc());
                }
                if ($this->createdRecordId > 0) {
                    $key = $query->getModel()->getQualifiedKeyName();
                    $query->orderByRaw('CASE WHEN '.$key.' = ? THEN 0 ELSE 1 END', [$this->createdRecordId]);
                }
                if (method_exists($query->getModel(), 'product')) {
                    $query->with(OperationalProductDisplay::eagerLoads());
                }

                return $this->module === 'purchase-receipts'
                    ? $query->with(['purchase.supplier', 'warehouse:id,name,code', 'receivedBy:id,name'])
                    : $query;
            })
            ->queryStringIdentifier($this->module)
            ->recordUrl(null)
            ->recordClasses(fn (Model $record): string => $this->createdRecordId === (int) $record->getKey() ? 'tpz-created-record' : '')
            ->recordAction(in_array($this->module, ['tax-invoices', 'customer-returns', 'qc-inspections'], true) ? 'workspace_process' : 'view')
            ->recordActions([
                ViewAction::make()->label('Quick View')->modalWidth('6xl')->visible(! in_array($this->module, ['expenses', 'tax-invoices', 'customer-returns', 'qc-inspections'], true))
                    // Infolists read the scoped record directly. Never serialize its
                    // raw attributes into browser-editable action form state.
                    ->fillForm(fn (): array => [])
                    ->authorize(fn (Model $record): bool => ($this->resource())::canView($record))
                    ->schema(fn (Schema $schema): Schema => ($this->resource())::infolist($schema)),
                ActionGroup::make([
                    ...$canonicalInvoiceActions,
                    ...WorkspaceModules::recordActions($this->module),
                    ...$this->recordPageActions(),
                    Action::make('openOperationalRecord')->label('Open to Process')->icon('heroicon-o-arrow-top-right-on-square')
                        ->visible(! in_array($this->module, ['expenses', 'tax-invoices', 'customer-returns', 'qc-inspections'], true))
                        ->authorize(fn (Model $record): bool => ($this->resource())::canView($record))
                        ->url(fn (Model $record): string => ($this->resource())::getUrl(isset(($this->resource())::getPages()['view']) ? 'view' : 'index', ['record' => $record])),
                ])->label('Actions')->button(),
            ])
            // Printing certified QC labels is an existing permission-checked
            // operation, not a generic bulk mutation. Preserve its safeguards.
            ->toolbarActions(in_array($this->module, ['qc-inspections', 'tax-invoices'], true) ? $table->getToolbarActions() : [])
            ->headerActions(in_array($this->module, ['customer-returns', 'qc-inspections'], true) ? [] : [...WorkspaceModules::headerActions($this->module), ...$this->createPageActions()])
            ->defaultSort($this->module === 'customer-returns' ? fn (Builder $query) => $query->orderByDesc('reported_at')->orderByDesc('id') : ($table->getDefaultSortColumn() ?? 'created_at'), $table->getDefaultSortDirection() ?? 'desc')
            ->filtersLayout(in_array($this->module, ['customer-returns', 'qc-inspections'], true) ? FiltersLayout::AboveContentCollapsible : FiltersLayout::AboveContent)
            ->paginationPageOptions([10, 25, 50])
            ->persistSearchInSession()
            ->persistFiltersInSession()
            ->persistColumnsInSession();
    }

    private function pageAction(string $operation): Action
    {
        return Action::make('workspace_'.$operation)
            ->formWrapper(fn (): bool => ! ($this->module === 'stock-transfers' && $operation === 'process'))
            ->label(match ($operation) {
                'create' => 'Create', 'edit' => 'Edit', 'receive' => 'Receive Stock', default => $this->module === 'tax-invoices' ? 'Details & Actions' : 'Process'
            })
            ->slideOver(in_array($this->module, ['customer-returns', 'marketplace-removals', 'qc-inspections'], true) || ($this->module === 'tax-invoices' && $operation === 'process'))
            ->modalHeading(fn () => match ($this->module) {
                'customer-returns' => 'Return Details','qc-inspections' => 'QC Inspection',default => ucfirst($operation)
            })
            ->modalWidth('6xl')->extraModalWindowAttributes(['class' => 'tpz-operational-form-dialog'])
            ->modalSubmitAction(false)
            ->modalCancelAction(fn (Action $action): Action|bool => $operation === 'process'
                ? $action->label('Back to Workspace') : false)
            ->visible(fn (?Model $record): bool => $this->pageAllowed($operation, $record))
            ->authorize(fn (?Model $record): bool => $this->pageAllowed($operation, $record))
            ->modalContent(function (?Model $record) use ($operation): View {
                abort_unless($this->pageAllowed($operation, $record), 403);

                return view('filament.pages.partials.workspace-record-page', [
                    'component' => WorkspaceRecordPages::componentFor($this->module, $operation),
                    'parameters' => $record ? ['record' => $record->getKey()] : [],
                ]);
            });
    }

    /** Queue shortcuts use the Resource's canonical filters, not new status logic. */
    public function workspaceQueues(): array
    {
        return match ($this->module) {
            'customer-returns' => [
                'all' => ['Customer Returns / History', null, null],
                'receiving' => ['Pending Receiving', 'operational_stage', 'company_pending'],
                'marketplace' => ['Marketplace Returns', 'operational_stage', 'marketplace'],
                'disposition' => ['Needs Disposition', 'operational_stage', 'needs_disposition'],
                'removals' => ['Awaiting Removal', 'operational_stage', 'awaiting_removal'],
                'transit' => ['In Transit', 'operational_stage', 'in_transit'],
                'qc' => ['QC Pending', 'operational_stage', 'awaiting_qc'],
                'review' => ['QC Exceptions', 'operational_stage', 'qc_exception'],
                'completed' => ['Completed', 'operational_stage', 'completed'],
            ],
            'qc-inspections' => [
                'all' => ['All / History', null, null],
                'pending' => ['Pending QC', 'status', 'pending'],
                'mine' => ['Assigned to Me', 'technician_user_id', (string) auth()->id()],
                'progress' => ['In Progress', 'status', 'in_progress'],
                'rework' => ['Failed · Rework Required', 'status', 'rework_required'],
                'completed' => ['Passed · Completed', 'status', 'completed'],
            ],
            default => [],
        };
    }

    public function selectWorkspaceQueue(string $queue): void
    {
        $this->resource();
        $definition = $this->workspaceQueues()[$queue] ?? abort(422);
        $filters = $this->tableFilters ?? [];
        foreach ($this->module === 'qc-inspections' ? ['status', 'technician_user_id'] : ['status', 'operational_stage'] as $name) {
            $filters[$name]['value'] = null;
        }
        if ($definition[1] !== null) {
            $filters[$definition[1]]['value'] = $definition[2];
        }
        $this->tableDeferredFilters = $filters;
        $this->applyTableFilters();
    }

    private function pageAllowed(string $operation, ?Model $record): bool
    {
        $resource = $this->resource();
        if (WorkspaceRecordPages::componentFor($this->module, $operation) === null) {
            return false;
        }
        if ($operation === 'create') {
            return $resource::canCreate();
        }
        if (! $record || ! $resource::getEloquentQuery()->whereKey($record->getKey())->exists() || ! $resource::canView($record)) {
            return false;
        }

        return match ($operation) {
            'edit' => $resource::canEdit($record),
            'receive' => auth()->user()->can('receive', $record) && $record->status->isOpenForReceiving(),
            'process' => true,
            default => false,
        };
    }

    private function recordPageActions(): array
    {
        return collect(['edit', 'receive', 'process'])
            ->filter(fn (string $operation): bool => WorkspaceRecordPages::componentFor($this->module, $operation) !== null)
            ->map(fn (string $operation): Action => $this->pageAction($operation))->all();
    }

    private function createPageActions(): array
    {
        return WorkspaceRecordPages::componentFor($this->module, 'create') !== null
            ? [$this->pageAction('create')] : [];
    }

    #[On('workspace-record-page-finished')]
    public function recordPageFinished(): void
    {
        $this->resource();
        $this->unmountAction();
        $this->dispatch('workspace-records-updated');
    }

    #[On('workspace-records-updated')]
    public function refreshWorkspaceTable(): void
    {
        // A parent create dialog is a separate Livewire island. Re-query this
        // existing scoped table, retaining search/filter/page/column state.
        $this->resource();
    }

    public function unmountAction(bool|string|null $cancelParentActions = null): void
    {
        $this->resource();
        $this->unmountWorkspaceAction($cancelParentActions);
        // Process pages can complete an action without redirecting. Refresh
        // parent counters on close without clearing this table's saved state.
        $this->dispatch('workspace-records-updated');
    }

    public function getTableSearchSessionKey(): string
    {
        return $this->stateKey('search');
    }

    public function getTableFiltersSessionKey(): string
    {
        return $this->stateKey('filters');
    }

    public function getTableColumnsSessionKey(): string
    {
        return $this->stateKey('columns');
    }

    private function stateKey(string $kind): string
    {
        return 'tables.'.hash('sha256', static::class.'|'.$this->module.'|'.auth()->id()).'_'.$kind;
    }

    public function render(): View
    {
        $this->resource();

        $invoiceMetrics = null;
        if ($this->module === 'tax-invoices') {
            // Use the very same filtered, searched and authorized invoice query
            // as the table. No separate finance scope or accounting calculation.
            $invoiceQuery = $this->getFilteredTableQuery();
            $invoiceMetrics = (clone $invoiceQuery)->reorder()->toBase()->select([])->selectRaw(
                "COUNT(*) AS total, SUM(CASE WHEN status = 'issued' THEN 1 ELSE 0 END) AS issued, SUM(CASE WHEN status = 'issued' THEN grand_total ELSE 0 END) AS value"
            )->first();
            // Payment status is an immutable event projection, not a column or
            // an accounting balance. Reuse the canonical filter relationship.
            $invoiceMetrics->paid = (clone $invoiceQuery)->whereHas('latestPaymentEvent', fn ($query) => $query->where('status', 'paid'))->count();
            $invoiceMetrics->unpaid = (clone $invoiceQuery)->whereHas('latestPaymentEvent', fn ($query) => $query->where('status', 'unpaid'))->count();
        }

        return view('livewire.operational-resource-table', compact('invoiceMetrics'));
    }
}
