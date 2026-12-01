<?php

namespace App\Services\Authorization;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeeRole;
use App\Enums\QcPermission;
use App\Models\QcInspection;
use App\Models\User;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class QcAuthorization
{
    public function __construct(
        private readonly EmployeePermissionOverrideResolver $overrides,
        private readonly TechnicianPermissionPolicy $technicianPolicy,
    ) {}

    public function roleDefault(User $user, QcPermission $permission): bool
    {
        // An explicit Owner-configured mobile presentation preference, never a role default.
        if ($permission === QcPermission::FocusedWorkspace) {
            return false;
        }

        return match ($user->employee?->role) {
            EmployeeRole::Owner, EmployeeRole::Admin => true,
            EmployeeRole::Technician => $this->technicianPolicy->allowsPermissionKey($permission->value),
            default => false,
        };
    }

    public function allows(User $user, QcPermission $permission, ?QcInspection $inspection = null): bool
    {
        if ($user->employee?->status !== true) {
            return false;
        }
        $default = $this->roleDefault($user, $permission);
        $allowed = $user->employee->role === EmployeeRole::Owner ? $default : ($this->overrides->decision($user, $permission->value) ?? $default);
        if (! $allowed || ($permission !== QcPermission::View && ! $this->allows($user, QcPermission::View))) {
            return false;
        }

        if ($inspection === null) {
            return true;
        }
        $recordAllowed = $this->usesResponsibility($user) || $inspection->technician_user_id === $user->id || $this->allows($user, QcPermission::ViewAll);

        return $recordAllowed && $this->scopeQuery(QcInspection::query()->whereKey($inspection->id), $user)->exists();
    }

    public function scopeQuery(Builder $query, User $user): Builder
    {
        if ($user->employee?->role === EmployeeRole::Technician || ! app(OrderResponsibilityScopeService::class)->requiresOperationalScope($user)) {
            // Independently assigned QC work is not sales/inventory responsibility.
            return $query;
        }

        $query->whereExists(function (QueryBuilder $device) use ($user): void {
            $device->selectRaw('1')->from('qc_devices as b3_qc_device')
                ->leftJoin('orders as b3_qc_order', 'b3_qc_order.id', '=', 'qc_inspections.order_id')
                ->whereColumn('b3_qc_device.id', 'qc_inspections.device_id');
            $device->where(function (QueryBuilder $contexts) use ($user): void {
                $contexts->where(function (QueryBuilder $recorded) use ($user): void {
                    $recorded->whereNotNull('qc_inspections.recorded_stock_intake_id')->whereNull('qc_inspections.order_id');
                    app(OrderResponsibilityScopeService::class)->applyOperationalContext($recorded, $user, 'b3_qc_device.product_id', 'qc_inspections.warehouse_id', null, physical: true);
                })->orWhere(function (QueryBuilder $ordinary) use ($user): void {
                    $ordinary->where(fn (QueryBuilder $kind) => $kind->whereNull('qc_inspections.recorded_stock_intake_id')->orWhereNotNull('qc_inspections.order_id'));
                    app(OrderResponsibilityScopeService::class)->applyOperationalContext($ordinary, $user, 'b3_qc_device.product_id', 'qc_inspections.warehouse_id', 'b3_qc_order.marketplace_platform_id');
                });
            });
        });

        return $query;
    }

    public function usesResponsibility(User $user): bool
    {
        return $user->employee?->role !== EmployeeRole::Technician
            && app(OrderResponsibilityScopeService::class)->requiresOperationalScope($user);
    }

    public function products(Builder $query, User $user): Builder
    {
        if ($user->employee?->role !== EmployeeRole::Technician) {
            app(ResponsibilityProductScopeService::class)->apply($query->getQuery(), 'products.id', $user);
        }

        return $query;
    }

    public function recordedIntakes(Builder $query, User $user): Builder
    {
        if ($user->employee?->role !== EmployeeRole::Technician) {
            app(OrderResponsibilityScopeService::class)->applyOperationalContext($query->getQuery(), $user, 'qc_recorded_stock_intakes.product_id', 'qc_recorded_stock_intakes.warehouse_id', null, physical: true);
        }

        return $query;
    }

    public function authorize(User $user, QcPermission $permission, ?QcInspection $inspection = null): void
    {
        throw_unless($this->allows($user, $permission, $inspection), AuthorizationException::class);
    }
}
