<?php

namespace App\Livewire;

use App\Filament\Pages\Inventory\StockAdjustments;

/** Presentation adapter; the existing guarded grid remains the only writer. */
class DashboardStockAdjustments extends StockAdjustments
{
    public function saveAll(): void
    {
        $before = array_filter($this->savedRows, fn ($status) => $status === 'Saved');
        parent::saveAll();
        if ($before !== array_filter($this->savedRows, fn ($status) => $status === 'Saved')) {
            $this->dispatch('workspace-records-updated');
        }
    }
}
