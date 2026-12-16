<?php

namespace App\Services\Authorization;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeeRole;
use App\Enums\QcPermission;
use App\Models\QcInspection;
use App\Models\User;
use App\Services\Orders\OrderResponsibilityScopeService;
use Illuminate\Auth\Access\AuthorizationException;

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

        if ($inspection === null || $inspection->technician_user_id === $user->id || $this->allows($user, QcPermission::ViewAll)) {
            return true;
        }

        return in_array($permission, [QcPermission::View, QcPermission::PrintCertificate, QcPermission::PrintLabel, QcPermission::ViewCustomerEvidence, QcPermission::ViewReturnEvidence], true)
            && app(OrderResponsibilityScopeService::class)->applyQcResponsibility(QcInspection::query()->whereKey($inspection->id), $user)->exists();
    }

    public function authorize(User $user, QcPermission $permission, ?QcInspection $inspection = null): void
    {
        throw_unless($this->allows($user, $permission, $inspection), AuthorizationException::class);
    }
}
