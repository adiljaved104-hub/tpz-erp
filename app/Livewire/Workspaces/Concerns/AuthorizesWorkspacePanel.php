<?php

namespace App\Livewire\Workspaces\Concerns;

use App\Support\WorkspacePagePanels;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;

trait AuthorizesWorkspacePanel
{
    public static function canAccess(): bool
    {
        $workspace = WorkspacePagePanels::workspaceForComponent(static::class);

        return $workspace !== null && $workspace::canAccess() && parent::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function bootedAuthorizesWorkspacePanel(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function render(): View
    {
        abort_unless(static::canAccess(), 403);

        return view($this->getView(), $this->getViewData());
    }
}
