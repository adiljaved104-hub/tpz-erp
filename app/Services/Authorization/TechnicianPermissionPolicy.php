<?php

namespace App\Services\Authorization;

use App\Enums\EmployeeRole;
use App\Enums\QcPermission;
use App\Models\Employee;

/** Central hard allowlist for the isolated Technician role. */
final class TechnicianPermissionPolicy
{
    /** @return array<int, string> */
    public function allowedPermissionKeys(): array
    {
        return [
            QcPermission::View->value,
            QcPermission::Start->value,
            QcPermission::Update->value,
            QcPermission::Complete->value,
            QcPermission::PrintLabel->value,
            QcPermission::ViewCustomerEvidence->value,
            QcPermission::ViewDispatchQueue->value,
            QcPermission::ScanDispatch->value,
            QcPermission::ViewOrderAssignments->value,
            QcPermission::AssignOrderDevice->value,
            QcPermission::ShipDispatch->value,
            QcPermission::AssignMarketplaceTransferDevice->value,
            QcPermission::ViewMarketplaceTransferAssignments->value,
            QcPermission::ViewReturnEvidence->value,
            QcPermission::RecordReturnEvidence->value,
        ];
    }

    public function allowsPermissionKey(string $permissionKey): bool
    {
        return in_array($permissionKey, $this->allowedPermissionKeys(), true);
    }

    public function restricts(Employee $employee, string $permissionKey): bool
    {
        return $employee->role === EmployeeRole::Technician && ! $this->allowsPermissionKey($permissionKey);
    }
}
