<?php

namespace App\Filament\Pages\Administration;

use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Services\Authorization\AccessControlModuleRegistry;
use App\Services\Authorization\EmployeePermissionCatalog;
use App\Services\Authorization\EmployeePermissionOverrideService;
use App\Services\Authorization\TechnicianPermissionPolicy;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use Throwable;

class AccessControl extends Page
{
    use WithPagination;

    protected string $view = 'filament.pages.administration.access-control';

    protected Width|string|null $maxContentWidth = Width::Full;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Access Control';

    protected static ?string $title = 'Employee Access Control';

    #[Url]
    public string $search = '';

    #[Url]
    public string $role = '';

    #[Url]
    public string $team = '';

    #[Url]
    public string $status = 'active';

    #[Url]
    public string $moduleSearch = '';

    #[Url]
    public string $groupFilter = 'all';

    #[Url]
    public string $overrideFilter = 'all';

    /** Legacy URL property retained so existing shared links continue to open safely. */
    #[Url]
    public string $group = 'Orders';

    public ?int $selectedEmployeeId = null;

    /** @var array<int, int> */
    public array $selectedEmployeeIds = [];

    /** @var array<int, string> */
    public array $expandedGroups = [];

    /** @var array<int, string> */
    public array $expandedAdvancedModules = [];

    /** @var array<int, string> */
    public array $expandedEditModules = [];

    /** @var array<string, string> */
    public array $draftSettings = [];

    /** @var array<string, string> */
    public array $originalSettings = [];

    public string $changeReason = '';

    /** Optional draft-only access preset; no database write until Save Changes. */
    public string $selectedPreset = '';

    /** Employee whose explicit overrides may be copied into the current draft. */
    public string $copySourceEmployeeId = '';

    public string $copySourceSearch = '';

    public bool $showChangesPreview = false;

    /**
     * Curated, least-privilege starting points. These touch only module
     * primary view/edit keys; advanced and financial permissions stay as-is.
     *
     * @return array<string, array{label: string, description: string, modules: array<string, string>}>
     */
    public static function accessPresets(): array
    {
        return [
            'sales_assistant' => [
                'label' => 'Sales Assistant',
                'description' => 'View products, create/update sales orders and Web Sales, without financial or approval privileges.',
                'modules' => ['products' => 'view', 'orders' => 'view_edit', 'web_sales' => 'view_edit'],
            ],
            'purchasing_assistant' => [
                'label' => 'Purchasing Assistant',
                'description' => 'View products and stock, manage supplier/purchase drafts; approval and receiving remain separate.',
                'modules' => ['products' => 'view', 'inventory' => 'view', 'suppliers' => 'view_edit', 'purchases' => 'view_edit'],
            ],
            'warehouse_viewer' => [
                'label' => 'Warehouse Viewer',
                'description' => 'Read-only product, inventory, location and stock request visibility.',
                'modules' => ['products' => 'view', 'inventory' => 'view', 'location_balances' => 'view', 'transfers' => 'view'],
            ],
            'returns_coordinator' => [
                'label' => 'Returns Coordinator',
                'description' => 'View/create returns, with inspection and claims approvals still independently controlled.',
                'modules' => ['returns' => 'view_edit', 'marketplace_returns' => 'view', 'products' => 'view'],
            ],
        ];
    }

    public function stageAccessPreset(): void
    {
        abort_unless(static::canAccess(), 403);
        $presetKey = $this->selectedPreset;
        $preset = static::accessPresets()[$presetKey] ?? null;
        abort_unless($preset !== null, 404);
        $modules = app(AccessControlModuleRegistry::class)->keyed();
        $employees = $this->targetEmployees();
        $staged = [];

        // Validate the complete proposed change before updating any UI draft.
        foreach ($preset['modules'] as $moduleKey => $level) {
            $module = $modules[$moduleKey] ?? null;
            abort_unless(is_array($module) && ! $module['derived'], 404);
            foreach ($module['view_keys'] as $key) {
                $staged[$key] = $level === 'none' ? 'deny' : 'allow';
            }
            foreach ($module['edit_keys'] as $key) {
                $staged[$key] = $level === 'view_edit' ? 'allow' : 'deny';
            }
        }
        foreach ($staged as $key => $setting) {
            foreach ($employees as $employee) {
                $this->authorizeManagedChange($employee, $key, $setting);
            }
        }

        $this->draftSettings = array_replace($this->draftSettings, $staged);
        $this->selectedPreset = $presetKey;
        $this->showChangesPreview = true;
    }

    public function stageCopyEmployeeAccess(): void
    {
        abort_unless(static::canAccess() && count($this->selectedEmployeeIds) <= 1, 403);
        $target = $this->targetEmployees()->firstOrFail();
        $sourceEmployeeId = ctype_digit($this->copySourceEmployeeId) ? (int) $this->copySourceEmployeeId : 0;
        abort_unless(auth()->user()?->can('managePermissions', $target), 403);
        abort_unless($sourceEmployeeId > 0 && $sourceEmployeeId !== $target->id, 422);
        $source = Employee::query()->with('permissionOverrides')->findOrFail($sourceEmployeeId);
        abort_unless($source->status && $source->role !== EmployeeRole::Owner
            && auth()->user()?->can('managePermissions', $source), 403);

        $managed = app(AccessControlModuleRegistry::class)->managedPermissionKeys();
        $copy = [];
        foreach ($source->permissionOverrides as $override) {
            $key = $override->permission_key;
            $setting = $override->effect?->value;
            if (! in_array($key, $managed, true) || ! in_array($setting, ['allow', 'deny'], true)) {
                continue;
            }
            $this->authorizeManagedChange($target, $key, $setting);
            $copy[$key] = $setting;
        }

        // Explicit overrides are staged only; all other target settings stay.
        $this->draftSettings = array_replace($this->draftSettings, $copy);
        $this->copySourceEmployeeId = (string) $sourceEmployeeId;
        $this->showChangesPreview = true;
    }

    public function toggleChangesPreview(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->showChangesPreview = ! $this->showChangesPreview;
    }

    /** @return array<int, array{key: string, label: string, from: string, to: string, financial: bool}> */
    private function changePreviewRows(): array
    {
        $catalog = app(EmployeePermissionCatalog::class);

        return collect($this->pendingChanges())->map(function (string $setting, string $key) use ($catalog): array {
            $definition = $catalog->find($key);

            return [
                'key' => $key,
                'label' => $definition['label'] ?? $key,
                'from' => $this->originalSettings[$key] ?? 'inherit',
                'to' => $setting,
                'financial' => (bool) ($definition['financial'] ?? false),
            ];
        })->values()->all();
    }

    public ?int $pendingEmployeeId = null;

    public ?string $pendingPermissionKey = null;

    public ?string $pendingSetting = null;

    public string $pendingReason = '';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $user->employee?->status === true
            && in_array($user->employee->role, [EmployeeRole::Owner, EmployeeRole::Admin], true);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->selectedEmployeeId = $this->employeeQuery()->value('id');
        // Start the compact editor on a useful operational group rather than the derived Dashboard.
        $groups = app(AccessControlModuleRegistry::class)->groups();
        $firstGroup = array_key_exists('products_inventory', $groups) ? 'products_inventory' : array_key_first($groups);
        $this->expandedGroups = $firstGroup === null ? [] : [$firstGroup];
        $this->loadDraftSettings();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'role', 'team', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->search = $this->role = $this->team = $this->moduleSearch = '';
        $this->status = 'active';
        $this->groupFilter = $this->overrideFilter = 'all';
        $this->resetPage();
    }

    public function selectEmployee(int $employeeId): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless($this->employeeQuery()->whereKey($employeeId)->exists(), 404);
        $this->selectedEmployeeId = $employeeId;
        $this->selectedEmployeeIds = [];
        $this->changeReason = '';
        $this->selectedPreset = '';
        $this->copySourceEmployeeId = '';
        $this->copySourceSearch = '';
        $this->showChangesPreview = false;
        $this->loadDraftSettings();
    }

    public function toggleEmployeeSelection(int $employeeId): void
    {
        abort_unless(static::canAccess(), 403);
        $employee = $this->employeeQuery()->whereKey($employeeId)->firstOrFail();
        $this->ensureBulkSelectable($employee);

        $selected = collect($this->selectedEmployeeIds)->map(fn ($id): int => (int) $id);
        $this->selectedEmployeeIds = $selected->contains($employeeId)
            ? $selected->reject(fn (int $id): bool => $id === $employeeId)->values()->all()
            : $selected->push($employeeId)->unique()->sort()->values()->all();
        $this->changeReason = '';
        $this->loadDraftSettings();
    }

    public function selectFilteredEmployees(): void
    {
        abort_unless(static::canAccess(), 403);
        $employees = $this->employeeQuery()->get();
        $manageable = $employees->filter(fn (Employee $employee): bool => $this->isBulkSelectable($employee));
        $excluded = $employees->count() - $manageable->count();

        if ($manageable->isEmpty()) {
            Notification::make()->warning()->title('No manageable active employees match these filters')->send();

            return;
        }

        $this->selectedEmployeeIds = $manageable->modelKeys();
        $this->changeReason = '';
        $this->loadDraftSettings();

        if ($excluded > 0) {
            Notification::make()->warning()->title("{$excluded} protected or inactive ".str('employee')->plural($excluded).' not selected')->send();
        }
    }

    public function clearEmployeeSelection(): void
    {
        $this->selectedEmployeeIds = [];
        $this->changeReason = '';
        $this->loadDraftSettings();
    }

    public function setGroupExpanded(string $groupKey, bool $expanded): void
    {
        abort_unless(array_key_exists($groupKey, app(AccessControlModuleRegistry::class)->groups()), 404);
        $this->expandedGroups = $this->updatedExpandedState($this->expandedGroups, $groupKey, $expanded);
    }

    public function setAdvancedExpanded(string $moduleKey, bool $expanded): void
    {
        abort_unless(array_key_exists($moduleKey, app(AccessControlModuleRegistry::class)->keyed()), 404);
        $this->expandedAdvancedModules = $this->updatedExpandedState($this->expandedAdvancedModules, $moduleKey, $expanded);
    }

    public function setEditExpanded(string $moduleKey, bool $expanded): void
    {
        abort_unless(array_key_exists($moduleKey, app(AccessControlModuleRegistry::class)->keyed()), 404);
        $this->expandedEditModules = $this->updatedExpandedState($this->expandedEditModules, $moduleKey, $expanded);
    }

    public function stagePermission(string $permissionKey, string $setting): void
    {
        foreach ($this->targetEmployees() as $employee) {
            $this->authorizeManagedChange($employee, $permissionKey, $setting);
        }
        $this->draftSettings[$permissionKey] = $setting;
    }

    public function setModuleAccess(string $moduleKey, string $level): void
    {
        abort_unless(in_array($level, ['none', 'view', 'view_edit'], true), 422);
        $module = app(AccessControlModuleRegistry::class)->keyed()[$moduleKey] ?? null;
        abort_unless(is_array($module) && ! $module['derived'], 404);
        if ($level === 'view_edit' && $module['edit_keys'] === []) {
            throw ValidationException::withMessages([
                'moduleAccess' => $module['label'].' is view-only and has no edit permissions.',
            ]);
        }
        $employees = $this->targetEmployees();

        foreach ($module['view_keys'] as $key) {
            $setting = $level === 'none' ? 'deny' : 'allow';
            foreach ($employees as $employee) {
                $this->authorizeManagedChange($employee, $key, $setting);
            }
            $this->draftSettings[$key] = $setting;
        }
        foreach ($module['edit_keys'] as $key) {
            $setting = $level === 'view_edit' ? 'allow' : 'deny';
            foreach ($employees as $employee) {
                $this->authorizeManagedChange($employee, $key, $setting);
            }
            $this->draftSettings[$key] = $setting;
        }
    }

    public function inheritModule(string $moduleKey): void
    {
        $module = app(AccessControlModuleRegistry::class)->keyed()[$moduleKey] ?? null;
        abort_unless(is_array($module) && ! $module['derived'], 404);
        $employees = $this->targetEmployees();

        foreach ([...$module['view_keys'], ...$module['edit_keys']] as $key) {
            foreach ($employees as $employee) {
                $this->authorizeManagedChange($employee, $key, 'inherit');
            }
            $this->draftSettings[$key] = 'inherit';
        }
    }

    public function setGroupAccess(string $groupKey, string $level): void
    {
        abort_unless(array_key_exists($groupKey, app(AccessControlModuleRegistry::class)->groups()), 404);
        abort_unless(in_array($level, ['none', 'view', 'view_edit'], true), 422);

        foreach (app(AccessControlModuleRegistry::class)->modules() as $module) {
            if ($module['group'] === $groupKey && ! $module['derived']) {
                $this->setModuleAccess($module['key'], $level);
            }
        }
    }

    public function discardChanges(): void
    {
        $this->draftSettings = $this->originalSettings;
        $this->changeReason = '';
        $this->showChangesPreview = false;
    }

    public function saveChanges(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->resetValidation();
        $employees = $this->targetEmployees();
        $changes = $this->pendingChanges();
        if ($changes === []) {
            Notification::make()->info()->title('No access changes to save')->send();

            return;
        }

        $catalog = app(EmployeePermissionCatalog::class);
        $requiresReason = false;
        foreach ($changes as $key => $setting) {
            foreach ($employees as $employee) {
                $this->authorizeManagedChange($employee, $key, $setting);
            }
            $requiresReason = $requiresReason || (bool) ($catalog->find($key)['financial'] ?? false);
        }
        $reason = filled($this->changeReason) ? trim($this->changeReason) : null;
        if ($requiresReason && $reason === null) {
            throw ValidationException::withMessages(['changeReason' => 'A reason is required when changing financial access.']);
        }

        try {
            if ($this->isBulkMode()) {
                $effects = collect($changes)->map(fn (string $setting): ?EmployeePermissionEffect => match ($setting) {
                    'allow' => EmployeePermissionEffect::Allow,
                    'deny' => EmployeePermissionEffect::Deny,
                    default => null,
                })->all();
                $changedCount = app(EmployeePermissionOverrideService::class)->changeMany(
                    $employees->modelKeys(),
                    $effects,
                    $reason,
                    auth()->user(),
                );
            } else {
                $employee = $employees->firstOrFail();
                DB::transaction(function () use ($changes, $employee, $reason): void {
                    foreach ($changes as $key => $setting) {
                        app(EmployeePermissionOverrideService::class)->change(
                            $employee,
                            $key,
                            match ($setting) {
                                'allow' => EmployeePermissionEffect::Allow,
                                'deny' => EmployeePermissionEffect::Deny,
                                default => null,
                            },
                            $reason,
                            auth()->user(),
                        );
                    }
                });
                $changedCount = count($changes);
            }
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['reason'])) {
                throw ValidationException::withMessages(['changeReason' => $exception->errors()['reason']]);
            }
            $message = collect($exception->errors())->flatten()->first() ?? 'The access changes are invalid.';
            $this->addError('employees', $message);
            Notification::make()->danger()->title('Access changes were not saved')->body($message)->send();

            return;
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title('Access changes were not saved')->body($exception->getMessage() ?: 'You are not authorized to change one or more selected employees.')->send();

            return;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title('Access changes could not be saved')->body('No partial permission changes were applied.')->send();

            return;
        }

        $this->changeReason = '';
        $this->loadDraftSettings();
        $employeeCount = $employees->count();
        Notification::make()->success()->title('Access changes saved')->body(
            $this->isBulkMode()
                ? "{$changedCount} permission ".str('change')->plural($changedCount)." applied to {$employeeCount} employees."
                : count($changes).' permission '.str('change')->plural(count($changes)).' applied.',
        )->send();
    }

    /** Compatibility entry point for existing employee-access integrations. */
    public function requestPermissionChange(int $employeeId, string $permissionKey, string $setting): void
    {
        abort_unless(static::canAccess(), 403);
        $employee = Employee::query()->findOrFail($employeeId);
        $definition = app(EmployeePermissionCatalog::class)->find($permissionKey);
        if ($definition === null || ! in_array($setting, ['inherit', 'allow', 'deny'], true)) {
            Notification::make()->danger()->title('The selected access setting is invalid.')->send();

            return;
        }
        if ($definition['sensitive']) {
            $this->pendingEmployeeId = $employeeId;
            $this->pendingPermissionKey = $permissionKey;
            $this->pendingSetting = $setting;
            $this->pendingReason = '';
            $this->dispatch('open-modal', id: 'confirm-sensitive-permission');

            return;
        }
        $this->persistLegacyChange($employee, $permissionKey, $setting, null);
    }

    public function confirmSensitivePermissionChange(): void
    {
        abort_unless(static::canAccess(), 403);
        if ($this->pendingEmployeeId === null || $this->pendingPermissionKey === null || $this->pendingSetting === null) {
            return;
        }
        $employee = Employee::query()->findOrFail($this->pendingEmployeeId);
        if ($this->persistLegacyChange($employee, $this->pendingPermissionKey, $this->pendingSetting, $this->pendingReason)) {
            $this->pendingEmployeeId = null;
            $this->pendingPermissionKey = null;
            $this->pendingSetting = null;
            $this->pendingReason = '';
            $this->dispatch('close-modal', id: 'confirm-sensitive-permission');
        }
    }

    public function cancelSensitivePermissionChange(): void
    {
        $this->pendingEmployeeId = null;
        $this->pendingPermissionKey = null;
        $this->pendingSetting = null;
        $this->pendingReason = '';
        $this->dispatch('close-modal', id: 'confirm-sensitive-permission');
    }

    /** Legacy group links from module regressions and saved URLs remain functional. */
    public function selectGroup(string $group): void
    {
        $normalized = str($group)->lower()->replace([' / ', ' & ', ' '], '_')->toString();
        $aliases = [
            'orders' => 'sales_orders', 'purchasing' => 'purchasing',
            'products_costs' => 'products_inventory', 'responsibility' => 'products_inventory',
            'inventory_locations' => 'products_inventory', 'stock_transfers' => 'products_inventory',
        ];
        $this->group = $group;
        $this->groupFilter = $aliases[$normalized] ?? 'all';
        $this->moduleSearch = in_array($normalized, ['inventory_locations', 'stock_transfers'], true) ? $group : '';
    }

    /** Old matrix-column controls are harmless no-ops; the redesigned page has no horizontal columns. */
    public function toggleColumn(string $permissionKey): void {}

    public function showAllColumns(): void {}

    public function resetColumns(): void {}

    /** @return array<string, mixed> */
    public function getViewData(): array
    {
        $employees = $this->employeeQuery()->paginate(12);
        if ($this->selectedEmployeeId === null && $employees->isNotEmpty()) {
            $this->selectedEmployeeId = (int) $employees->first()->getKey();
            $this->loadDraftSettings();
        }
        // Exactly one checked employee is presented as a single target, even
        // though the existing save service retains its one-ID atomic path.
        $selectedCount = count(array_unique(array_map('intval', $this->selectedEmployeeIds)));
        $bulkMode = $selectedCount > 1;
        $selected = $bulkMode ? null : ($selectedCount === 1 ? $this->bulkEmployees()->first() : $this->selectedEmployeeOrNull());
        $targets = $bulkMode ? $this->bulkEmployees() : ($selected === null ? new EloquentCollection : new EloquentCollection([$selected]));
        $registry = app(AccessControlModuleRegistry::class);

        return [
            'employees' => $employees,
            'selectedEmployee' => $selected,
            'selectedEmployees' => $targets,
            'bulkMode' => $bulkMode,
            'groups' => $registry->groups(),
            'modulesByGroup' => $this->moduleRows($targets, $registry),
            'teams' => Team::query()->orderBy('name')->pluck('name', 'id'),
            'roleOptions' => collect(EmployeeRole::cases())->mapWithKeys(fn (EmployeeRole $role): array => [$role->value => $role->getLabel()]),
            'dirtyCount' => count($this->pendingChanges()),
            'hasFinancialChanges' => $this->hasFinancialChanges(),
            'accessPresets' => static::accessPresets(),
            'copySourceEmployees' => strlen(trim($this->copySourceSearch)) >= 2
                ? Employee::query()->where('status', true)
                    ->where('role', '!=', EmployeeRole::Owner->value)
                    ->when($selected !== null, fn (Builder $query): Builder => $query->whereKeyNot($selected->getKey()))
                    ->where(function (Builder $query): void {
                        $search = addcslashes(trim($this->copySourceSearch), '%_\\\\');
                        $query->where('name', 'like', '%'.$search.'%')
                            ->orWhere('employee_id', 'like', '%'.$search.'%');
                    })
                    ->orderBy('name')->limit(15)->pluck('name', 'id')
                : collect(),
            'changePreviewRows' => $this->changePreviewRows(),
            'reconciliation' => $registry->reconcile(),
        ];
    }

    public function pendingEmployeeName(): string
    {
        return $this->pendingEmployeeId ? (string) Employee::query()->whereKey($this->pendingEmployeeId)->value('name') : '';
    }

    public function pendingPermissionLabel(): string
    {
        return app(EmployeePermissionCatalog::class)->find((string) $this->pendingPermissionKey)['label'] ?? '';
    }

    public function pendingSettingLabel(): string
    {
        return match ($this->pendingSetting) {
            'allow' => 'Allow for Employee', 'deny' => 'Block for Employee', default => 'Reset to Role Default'
        };
    }

    public function pendingPermissionIsFinancial(): bool
    {
        return (bool) (app(EmployeePermissionCatalog::class)->find((string) $this->pendingPermissionKey)['financial'] ?? false);
    }

    private function employeeQuery(): Builder
    {
        return Employee::query()
            ->with(['user:id,name,email', 'team:id,name'])
            ->when($this->search !== '', function (Builder $query): void {
                $search = trim($this->search);
                $query->where(fn (Builder $query): Builder => $query->where('name', 'like', "%{$search}%")
                    ->orWhere('employee_id', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            })
            ->when($this->role !== '', fn (Builder $query): Builder => $query->where('role', $this->role))
            ->when($this->team !== '', fn (Builder $query): Builder => $query->where('team_id', (int) $this->team))
            ->when($this->status === 'active', fn (Builder $query): Builder => $query->where('status', true))
            ->when($this->status === 'inactive', fn (Builder $query): Builder => $query->where('status', false))
            ->orderBy('name');
    }

    private function selectedEmployee(): Employee
    {
        return $this->selectedEmployeeOrNull() ?? abort(404);
    }

    private function selectedEmployeeOrNull(): ?Employee
    {
        return $this->selectedEmployeeId === null ? null : Employee::query()
            ->with(['user:id,name,email', 'team:id,name', 'permissionOverrides:id,employee_id,permission_key,effect'])
            ->find($this->selectedEmployeeId);
    }

    public function isBulkMode(): bool
    {
        return $this->selectedEmployeeIds !== [];
    }

    /** @return EloquentCollection<int, Employee> */
    private function targetEmployees(): EloquentCollection
    {
        if ($this->isBulkMode()) {
            $employees = $this->bulkEmployees();
            if ($employees->count() !== count(array_unique(array_map('intval', $this->selectedEmployeeIds)))) {
                throw ValidationException::withMessages(['employees' => 'One or more selected employees are no longer available.']);
            }

            return $employees;
        }

        $employee = $this->selectedEmployee();

        return new EloquentCollection([$employee]);
    }

    /** @return EloquentCollection<int, Employee> */
    private function bulkEmployees(): EloquentCollection
    {
        return Employee::query()
            ->with(['user:id,name,email', 'team:id,name', 'permissionOverrides:id,employee_id,permission_key,effect'])
            ->whereKey(array_values(array_unique(array_map('intval', $this->selectedEmployeeIds))))
            ->orderBy('name')
            ->get();
    }

    private function loadDraftSettings(): void
    {
        $employees = $this->isBulkMode()
            ? $this->bulkEmployees()
            : (($employee = $this->selectedEmployeeOrNull()) === null ? new EloquentCollection : new EloquentCollection([$employee]));
        $this->originalSettings = collect(app(AccessControlModuleRegistry::class)->managedPermissionKeys())
            ->mapWithKeys(function (string $key) use ($employees): array {
                $settings = $employees->map(fn (Employee $employee): string => $employee->permissionOverrides
                    ->firstWhere('permission_key', $key)?->effect?->value ?? 'inherit')->unique()->values();

                return [$key => $settings->count() <= 1 ? ($settings->first() ?? 'inherit') : 'mixed'];
            })
            ->all();
        $this->draftSettings = $this->originalSettings;
    }

    /** @return array<string, string> */
    private function pendingChanges(): array
    {
        return collect($this->draftSettings)
            ->filter(fn (string $setting, string $key): bool => ($this->originalSettings[$key] ?? 'inherit') !== $setting)
            ->all();
    }

    private function hasFinancialChanges(): bool
    {
        $catalog = app(EmployeePermissionCatalog::class);

        return collect(array_keys($this->pendingChanges()))
            ->contains(fn (string $key): bool => (bool) ($catalog->find($key)['financial'] ?? false));
    }

    private function authorizeManagedChange(Employee $employee, string $permissionKey, string $setting): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(in_array($setting, ['inherit', 'allow', 'deny'], true), 422);
        abort_unless(in_array($permissionKey, app(AccessControlModuleRegistry::class)->managedPermissionKeys(), true), 404);
        if ($setting === 'allow' && app(TechnicianPermissionPolicy::class)->restricts($employee, $permissionKey)) {
            throw ValidationException::withMessages(['permission' => 'The Technician role is restricted to its approved Quality Control permissions.']);
        }
        $actor = auth()->user();
        if (! $actor?->can('managePermissions', $employee)) {
            throw new AuthorizationException('This employee’s access is protected.');
        }
        $definition = app(EmployeePermissionCatalog::class)->find($permissionKey);
        if (($definition['financial'] ?? false) && $actor->employee?->role !== EmployeeRole::Owner) {
            throw new AuthorizationException('Only the Owner may change financial access.');
        }
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function moduleRows(EloquentCollection $employees, AccessControlModuleRegistry $registry): array
    {
        if ($employees->isEmpty()) {
            return [];
        }
        $catalog = app(EmployeePermissionCatalog::class);
        $actor = auth()->user();
        $modules = collect($registry->modules())
            ->when($this->groupFilter !== 'all', fn ($items) => $items->where('group', $this->groupFilter))
            ->when(trim($this->moduleSearch) !== '', function ($items) {
                $search = strtolower(trim($this->moduleSearch));

                return $items->filter(function (array $module) use ($search): bool {
                    $labels = [...array_column($module['view_permissions'], 'label'), ...array_column($module['edit_permissions'], 'label'), ...array_column($module['advanced_permissions'], 'label')];

                    return str_contains(strtolower($module['label'].' '.$module['description'].' '.implode(' ', $labels)), $search);
                });
            })
            ->map(function (array $module) use ($employees, $catalog, $actor): array {
                $module['permissions'] = collect($module['permission_keys'])->mapWithKeys(function (string $key) use ($employees, $catalog, $actor): array {
                    $setting = $this->draftSettings[$key] ?? 'inherit';
                    $technicianRestricted = $employees->contains(fn (Employee $employee): bool => app(TechnicianPermissionPolicy::class)->restricts($employee, $key));
                    $roleDefaults = $employees->map(fn (Employee $employee): bool => $catalog->roleDefault($employee, $key))->unique()->values();
                    $roleDefault = $roleDefaults->count() === 1 ? $roleDefaults->first() : null;
                    $currentEffective = $employees->map(function (Employee $employee) use ($catalog, $key): bool {
                        if (app(TechnicianPermissionPolicy::class)->restricts($employee, $key)) {
                            return false;
                        }
                        $override = $employee->permissionOverrides->firstWhere('permission_key', $key)?->effect?->value;

                        return match ($override) {
                            'allow' => true,
                            'deny' => false,
                            default => $catalog->roleDefault($employee, $key),
                        };
                    })->unique()->values();
                    $effective = match ($setting) {
                        'allow' => $technicianRestricted ? false : true,
                        'deny' => false,
                        'inherit' => $roleDefault,
                        default => $currentEffective->count() === 1 ? $currentEffective->first() : null,
                    };
                    $definition = $catalog->find($key);
                    $canManage = $employees->every(fn (Employee $employee): bool => $actor?->can('managePermissions', $employee) === true)
                        && (! ($definition['financial'] ?? false) || $actor->employee?->role === EmployeeRole::Owner);

                    return [$key => [...$definition, 'setting' => $setting, 'original_setting' => $this->originalSettings[$key] ?? 'inherit', 'role_default' => $roleDefault, 'effective' => $effective, 'can_manage' => $canManage, 'technician_restricted' => $technicianRestricted, 'changed' => ($this->originalSettings[$key] ?? 'inherit') !== $setting]];
                })->all();
                $module['primary_level'] = $this->primaryLevel($module);
                $module['role_level'] = $this->primaryLevel($module, true);
                if ($module['group'] === 'reports' && $module['view_keys'] !== []) {
                    $all = $module['permissions'][$module['advanced_keys'][1]]['effective'];
                    $team = $module['permissions'][$module['advanced_keys'][0]]['effective'];
                    $teamMembership = $employees->map(fn (Employee $employee): bool => $employee->team_id !== null)->unique()->values();
                    $module['report_scope'] = match (true) {
                        $module['primary_level'] === 'none' => 'No access',
                        $module['primary_level'] === 'mixed', $all === null => 'Mixed scopes',
                        $all === true => 'All Records',
                        $team === null, $team === true && $teamMembership->count() > 1 => 'Mixed scopes',
                        $team === true && $teamMembership->first() => 'Team Responsibility',
                        default => 'Own Responsibility',
                    };
                }
                $module['override_count'] = collect($module['permissions'])->filter(fn (array $permission): bool => in_array($permission['setting'], ['allow', 'deny'], true))->count();
                $module['mixed_count'] = collect($module['permissions'])->where('setting', 'mixed')->count();
                $module['changed_count'] = collect($module['permissions'])->where('changed', true)->count();
                $module['can_manage_primary'] = collect([...$module['view_keys'], ...$module['edit_keys']])
                    ->every(fn (string $key): bool => $module['permissions'][$key]['can_manage'] ?? false);

                return $module;
            })
            ->when($this->overrideFilter === 'has_override', fn ($items) => $items->where('override_count', '>', 0))
            ->when($this->overrideFilter === 'allowed', fn ($items) => $items->filter(fn (array $module): bool => collect($module['permissions'])->contains(fn (array $permission): bool => $permission['setting'] === 'allow')))
            ->when($this->overrideFilter === 'denied', fn ($items) => $items->filter(fn (array $module): bool => collect($module['permissions'])->contains(fn (array $permission): bool => $permission['setting'] === 'deny')))
            ->when($this->overrideFilter === 'changed', fn ($items) => $items->where('changed_count', '>', 0));

        return $modules->groupBy('group')->all();
    }

    /** @param array<string, mixed> $module */
    private function primaryLevel(array $module, bool $roleOnly = false): string
    {
        if ($module['derived']) {
            return 'derived';
        }
        $field = $roleOnly ? 'role_default' : 'effective';
        $relevantKeys = [...$module['view_keys'], ...$module['edit_keys']];
        if (collect($relevantKeys)->contains(fn (string $key): bool => ($module['permissions'][$key][$field] ?? null) === null)) {
            return 'mixed';
        }
        $value = fn (string $key): bool => $roleOnly ? (bool) ($module['permissions'][$key]['role_default'] ?? false) : (bool) ($module['permissions'][$key]['effective'] ?? false);
        $view = $module['view_keys'] === [] || collect($module['view_keys'])->every($value);
        $edit = $module['edit_keys'] !== [] && collect($module['edit_keys'])->every($value);
        $noEdit = collect($module['edit_keys'])->every(fn (string $key): bool => ! $value($key));
        $noAccess = collect($relevantKeys)->every(fn (string $key): bool => ! $value($key));

        return match (true) {
            $view && $edit => 'view_edit',
            $module['view_keys'] !== [] && $view && $noEdit => 'view',
            $module['view_keys'] === [] && $edit => 'view_edit',
            $noAccess => 'none',
            default => 'mixed',
        };
    }

    private function persistLegacyChange(Employee $employee, string $permissionKey, string $setting, ?string $reason): bool
    {
        try {
            app(EmployeePermissionOverrideService::class)->change($employee, $permissionKey, match ($setting) {
                'allow' => EmployeePermissionEffect::Allow, 'deny' => EmployeePermissionEffect::Deny, default => null,
            }, filled($reason) ? trim((string) $reason) : null, auth()->user());
            if ($employee->is($this->selectedEmployeeOrNull())) {
                $this->loadDraftSettings();
            }
            Notification::make()->success()->title('Access updated')->send();

            return true;
        } catch (ValidationException|AuthorizationException $exception) {
            $message = $exception instanceof ValidationException ? (collect($exception->errors())->flatten()->first() ?? 'The access change is invalid.') : ($exception->getMessage() ?: 'You are not authorized to make this access change.');
            Notification::make()->danger()->title($message)->send();

            return false;
        }
    }

    private function isBulkSelectable(Employee $employee): bool
    {
        return $employee->status === true && auth()->user()?->can('managePermissions', $employee) === true;
    }

    private function ensureBulkSelectable(Employee $employee): void
    {
        if (! $employee->status) {
            throw ValidationException::withMessages(['employees' => "{$employee->name} is inactive and cannot be bulk modified."]);
        }
        if (! $this->isBulkSelectable($employee)) {
            throw new AuthorizationException('This employee’s access is protected.');
        }
    }

    /** @param array<int, string> $current @return array<int, string> */
    private function updatedExpandedState(array $current, string $key, bool $expanded): array
    {
        $values = collect($current)->filter(fn (string $value): bool => $value !== $key);

        return ($expanded ? $values->push($key) : $values)->unique()->values()->all();
    }
}
