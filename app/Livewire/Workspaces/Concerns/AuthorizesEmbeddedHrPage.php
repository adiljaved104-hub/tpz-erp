<?php

namespace App\Livewire\Workspaces\Concerns;

use App\Filament\Pages\TeamHrWorkspace;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;

trait AuthorizesEmbeddedHrPage
{
    public static function canAccess(): bool
    {
        return TeamHrWorkspace::canAccess() && parent::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function bootAuthorizesEmbeddedHrPage(): void
    {
        // Run before every Livewire action, not just the initial mount.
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

        // Reuse the existing view/data/services, without a second panel shell.
        return view($this->getView(), $this->getViewData());
    }
}
