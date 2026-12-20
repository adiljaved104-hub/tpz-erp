<?php

namespace App\Services\Portal;

use App\Enums\EmployeeRole;
use App\Models\User;

final class PortalAccess
{
    public function portalFor(?User $user): string
    {
        return in_array($user?->employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin, EmployeeRole::Manager], true) ? 'management' : 'employee';
    }

    public function allows(User $user, string $portal): bool
    {
        return $this->portalFor($user) === $portal;
    }
}
