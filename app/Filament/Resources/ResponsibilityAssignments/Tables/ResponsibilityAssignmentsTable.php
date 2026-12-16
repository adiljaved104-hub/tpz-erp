<?php

namespace App\Filament\Resources\ResponsibilityAssignments\Tables;

use App\Actions\Responsibilities\ChangeResponsibilityQuantity;
use App\Actions\Responsibilities\ChangeResponsibilityScope;
use App\Actions\Responsibilities\DeactivateResponsibilityAssignment;
use App\Actions\Responsibilities\DeactivateResponsibilityAssignments;
use App\Actions\Responsibilities\TransferResponsibilityAssignment;
use App\DTOs\Responsibilities\ChangeResponsibilityQuantityData;
use App\DTOs\Responsibilities\ChangeResponsibilityScopeBatchData;
use App\DTOs\Responsibilities\ChangeResponsibilityScopeData;
use App\DTOs\Responsibilities\DeactivateResponsibilityAssignmentData;
use App\DTOs\Responsibilities\TransferResponsibilityAssignmentData;
use App\Enums\ProductCondition;
use App\Enums\ProductStatus;
use App\Enums\ResponsibilityAssignmentMode;
use App\Enums\ResponsibilityAssignmentStatus;
use App\Enums\ResponsibilityPermission;
use App\Exceptions\DuplicateActiveResponsibilityException;
use App\Exceptions\InvalidResponsibilityScopeException;
use App\Filament\Resources\ResponsibilityAssignments\ResponsibilityWorkspaceActions;
use App\Models\Employee;
use App\Models\MarketplacePlatform;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ResponsibilityAssignment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Authorization\ResponsibilityAuthorization;
use App\Services\Responsibilities\ResponsibilityAllocationService;
use App\Services\Responsibilities\ResponsibilityAssignmentService;
use App\Services\Responsibilities\ResponsibilityCapacityService;
use App\Services\Responsibilities\ResponsibilityStockTransitionService;
use App\Services\UserTimezoneResolver;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ResponsibilityAssignmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->groups([Group::make('employee_id')->label('Employee')->collapsible()->titlePrefixedWithLabel(false)
                ->getTitleFromRecordUsing(fn (ResponsibilityAssignment $record): string => ($record->employee?->name ?? 'Historical employee').' Â· '.($record->employee?->employee_id ?? 'â€”').($record->employee?->status === false ? ' (Inactive)' : ''))
                ->orderQueryUsing(fn (Builder $query): Builder => $query->orderByDesc(DB::table('responsibility_assignments as grouped_ra')->selectRaw('MAX(grouped_ra.id)')->whereColumn('grouped_ra.employee_id', 'responsibility_assignments.employee_id')))])
            ->defaultGroup('employee_id')->groupingSettingsHidden()->paginated([10, 25, 50, 100])->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('reference')->searchable()->sortable(),
                TextColumn::make('employee.name')->label('Employee')->searchable()->sortable()->toggleable(isToggledHiddenByDefault: true)->description(fn (ResponsibilityAssignment $record): ?string => $record->employee?->employee_id),
                TextColumn::make('team_name_at_assignment')->label('Team')->placeholder('â€”')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('assign_stock_by_default')->label('Default Stock')->formatStateUsing(fn (bool $state): string => $state ? 'Yes' : 'No')->badge(),
                TextColumn::make('brandScope.brand.name')->label('Brand')->placeholder('â€”')->searchable()->wrap()->toggleable(),
                TextColumn::make('categoryScope.category.name')->label('Category')->placeholder('â€”')->searchable()->wrap()->toggleable(),
                TextColumn::make('conditionScope.product_condition')->label('Condition')->formatStateUsing(fn ($state): string => $state?->label() ?? 'â€”')->placeholder('â€”')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('platformScope.platform.name')->label('Platform')->placeholder('â€”')->searchable()->wrap()->toggleable(),
                TextColumn::make('product_display')->label('Product')->state(fn (ResponsibilityAssignment $record): ?string => $record->productScope?->product?->name ?? $record->quantityScope?->inventory?->product?->name)->description(fn (ResponsibilityAssignment $record): ?string => $record->productScope?->product?->sku ?? $record->quantityScope?->inventory?->product?->sku)->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $query): Builder => $query->whereHas('productScope.product', fn ($q) => $q->where('sku', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%"))->orWhereHas('quantityScope.inventory.product', fn ($q) => $q->where('sku', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%"))))->placeholder('â€”')->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('warehouse_display')->label('Warehouse')->state(fn (ResponsibilityAssignment $record): ?string => $record->warehouseScope?->warehouse?->name ?? $record->quantityScope?->inventory?->warehouse?->name)->placeholder('â€”')->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('quantityScope.assigned_quantity')->label('Assigned Qty')->placeholder('â€”')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('allocation_remaining')->label('Allocation Remaining')->state(fn (ResponsibilityAssignment $record): ?int => $record->quantityScope === null ? null : app(ResponsibilityAllocationService::class)->usage($record)['remaining'])->placeholder('â€”')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('physical_sellable')->label('Physical Sellable')->placeholder('â€”')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('capacity_summary')->label('Capacity')->state(function (ResponsibilityAssignment $record): string {
                    if ($record->quantityScope === null) {
                        return 'Not Applicable';
                    }
                    $summary = app(ResponsibilityCapacityService::class)->summary($record->quantityScope->product_inventory_id);

                    return "{$summary['status']->getLabel()} Â· Outstanding {$summary['outstanding']} Â· Assignable {$summary['remaining']}";
                })->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('effective_at')->label('Assigned On')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y'))->sortable()->toggleable(),
                TextColumn::make('ended_at')->formatStateUsing(fn ($state): ?string => app(UserTimezoneResolver::class)->format($state, 'd M Y, h:i A'))->placeholder('Active')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->badge(),
                TextColumn::make('assignedBy.name')->label('Assigned By')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reason')->limit(40)->tooltip(fn (ResponsibilityAssignment $record): string => $record->reason)->toggleable(isToggledHiddenByDefault: true),
            ])->filters([
                SelectFilter::make('status')->options(ResponsibilityAssignmentStatus::class),
                SelectFilter::make('assignment_mode')->options(ResponsibilityAssignmentMode::class),
                SelectFilter::make('employee_id')->relationship('employee', 'name')->searchable()->preload(),
                SelectFilter::make('brand')->relationship('brandScope.brand', 'name')->searchable()->preload(),
                SelectFilter::make('category')->relationship('categoryScope.category', 'name')->searchable()->preload(),
                SelectFilter::make('platform')->relationship('platformScope.platform', 'name')->searchable()->preload(),
                SelectFilter::make('warehouse')->relationship('warehouseScope.warehouse', 'name')->searchable()->preload(),
                SelectFilter::make('default_stock')->label('Default stock')->options(['1' => 'Yes', '0' => 'No'])->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] !== null && $data['value'] !== '', fn (Builder $q): Builder => $q->where('assign_stock_by_default', (bool) $data['value']))),
                SelectFilter::make('condition')->options(collect(ProductCondition::cases())->mapWithKeys(fn ($condition) => [$condition->value => $condition->label()]))->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] ?? null, fn (Builder $q, $condition): Builder => $q->whereHas('conditionScope', fn ($q) => $q->where('product_condition', $condition)))),
            ])->recordActions([
                ViewAction::make()->label('Assignment details')->iconButton()->slideOver(),
                ActionGroup::make([
                    Action::make('setStockDefault')->label('Set Default Stock')->requiresConfirmation()
                        ->modalDescription('Controls future receipts only. A Brand, Category, or Product scope is required; warehouse visibility alone does not assign stock ownership.')
                        ->visible(fn (ResponsibilityAssignment $record): bool => $record->status === ResponsibilityAssignmentStatus::Active && $record->assignment_mode === ResponsibilityAssignmentMode::Scope)
                        ->authorize(fn (): bool => ($user = auth()->user()) instanceof User
                            && app(ResponsibilityAuthorization::class)->allows($user, ResponsibilityPermission::Assign))
                        ->schema([
                            Checkbox::make('enabled')->label('Assign stock by default')->default(fn (ResponsibilityAssignment $record): bool => $record->assign_stock_by_default),
                            Textarea::make('reason')->required()->maxLength(2000),
                        ])
                        ->action(function (ResponsibilityAssignment $record, array $data, $livewire): void {
                            try {
                                app(ResponsibilityAssignmentService::class)->setStockDefault($record, (bool) $data['enabled'], $data['reason'], auth()->user());
                            } catch (ValidationException $exception) {
                                Notification::make()->danger()->title('Default stock assignment was not changed')
                                    ->body(collect($exception->errors())->flatten()->join(' '))->send();
                                $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                                throw ValidationException::withMessages(collect($exception->errors())
                                    ->mapWithKeys(fn (array $messages, string $key): array => ["{$path}.{$key}" => $messages])->all());
                            }
                            Notification::make()->success()->title('Default stock assignment updated')->send();
                        }),
                    Action::make('transfer')->label('Reassign & hand over stock')->icon('heroicon-o-arrows-right-left')->requiresConfirmation()
                        ->authorize(fn (ResponsibilityAssignment $record): bool => auth()->user()->can('transfer', $record))
                        ->visible(fn (ResponsibilityAssignment $record): bool => $record->status === ResponsibilityAssignmentStatus::Active)
                        ->modalDescription('Confirm the new responsible employee once. Eligible matching stock follows its unique successor across warehouses. Ambiguous, reserved, QC, held or inconsistent stock remains as an audited Owner exception. Historical documents remain unchanged.')
                        ->modalContent(fn (ResponsibilityAssignment $record) => view('filament.pages.partials.responsibility-stock-batch-plan', ['assignments' => collect([$record])]))
                        ->schema([
                            Select::make('employee_id')->label('New responsible employee')->required()->searchable()->options(fn (): array => Employee::query()->where('status', true)->whereNotNull('user_id')->orderBy('name')->pluck('name', 'id')->all()),
                            Textarea::make('reason')->required()->maxLength(2000),
                            Hidden::make('operation_key')->default(fn () => (string) Str::uuid())->required()->uuid(),
                            Checkbox::make('reviewed')->label('I reviewed the responsibility and automatic stock handover rules')->accepted()->required(),
                        ])->action(function (ResponsibilityAssignment $record, array $data, $livewire): void {
                            try {
                                app(TransferResponsibilityAssignment::class)->handle($record, new TransferResponsibilityAssignmentData((int) $data['employee_id'], $data['reason'], $data['operation_key']), auth()->user());
                            } catch (ValidationException|InvalidResponsibilityScopeException|DuplicateActiveResponsibilityException $exception) {
                                ResponsibilityWorkspaceActions::reject($exception, $livewire, 'Responsibility was not reassigned');
                            }
                            Notification::make()->success()->title('Responsibility reassigned')->body('Eligible stock handover is audited. Remaining restrictions and ambiguous successors are shown in Review stock handover.')->send();
                        }),
                    Action::make('changeScope')->label('Edit scope')->icon('heroicon-o-arrow-path')->requiresConfirmation()
                        ->modalDescription('Each Category creates an exact successor. Eligible custody follows uniquely responsible employees after confirmation; exceptions retain their current holder. Physical quantities, reservations and historical documents stay unchanged.')
                        ->authorize(fn (ResponsibilityAssignment $record): bool => auth()->user()->can('transfer', $record))
                        ->visible(fn (ResponsibilityAssignment $record): bool => $record->status === ResponsibilityAssignmentStatus::Active && $record->assignment_mode === ResponsibilityAssignmentMode::Scope)
                        ->schema(fn (ResponsibilityAssignment $record): array => [
                            Hidden::make('idempotency_key')->default(fn (): string => (string) Str::uuid())->required()->uuid(),
                            Placeholder::make('current_scope')->label('Current Responsibility')->content(fn (): string => self::describeScope($record)),
                            Select::make('employee_id')->label('Employee')->required()->searchable()->live()->default($record->employee_id)
                                ->options(fn (): array => Employee::query()->where('status', true)->whereNotNull('user_id')->orderBy('name')->pluck('name', 'id')->all()),
                            Select::make('brand_id')->label('Brand')->searchable()->nullable()->live()->default($record->brandScope?->product_brand_id)
                                ->options(fn (): array => ProductBrand::query()->active()->orderBy('name')->pluck('name', 'id')->all()),
                            Select::make('product_id')->label('Product')->searchable()->nullable()->live()->default($record->productScope?->product_id)
                                ->options(fn (): array => Product::query()->products()->where('status', ProductStatus::Active->value)->orderBy('name')->get(['id', 'sku', 'name'])->mapWithKeys(fn (Product $product): array => [$product->id => "{$product->sku} â€” {$product->name}"])->all()),
                            Select::make('category_ids')->label('Categories')->multiple()->searchable()->nullable()->live()
                                ->default($record->categoryScope === null ? [] : [$record->categoryScope->product_category_id])
                                ->helperText('One exact successor per selected Category. Leave empty for no Category restriction where valid.')
                                ->options(fn (): array => ProductCategory::query()->active()->orderBy('name')->pluck('name', 'id')->all()),
                            Select::make('condition')->label('Condition')->searchable()->nullable()->live()->default($record->conditionScope?->product_condition?->value)
                                ->options(collect(ProductCondition::cases())->mapWithKeys(fn (ProductCondition $condition): array => [$condition->value => $condition->label()])->all()),
                            Select::make('warehouse_id')->label('Warehouse')->searchable()->nullable()->live()->default($record->warehouseScope?->warehouse_id)
                                ->options(fn (): array => Warehouse::query()->where('status', true)->orderBy('name')->pluck('name', 'id')->all()),
                            Select::make('platform_id')->label('Platform')->searchable()->nullable()->live()->default($record->platformScope?->marketplace_platform_id)
                                ->options(fn (): array => MarketplacePlatform::query()->active()->orderBy('name')->pluck('name', 'id')->all()),
                            Checkbox::make('assign_stock_by_default')->label('Assign stock by default')->live()->default($record->assign_stock_by_default)
                                ->helperText('Controls future receipt ownership only. Existing Allocation Balances are not changed.'),
                            Placeholder::make('scope')->label('Preflight Summary')->content(function (Get $get) use ($record): string {
                                return app(ResponsibilityAssignmentService::class)->previewScopeChanges($record, self::scopeChangeData([
                                    'employee_id' => $get('employee_id'), 'brand_id' => $get('brand_id'), 'product_id' => $get('product_id'),
                                    'category_ids' => $get('category_ids'), 'condition' => $get('condition'), 'warehouse_id' => $get('warehouse_id'),
                                    'platform_id' => $get('platform_id'), 'assign_stock_by_default' => $get('assign_stock_by_default'),
                                ], 'Preflight only', 'scope-preview'));
                            }),
                            Textarea::make('reason')->required()->maxLength(2000),
                        ])
                        ->action(function (ResponsibilityAssignment $record, array $data, $livewire): void {
                            try {
                                $successors = app(ChangeResponsibilityScope::class)->handleBatch($record, self::scopeChangeData($data), auth()->user());
                            } catch (ValidationException|InvalidResponsibilityScopeException|DuplicateActiveResponsibilityException $exception) {
                                $errors = $exception instanceof ValidationException
                                    ? $exception->errors()
                                    : ['scope' => [$exception->getMessage()]];
                                Notification::make()->danger()->title('Responsibility was not changed')
                                    ->body(collect($errors)->flatten()->join(' '))->send();
                                $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                                throw ValidationException::withMessages(collect($errors)
                                    ->mapWithKeys(fn (array $messages, string $key): array => ["{$path}.{$key}" => $messages])->all());
                            }
                            Notification::make()->success()->title('Responsibility changed')->body("{$successors->count()} exact successor assignments created. The previous assignment is preserved. Eligible custody follows current responsibility; review remaining stock exceptions.")->send();
                        }),
                    Action::make('changeQuantity')->label('Change Quantity')->requiresConfirmation()->authorize(fn (ResponsibilityAssignment $record): bool => auth()->user()->can('changeQuantity', $record))
                        ->visible(fn (ResponsibilityAssignment $record): bool => $record->status === ResponsibilityAssignmentStatus::Active && $record->assignment_mode === ResponsibilityAssignmentMode::Quantity)
                        ->schema([TextInput::make('quantity')->numeric()->integer()->minValue(1)->required(), Textarea::make('reason')->required()->maxLength(2000)])
                        ->action(fn (ResponsibilityAssignment $record, array $data) => app(ChangeResponsibilityQuantity::class)->handle($record, new ChangeResponsibilityQuantityData((int) $data['quantity'], $data['reason'], (string) Str::uuid()), auth()->user())),
                    Action::make('deactivate')->color('danger')->requiresConfirmation()->authorize(fn (ResponsibilityAssignment $record): bool => auth()->user()->can('deactivate', $record))
                        ->visible(fn (ResponsibilityAssignment $record): bool => $record->status === ResponsibilityAssignmentStatus::Active)
                        ->schema([Textarea::make('reason')->required()->maxLength(2000)])
                        ->action(fn (ResponsibilityAssignment $record, array $data) => app(DeactivateResponsibilityAssignment::class)->handle($record, new DeactivateResponsibilityAssignmentData($data['reason']), auth()->user())),
                ])->icon('heroicon-o-ellipsis-horizontal')->label('Assignment actions')->iconButton()->tooltip('Assignment actions'),
            ])->toolbarActions([
                BulkAction::make('reassignSelected')->label('Reassign selected')->icon('heroicon-o-arrows-right-left')->requiresConfirmation()
                    ->visible(fn (): bool => ($user = auth()->user()) instanceof User && app(ResponsibilityAuthorization::class)->allows($user, ResponsibilityPermission::Reassign))
                    ->authorize(fn (): bool => ($user = auth()->user()) instanceof User && app(ResponsibilityAuthorization::class)->allows($user, ResponsibilityPermission::Reassign))
                    ->modalDescription('Confirm one employee for all selected responsibilities. Scope and eligible stock handover commit atomically; genuine stock restrictions and ambiguous successors remain audited exceptions. Stock transfers require Owner allocation permission.')
                    ->schema([
                        Select::make('employee_id')->label('New responsible employee')->required()->searchable()->options(fn () => Employee::query()->where('status', true)->whereNotNull('user_id')->orderBy('name')->pluck('name', 'id')),
                        Hidden::make('operation_key')->default(fn () => (string) Str::uuid())->required()->uuid(),
                        Textarea::make('reason')->required()->maxLength(2000),
                        Checkbox::make('reviewed')->label('I reviewed the selected assignments and current stock plans')->accepted()->required(),
                    ])
                    ->modalContent(fn (Collection $records) => view('filament.pages.partials.responsibility-stock-batch-plan', ['assignments' => $records]))
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records, array $data, $livewire): void {
                        try {
                            app(ResponsibilityStockTransitionService::class)->transferBatch($records, (int) $data['employee_id'], $data['reason'], $data['operation_key'], [], auth()->user(), automaticHandover: true);
                        } catch (ValidationException|InvalidResponsibilityScopeException|DuplicateActiveResponsibilityException $exception) {
                            ResponsibilityWorkspaceActions::reject($exception, $livewire, 'Selected responsibilities were not reassigned');
                        }
                        Notification::make()->success()->title('Selected responsibilities reassigned')->send();
                    }),
                BulkAction::make('deactivateSelected')
                    ->label('Deactivate Selected')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Deactivate selected Responsibility Assignments')
                    ->modalDescription('All selected assignments will be validated together. If any assignment is blocked, none will be deactivated.')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(2000),
                    ])
                    ->visible(fn (): bool => ($user = auth()->user()) instanceof User
                    && app(ResponsibilityAuthorization::class)->allows($user, ResponsibilityPermission::Deactivate))
                    ->authorize(fn (): bool => ($user = auth()->user()) instanceof User
                    && app(ResponsibilityAuthorization::class)->allows($user, ResponsibilityPermission::Deactivate))
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records, array $data): void {
                        $user = auth()->user();
                        abort_unless($user instanceof User, 403);

                        app(DeactivateResponsibilityAssignments::class)->handle(
                            $records,
                            new DeactivateResponsibilityAssignmentData($data['reason']),
                            $user,
                        );
                    }),
            ])
            ->checkIfRecordIsSelectableUsing(fn (ResponsibilityAssignment $record): bool => $record->status === ResponsibilityAssignmentStatus::Active
                && (auth()->user()?->can('deactivate', $record) === true || auth()->user()?->can('transfer', $record) === true))
            ->emptyStateHeading('No Responsibility Assignments found for the selected filters.');
    }

    private static function scopeChangeData(array $data, ?string $reason = null, ?string $idempotencyKey = null): ChangeResponsibilityScopeBatchData
    {
        return new ChangeResponsibilityScopeBatchData(new ChangeResponsibilityScopeData(
            employeeId: (int) ($data['employee_id'] ?? 0),
            brandId: self::nullableId($data['brand_id'] ?? null),
            productId: self::nullableId($data['product_id'] ?? null),
            categoryId: null,
            condition: self::condition($data['condition'] ?? null),
            warehouseId: self::nullableId($data['warehouse_id'] ?? null),
            platformId: self::nullableId($data['platform_id'] ?? null),
            assignStockByDefault: (bool) ($data['assign_stock_by_default'] ?? false),
            reason: $reason ?? (string) ($data['reason'] ?? ''),
            idempotencyKey: $idempotencyKey ?? (string) ($data['idempotency_key'] ?? ''),
        ), $data['category_ids'] ?? []);
    }

    private static function nullableId(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private static function condition(mixed $value): ?ProductCondition
    {
        if ($value === null || $value === '') {
            return null;
        }

        return ProductCondition::tryFrom((string) $value)
            ?? throw ValidationException::withMessages(['condition' => 'Select a valid Product Condition.']);
    }

    private static function describeScope(ResponsibilityAssignment $record): string
    {
        return collect([
            $record->employee?->name,
            $record->brandScope?->brand?->name ? 'Brand '.$record->brandScope->brand->name : null,
            $record->productScope?->product?->sku,
            $record->categoryScope?->category?->name ? 'Category '.$record->categoryScope->category->name : null,
            $record->conditionScope?->product_condition?->label() ? 'Condition '.$record->conditionScope->product_condition->label() : null,
            $record->warehouseScope?->warehouse?->name ? 'Warehouse '.$record->warehouseScope->warehouse->name : null,
            $record->platformScope?->platform?->name ? 'Platform '.$record->platformScope->platform->name : null,
            'Default stock: '.($record->assign_stock_by_default ? 'Yes' : 'No'),
        ])->filter()->implode(' Â· ');
    }
}
