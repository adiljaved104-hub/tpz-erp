<?php

namespace App\Support;

use App\Filament\Pages\Hr\Attendance;
use App\Filament\Pages\Hr\LeaveManagement;
use App\Livewire\Workspaces\EmbeddedAttendance;
use App\Livewire\Workspaces\EmbeddedLeaveManagement;

final class WorkspacePagePanels
{
    /** Explicit, audited adapters only; never accept a component class from the browser. */
    public static function componentFor(string $page): ?string
    {
        return match ($page) {
            Attendance::class => EmbeddedAttendance::class,
            LeaveManagement::class => EmbeddedLeaveManagement::class,
            default => null,
        };
    }
}
