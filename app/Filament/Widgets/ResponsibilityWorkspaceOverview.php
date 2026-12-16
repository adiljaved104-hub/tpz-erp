<?php

namespace App\Filament\Widgets;

use App\Enums\InventoryPermission;
use App\Enums\ResponsibilityAssignmentStatus;
use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Responsibilities\EmployeeStockOwnershipReadService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use App\Services\Responsibilities\ResponsibilityReadService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class ResponsibilityWorkspaceOverview extends StatsOverviewWidget
{
    protected string $view = 'filament.widgets.responsibility-workspace-overview';

    protected int|string|array $columnSpan = 'full';

    public function overviewStats(): array
    {
        return $this->getCachedStats();
    }

    public function inactiveStockHolders(): array
    {
        return auth()->user() instanceof User ? app(EmployeeStockOwnershipReadService::class)->inactiveHolders(auth()->user()) : [];
    }

    protected function getColumns(): int|array
    {
        return ['sm' => 2, 'lg' => 3, 'xl' => 6];
    }

    protected function getStats(): array
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return [];
        }
        $base = app(ResponsibilityReadService::class)->assignmentsFor($user)->withoutEagerLoads()->reorder();
        $active = (clone $base)->active()->where('effective_at', '<=', now());
        $employees = (clone $active)->select('employee_id')->distinct()->pluck('employee_id');
        $platforms = DB::table('responsibility_assignment_platforms')->whereIn('assignment_id', (clone $active)->select('responsibility_assignments.id'))->distinct()->count('marketplace_platform_id');
        $quantity = null;
        if (app(InventoryAuthorization::class)->allows($user, InventoryPermission::View)
            && app(InventoryAuthorization::class)->allows($user, InventoryPermission::ViewLocationBalances)) {
            $inventory = DB::table('product_inventories as overview_pi');
            app(ResponsibilityProductScopeService::class)->applyInventories($inventory, 'overview_pi', $user);
            app(ResponsibilityProductScopeService::class)->applyInventoriesForEmployees($inventory, 'overview_pi', $employees->all());
            // One inventory row per physical location, even when many assignments overlap.
            $quantity = (int) $inventory->sum('overview_pi.available_quantity');
        }

        return [
            Stat::make('Total Assignments', (clone $base)->count())->icon('heroicon-o-user-group')->color('primary'),
            Stat::make('Active', (clone $active)->count())->icon('heroicon-o-check-circle')->color('success'),
            Stat::make('Inactive', (clone $base)->where('status', ResponsibilityAssignmentStatus::Inactive->value)->count())->icon('heroicon-o-pause-circle')->color('warning'),
            Stat::make('Employees', $employees->count())->icon('heroicon-o-users')->color('primary'),
            Stat::make('Platforms', $platforms)->icon('heroicon-o-building-storefront')->color('primary'),
            Stat::make('Stock Under Scope', $quantity ?? 'Restricted')->description('Available ledger; each location counted once')->icon('heroicon-o-cube')->color('primary'),
        ];
    }
}
