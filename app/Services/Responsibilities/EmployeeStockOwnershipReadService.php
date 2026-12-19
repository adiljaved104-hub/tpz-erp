<?php

namespace App\Services\Responsibilities;

use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Models\Employee;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationTransitionLine;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use Illuminate\Support\Facades\DB;

/** Custody warnings only. Deactivation, ownership, and action permissions stay independent. */
class EmployeeStockOwnershipReadService
{
    public function allows(User $actor): bool
    {
        return $actor->employee?->role === EmployeeRole::Owner
            && $actor->employee?->user_id === $actor->id
            && app(InventoryAuthorization::class)->allows($actor, InventoryPermission::View)
            && app(InventoryAuthorization::class)->allows($actor, InventoryPermission::ViewAllocations);
    }

    public function summary(Employee $employee, User $actor): ?array
    {
        if (! $this->allows($actor)) {
            return null;
        }
        $accounts = InventoryAllocationAccount::query()->where('employee_id', $employee->id)->where('type', 'employee')->select('id');
        $row = DB::table('inventory_allocation_balances')->whereIn('account_id', clone $accounts)
            ->where(fn ($q) => $q->where('allocated_quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))
            ->selectRaw('COALESCE(SUM(allocated_quantity), 0) AS allocated, COALESCE(SUM(reserved_quantity), 0) AS reserved, COUNT(DISTINCT product_inventory_id) AS stock_rows')->first();
        $held = (int) InventoryAllocationTransitionLine::query()->whereIn('account_id', $accounts)->where('remaining_quantity', '>', 0)->sum('remaining_quantity');

        return ['allocated' => (int) $row->allocated, 'reserved' => (int) $row->reserved, 'stock_rows' => (int) $row->stock_rows, 'held' => $held];
    }

    public function inactiveHolders(User $actor): array
    {
        if (! $this->allows($actor)) {
            return [];
        }
        $accounts = InventoryAllocationAccount::query()->where('type', 'employee')->select('employee_id')
            ->where(fn ($q) => $q->whereHas('balances', fn ($q) => $q->where('allocated_quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))
                ->orWhereIn('id', InventoryAllocationTransitionLine::query()->select('account_id')->where('remaining_quantity', '>', 0)));

        return Employee::query()->where('status', false)->whereIn('id', $accounts)->orderBy('name')->get(['id', 'name', 'employee_id'])
            ->map(fn (Employee $employee): array => ['employee_id' => $employee->id, 'name' => $employee->name, ...$this->summary($employee, $actor)])->all();
    }

    public function deactivationWarning(Employee $employee, User $actor): string
    {
        $summary = $this->summary($employee, $actor);
        $prefix = $summary && ($summary['allocated'] > 0 || $summary['reserved'] > 0 || $summary['held'] > 0)
            ? "Outstanding custody: {$summary['allocated']} allocated, {$summary['reserved']} reserved, {$summary['held']} held units across {$summary['stock_rows']} stock rows. " : '';

        return $prefix.'Deactivation revokes employee access and API tokens. When an authorized Owner confirms, eligible stock follows its unique current responsible employee across warehouses. Reservations, restricted stock, ambiguous successors and missing scope remain recorded as Owner exceptions. Physical quantities and history stay unchanged. Review remaining exceptions in Responsibility Assignments → Review stock handover.';
    }
}
