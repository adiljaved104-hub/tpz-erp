<?php

namespace App\Livewire\Workspaces\Records;

use App\Filament\Resources\Complaints\Pages\CreateComplaint;
use App\Livewire\Workspaces\Concerns\AuthorizesWorkspaceRecordPage;

class EmbeddedCreateComplaint extends CreateComplaint
{
    use AuthorizesWorkspaceRecordPage;
}
