<?php

namespace App\Livewire;

use App\Support\WorkspaceModules;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\ViewAction;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Explicitly audited resource adapters; mutations use shared domain-backed actions only. */
class OperationalResourceTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public static function moduleForResource(string $resource): ?string
    {
        return WorkspaceModules::moduleForResource($resource);
    }

    #[Locked]
    public string $module;

    public function mount(string $module): void
    {
        $this->module = $module;
        $this->resource();
    }

    private function resource(): string
    {
        $resource = WorkspaceModules::resourceFor($this->module);
        $workspace = WorkspaceModules::workspaceFor($this->module);
        abort_unless($resource !== null && $workspace !== null, 404);
        abort_unless($workspace::canAccess() && $resource::canViewAny(), 403);

        return $resource;
    }

    public function table(Table $table): Table
    {
        $resource = $this->resource();
        $table = $resource::table($table);
        foreach ($table->getColumns() as $column) {
            if (! $column->isToggleable()) {
                $column->toggleable();
            }
        }

        // Preserve existing search/queue/date/technician filters and financial
        // column gating. Do not inherit generic Eloquent mutation actions.
        return $table
            ->query(function () {
                $query = ($this->resource())::getEloquentQuery();

                return $this->module === 'purchase-receipts'
                    ? $query->with(['purchase.supplier', 'warehouse:id,name,code', 'receivedBy:id,name'])
                    : $query;
            })
            ->queryStringIdentifier($this->module)
            ->recordUrl(null)
            ->recordAction('view')
            ->recordActions([
                ViewAction::make()->label('Quick View')->modalWidth('6xl')
                    // Infolists read the scoped record directly. Never serialize its
                    // raw attributes into browser-editable action form state.
                    ->fillForm(fn (): array => [])
                    ->authorize(fn (Model $record): bool => ($this->resource())::canView($record))
                    ->schema(fn (Schema $schema): Schema => ($this->resource())::infolist($schema)),
                ...WorkspaceModules::recordActions($this->module),
                Action::make('openOperationalRecord')->label('Open to Process')->icon('heroicon-o-arrow-top-right-on-square')
                    ->authorize(fn (Model $record): bool => ($this->resource())::canView($record))
                    ->url(fn (Model $record): string => ($this->resource())::getUrl('view', ['record' => $record])),
            ])
            ->toolbarActions([])
            ->headerActions(WorkspaceModules::headerActions($this->module))
            ->defaultSort($table->getDefaultSortColumn() ?? 'created_at', $table->getDefaultSortDirection() ?? 'desc')
            ->filtersLayout(FiltersLayout::AboveContent)
            ->paginationPageOptions([10, 25, 50])
            ->persistSearchInSession()
            ->persistFiltersInSession()
            ->persistColumnsInSession();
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

        return view('livewire.operational-resource-table');
    }
}
