<?php

namespace App\Livewire\Workspaces\Concerns;

use App\Filament\Widgets\ErpDashboardOverview;
use App\Services\Navigation\WorkspaceDestination;
use App\Support\WorkspaceModules;
use App\Support\WorkspaceRecordPages;
use Filament\Actions\Action;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/** Presentation adapter only: the inherited page remains the mutation implementation. */
trait AuthorizesWorkspaceRecordPage
{
    #[Locked]
    public bool $dashboardAfterSave = false;

    #[Locked]
    public bool $workspaceFinished = false;

    public static function shouldRegisterNavigation(array $parameters = []): bool
    {
        return false;
    }

    public function bootedAuthorizesWorkspaceRecordPage(): void
    {
        $this->authorizeWorkspaceRecordPage();
    }

    private function authorizeWorkspaceRecordPage(): void
    {
        [$module, $operation] = WorkspaceRecordPages::contextFor(static::class) ?? abort(404);
        $workspace = WorkspaceModules::workspaceFor($module);
        $resource = WorkspaceModules::resourceFor($module);
        abort_unless($workspace && $resource && $workspace::canAccess() && $resource::canViewAny(), 403);
        abort_if($this->workspaceFinished, 403);
        if ($operation === 'create') {
            abort_unless($resource::canCreate(), 403);

            return;
        }
        $record = $this->record ?? null;
        abort_unless($record instanceof Model, 404);
        $fresh = WorkspaceModules::recordQuery($module)->whereKey($record->getKey())->first();
        abort_unless($fresh && $resource::canView($fresh), 403);
        if ($operation === 'edit') {
            abort_unless($resource::canEdit($fresh), 403);
        }
        if ($operation === 'receive') {
            abort_unless(auth()->user()->can('receive', $fresh) && $fresh->status->isOpenForReceiving(), 403);
        }
        $this->record = $fresh;
    }

    protected function resolveRecord(int|string $key): Model
    {
        // Do not rely on a potentially less-scoped classic route binding.
        [$module] = WorkspaceRecordPages::contextFor(static::class) ?? abort(404);

        return WorkspaceModules::recordQuery($module)->whereKey($key)->firstOrFail();
    }

    public function getHeading(): string|Htmlable|null
    {
        // Filament suppresses its header actions when there is no heading.
        // Keep the original QC/receiving/claim actions visible and authorized.
        return parent::getHeading();
    }

    public function areFormActionsSticky(): bool
    {
        return true;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function getCancelFormAction(): Action
    {
        return Action::make('cancel')->label('Cancel')
            ->action(fn () => $this->dispatch('workspace-record-page-finished'));
    }

    protected function getRedirectUrl(): string
    {
        // EditRecord otherwise intentionally stays on its dedicated page. In a
        // workspace the same successful save must reach our close/refresh hook.
        return static::getResource()::getUrl('index');
    }

    public function redirect($url, $navigate = false)
    {
        // A successful original-page workflow closes the workspace modal instead
        // of navigating away. Validation/failed transactions do not reach here.
        $this->workspaceFinished = true;
        if ($this->dashboardAfterSave) {
            abort_unless(ErpDashboardOverview::canAccess(), 403);

            return parent::redirect(app(WorkspaceDestination::class)->forUrl(
                static::getResource()::getUrl('index'), $this->record?->getKey(),
            ), $navigate);
        }
        $this->dispatch('workspace-record-page-finished');
        $this->dispatch('workspace-records-updated');
        $this->skipRender();
    }

    public function render(): View
    {
        $this->authorizeWorkspaceRecordPage();

        return view($this->getView(), $this->getViewData());
    }
}
