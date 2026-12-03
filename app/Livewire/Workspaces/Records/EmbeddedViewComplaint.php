<?php

namespace App\Livewire\Workspaces\Records;

use App\Enums\ComplaintPermission;
use App\Filament\Resources\Complaints\Pages\ViewComplaint;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;
use App\Services\Authorization\ComplaintAuthorization;

class EmbeddedViewComplaint extends ViewComplaint
{
    use AuthorizesWorkspaceRecordPage;

    protected function getHeaderActions(): array
    {
        $actions = parent::getHeaderActions();
        foreach ($actions as $action) {
            if (in_array($action->getName(), ['inProgress', 'resolve', 'cancel', 'close'], true)) {
                $permission = $action->getName() === 'resolve'
                    ? ComplaintPermission::Resolve : ComplaintPermission::Update;
                $action->authorize(fn (): bool => app(ComplaintAuthorization::class)
                    ->allows(auth()->user(), $permission, $this->record));
            }
        }

        return $actions;
    }
}
