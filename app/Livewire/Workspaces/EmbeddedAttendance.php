<?php

namespace App\Livewire\Workspaces;

use App\Filament\Pages\Hr\Attendance;
use App\Livewire\Workspaces\Concerns\AuthorizesEmbeddedHrPage;
use Livewire\Attributes\Url;

class EmbeddedAttendance extends Attendance
{
    use AuthorizesEmbeddedHrPage;

    #[Url(as: 'attendance_period')]
    public string $period = 'this_month';

    #[Url(as: 'attendance_from')]
    public string $fromDate = '';

    #[Url(as: 'attendance_until')]
    public string $toDate = '';

    #[Url(as: 'attendance_employee')]
    public ?int $employeeId = null;

    #[Url(as: 'attendance_team')]
    public ?int $teamId = null;

    #[Url(as: 'attendance_search')]
    public string $employeeSearch = '';

    #[Url(as: 'attendance_status')]
    public string $statusFilter = '';

    #[Url(as: 'attendance_date')]
    public string $dateFilter = '';
}
