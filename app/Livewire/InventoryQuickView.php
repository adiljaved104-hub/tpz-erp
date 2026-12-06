<?php

namespace App\Livewire;

use App\Enums\InventoryPermission;
use App\Models\ProductInventory;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use App\Services\Inventory\InventoryAllocationBreakdownReadService;
use App\Services\Products\OperationalProductDisplay;
use Livewire\Attributes\Locked;
use Livewire\Component;

class InventoryQuickView extends Component
{
    #[Locked]
    public int $inventoryId;

    public function render()
    {
        $user = auth()->user();
        $auth = app(InventoryAuthorization::class);
        abort_unless($user && $auth->allows($user, InventoryPermission::View)
            && $auth->allows($user, InventoryPermission::ViewLocationBalances), 403);
        $row = app(EmployeeOwnedInventoryReadService::class)->locationInventories($user)
            ->with(OperationalProductDisplay::eagerLoads())->findOrFail($this->inventoryId);
        $breakdown = app(InventoryAllocationBreakdownReadService::class)->forInventory($user, $row);
        // Physical-only auxiliary buckets are visible only for an authorized physical projection.
        $buckets = null;
        if ($row->authorized_stock_visible === null || (bool) $row->authorized_stock_visible) {
            $buckets = ProductInventory::query()->whereKey($row->id)
                ->first(['damaged_quantity', 'qc_pending_quantity']);
        }

        return view('livewire.inventory-quick-view', compact('row', 'breakdown', 'buckets'));
    }
}
