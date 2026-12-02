<?php

namespace App\Livewire;

use App\Filament\Actions\CustomerReturnOperationalActions;
use App\Filament\Pages\ReturnsQcWorkspace;
use App\Filament\Resources\CustomerReturns\CustomerReturnResource;
use App\Filament\Resources\QcInspections\QcInspectionResource;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\ViewAction;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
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

    private const RESOURCES = [
        'customer-returns' => CustomerReturnResource::class,
        'qc-inspections' => QcInspectionResource::class,
    ];

    #[Locked]
    public string $module;

    public function mount(string $module): void
    {
        $this->module = $module;
        $this->resource();
    }

    private function resource(): string
    {
        abort_unless(array_key_exists($this->module, self::RESOURCES), 404);
        $resource = self::RESOURCES[$this->module];
        abort_unless(ReturnsQcWorkspace::canAccess() && $resource::canViewAny(), 403);

        return $resource;
    }

    public function table(Table $table): Table
    {
        $resource = $this->resource();

        // Preserve existing search/queue/date/technician filters and financial
        // column gating. Do not inherit generic Eloquent mutation actions.
        return $resource::table($table)
            ->query(fn () => ($this->resource())::getEloquentQuery())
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
                ...($this->module === 'customer-returns'
                    ? CustomerReturnOperationalActions::make(fn (Action $action) => $action->getRecord()) : []),
                Action::make('openOperationalRecord')->label('Open to Process')->icon('heroicon-o-arrow-top-right-on-square')
                    ->authorize(fn (Model $record): bool => ($this->resource())::canView($record))
                    ->url(fn (Model $record): string => ($this->resource())::getUrl('view', ['record' => $record])),
            ])
            ->toolbarActions([])
            ->headerActions([])
            ->defaultSort('created_at', 'desc')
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
