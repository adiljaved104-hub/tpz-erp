<?php

namespace App\Services\Dashboard;

use App\Enums\InventoryPermission;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Inventory\InventoryAllocationBreakdownReadService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Allocation is a subdivision of physical stock, never an additional KPI total. */
class EmployeeStockHoldingsReadService
{
    public function allowed(User $user): bool
    {
        $auth = app(InventoryAuthorization::class);

        return $auth->allows($user, InventoryPermission::View)
            && $auth->allows($user, InventoryPermission::ViewLocationBalances);
    }

    public function balances(User $user): Builder
    {
        return app(InventoryAllocationBreakdownReadService::class)->visibleBalances($user)
            ->whereHas('inventory.warehouse', fn (Builder $q) => $q->where('code', 'MAIN'))
            ->whereHas('account', fn (Builder $q) => $q->where('type', 'employee')->where('is_system', false)->whereNotNull('employee_id'));
    }

    /** One grouped query regardless of the number of employee cards. */
    public function cards(User $user): Collection
    {
        if (! $this->allowed($user)) {
            return collect();
        }

        return $this->balances($user)
            ->join('inventory_allocation_accounts as holder_account', 'holder_account.id', '=', 'inventory_allocation_balances.account_id')
            ->join('employees as holder_employee', 'holder_employee.id', '=', 'holder_account.employee_id')
            ->selectRaw('holder_employee.id AS employee_id, holder_employee.name, SUM(allocated_quantity) AS allocated, SUM(reserved_quantity) AS reserved')
            ->groupBy('holder_employee.id', 'holder_employee.name')->orderBy('holder_employee.name')->get()
            ->map(fn ($row): array => [
                'employee_id' => (int) $row->employee_id, 'name' => $row->name,
                'initials' => collect(explode(' ', trim($row->name)))->filter()->take(2)->map(fn ($s) => mb_substr($s, 0, 1))->implode(''),
                'allocated' => (int) $row->allocated, 'reserved' => (int) $row->reserved,
                'available' => (int) $row->allocated - (int) $row->reserved,
            ]);
    }
}
