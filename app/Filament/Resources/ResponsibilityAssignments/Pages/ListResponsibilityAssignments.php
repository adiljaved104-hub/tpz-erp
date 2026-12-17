<?php

namespace App\Filament\Resources\ResponsibilityAssignments\Pages;

use App\Enums\ResponsibilityAssignmentStatus;
use App\Filament\Resources\ResponsibilityAssignments\ResponsibilityAssignmentResource;
use App\Filament\Resources\ResponsibilityAssignments\ResponsibilityWorkspaceActions;
use App\Filament\Resources\WarehouseStockVisibilityGrants\WarehouseStockVisibilityGrantResource;
use App\Filament\Widgets\ResponsibilityWorkspaceOverview;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListResponsibilityAssignments extends ListRecords
{
    protected static string $resource = ResponsibilityAssignmentResource::class;

    public function getSubheading(): ?string
    {
        return 'Manage employee scope and stock handover. Confirmed changes transfer uniquely eligible stock; Owner exceptions retain restricted or ambiguous custody. Historical documents stay unchanged.';
    }

    protected function getHeaderWidgets(): array
    {
        return [ResponsibilityWorkspaceOverview::class];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New / Bulk Assignment')->icon('heroicon-o-plus'),
            ResponsibilityWorkspaceActions::reconcile(),
            Action::make('sharedWarehouseVisibility')
                ->label('Shared Warehouse Visibility')
                ->icon('heroicon-o-eye')
                ->url(WarehouseStockVisibilityGrantResource::getUrl('create'))
                ->visible(fn (): bool => WarehouseStockVisibilityGrantResource::canCreate()),
        ];
    }

    public function getTabs(): array
    {
        $baseQuery = ResponsibilityAssignmentResource::getEloquentQuery()
            ->withoutEagerLoads()
            ->reorder();

        $totalCount = (clone $baseQuery)->count();
        $activeCount = (clone $baseQuery)->active()->count();
        $inactiveCount = (clone $baseQuery)
            ->where('status', ResponsibilityAssignmentStatus::Inactive->value)
            ->count();

        return [
            'active' => Tab::make('Active')
                ->badge($activeCount)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->active()),
            'inactive' => Tab::make('Inactive')
                ->badge($inactiveCount)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ResponsibilityAssignmentStatus::Inactive->value)),
            'all' => Tab::make('All History')
                ->badge($totalCount),
        ];
    }
}
