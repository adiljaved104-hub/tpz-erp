<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Widgets\OrderStats;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListOrders extends ListRecords
{
    public function removeTableFilters(): void
    {
        parent::removeTableFilters();
        $this->resetTableSearch();
        $this->sortTable(null);
    }

    public function resetTableFiltersForm(): void
    {
        parent::resetTableFiltersForm();
        $this->resetTableSearch();
        $this->sortTable(null);
    }

    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New Order')];
    }

    protected function getHeaderWidgets(): array
    {
        return [OrderStats::class];
    }
}
