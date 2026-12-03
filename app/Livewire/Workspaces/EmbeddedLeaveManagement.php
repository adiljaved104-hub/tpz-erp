<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Hr\LeaveManagement;
use App\Livewire\Workspaces\Concerns\AuthorizesEmbeddedHrPage;
use Livewire\Attributes\Url;

class EmbeddedLeaveManagement extends LeaveManagement
{
    use AuthorizesEmbeddedHrPage;

    #[Url(as: 'leave_status')]
    public string $statusFilter = '';

    #[Url(as: 'leave_employee')]
    public ?int $employeeFilter = null;
}
