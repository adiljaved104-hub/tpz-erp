<?php

namespace App\Livewire\Workspaces\Concerns;

use App\Models\Order;
use App\Support\NativeSalesActionLayout;
use App\Support\WorkspaceModules;
use App\Support\WorkspaceRecordPages;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;

/** Presentation of the original actions, including their original authorization and save callbacks. */
trait PresentsNativeSalesRecord
{
    #[Locked]
    public bool $workspaceEditRequested = false;

    abstract protected function nativeSalesActions(): array;

    public function bootedPresentsNativeSalesRecord(): void
    {
        // Filament normally refreshes only the action-modal partial. Here the
        // original action form replaces the infolist inside this same drawer.
        $this->forceRender();
    }

    protected function nativeEditNames(): array
    {
        return ['editWebSale', 'amendOrder', 'amendWebSaleItems', 'postShipmentCorrection'];
    }

    protected function availableNativeEditName(): ?string
    {
        $actions = $this->nativeSalesActions();
        foreach ($this->nativeEditNames() as $name) {
            foreach ($actions as $action) {
                if ($action instanceof Action && $action->getName() === $name && $action->isVisible() && ! $action->isDisabled()) {
                    return $name;
                }
            }
        }

        return null;
    }

    public static function canEditWorkspaceRecord(Order $record): bool
    {
        $page = new static;
        $page->record = $record;

        return $page->availableNativeEditName() !== null;
    }

    public function startWorkspaceEdit(): void
    {
        // Re-evaluate the original guards on the current authorized record.
        // Never accept an arbitrary action name from the browser.
        $name = $this->availableNativeEditName();
        abort_unless($name, 403);
        $this->workspaceEditRequested = false;
        $this->mountAction($name);
    }

    public function nativeEditAction(): ?Action
    {
        $action = $this->getMountedAction();

        return $action && in_array($action->getName(), $this->nativeEditNames(), true) ? $action : null;
    }

    protected function getMountedActionSchema(?int $actionNestingIndex = null, ?Action $mountedAction = null): ?Schema
    {
        $schema = parent::getMountedActionSchema($actionNestingIndex, $mountedAction);
        $action = $mountedAction ?? $this->getMountedAction();

        return $schema && $action && in_array($action->getName(), $this->nativeEditNames(), true)
            ? NativeSalesActionLayout::configure($schema) : $schema;
    }

    public function getView(): string
    {
        return 'filament.pages.partials.native-sales-record';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.partials.native-sales-record-header');
    }

    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);
        [$module] = WorkspaceRecordPages::contextFor(static::class);
        // Original callbacks may return a new model instance. Rebind the cached
        // infolist to a fresh, responsibility-scoped projection, never a raw model.
        $this->record = WorkspaceModules::recordQuery($module)->whereKey($this->getRecord()->getKey())->firstOrFail();
        $this->getSchema('infolist')->record($this->record);
    }

    protected function getHeaderActions(): array
    {
        $primary = $remaining = [];
        $editName = $this->availableNativeEditName();
        foreach ($this->nativeSalesActions() as $action) {
            if ($action instanceof Action && in_array($action->getName(), ['editWebSale', 'amendOrder', 'amendWebSaleItems'], true)) {
                $action->modalSubmitActionLabel('Save Changes');
            }
            if ($action instanceof Action && $action->getName() === $editName) {
                $primary[] = $action->label('Edit Order')->icon('heroicon-o-pencil-square')->color('primary');
            } elseif ($action instanceof Action && $action->getName() === 'downloadMarketplaceInvoice') {
                $primary[] = $action;
            } else {
                $remaining[] = $action;
            }
        }

        return [...$primary, ActionGroup::make($remaining)->label('More Actions')->button()->color('gray')];
    }
}
