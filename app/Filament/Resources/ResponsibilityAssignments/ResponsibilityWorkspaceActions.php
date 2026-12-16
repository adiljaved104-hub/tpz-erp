<?php

namespace App\Filament\Resources\ResponsibilityAssignments;

use App\Enums\EmployeeRole;
use App\Exceptions\DuplicateActiveResponsibilityException;
use App\Exceptions\InvalidResponsibilityScopeException;
use App\Models\Employee;
use App\Models\InventoryAllocationAccount;
use App\Models\User;
use App\Services\Responsibilities\ResponsibilityStockReconciliationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ResponsibilityWorkspaceActions
{
    public static function reject(ValidationException|InvalidResponsibilityScopeException|DuplicateActiveResponsibilityException $exception, $livewire, string $title): never
    {
        $errors = $exception instanceof ValidationException ? $exception->errors() : ['assignments' => [$exception->getMessage()]];
        Notification::make()->danger()->title($title)->body(collect($errors)->flatten()->join(' '))->send();
        $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
        throw ValidationException::withMessages(collect($errors)->mapWithKeys(fn (array $messages, string $key): array => ["{$path}.{$key}" => $messages])->all());
    }

    public static function reconcile(): Action
    {
        return Action::make('reconcileStock')->label('Stock ownership / Reconciliation')->icon('heroicon-o-arrows-right-left')->color('gray')
            ->visible(fn (): bool => auth()->user()?->employee?->role === EmployeeRole::Owner)
            ->authorize(function (): bool {
                $actor = auth()->user();
                if (! $actor instanceof User) {
                    return false;
                }

                return app(ResponsibilityStockReconciliationService::class)->allows($actor);
            })
            ->modalHeading('Review remaining stock ownership')->modalWidth('6xl')
            ->modalDescription('Review existing employee custody after a scope change. Each selected destination must have current operational responsibility. Ended assignments remain historical; no scope, physical stock or reservation changes are made. Marketplace, reserved, QC, damaged and held stock stays blocked.')
            ->schema([
                Select::make('employee_id')->label('Current stock holder')->required()->searchable()->live()
                    ->options(fn () => Employee::query()->whereIn('id', InventoryAllocationAccount::query()->select('employee_id')->where('type', 'employee')->whereHas('balances', fn ($q) => $q->where('allocated_quantity', '>', 0)->orWhere('reserved_quantity', '>', 0)))->orderBy('name')->get(['id', 'name', 'status'])->mapWithKeys(fn ($employee) => [$employee->id => $employee->name.($employee->status ? '' : ' (Inactive)')]))
                    ->afterStateUpdated(function ($state, Set $set): void {
                        $plan = $state ? app(ResponsibilityStockReconciliationService::class)->preview((int) $state, auth()->user()) : [];
                        $set('stock_plan', $plan);
                        $set('rows', array_map(fn ($row) => ['balance_id' => $row['balance_id'], 'employee_id' => null], $plan));
                        $set('reviewed', false);
                        $set('operation_key', (string) Str::uuid());
                    }),
                Hidden::make('stock_plan')->default([]),
                Hidden::make('operation_key')->default(fn () => (string) Str::uuid())->required()->uuid(),
                Placeholder::make('plan_summary')->label('Selection rules')->content('Leave a destination blank to exclude a row. No successor is selected automatically. All selected rows transfer atomically; any changed snapshot or authority blocks the batch.'),
                Repeater::make('rows')->label('Current allocations')->addable(false)->deletable(false)->reorderable(false)->columns(1)
                    ->schema([
                        Hidden::make('balance_id')->required()->rules(['integer']),
                        Placeholder::make('stock')->label('Stock')->content(function (Get $get): string {
                            $row = collect($get('../../stock_plan') ?? [])->firstWhere('balance_id', (int) $get('balance_id'));

                            return $row ? $row['sku'].' · '.$row['warehouse'].' · Allocated '.$row['quantity'].' / Reserved '.$row['reserved'].($row['source_employee_active'] ? '' : ' · Inactive employee — recorded custody remains').' · '.(implode('; ', $row['blocked']) ?: 'Available for explicit review') : 'No stock preview';
                        }),
                        Select::make('employee_id')->label('Transfer to — leave blank to exclude')->searchable()->nullable()
                            ->options(function (Get $get): array {
                                $row = collect($get('../../stock_plan') ?? [])->firstWhere('balance_id', (int) $get('balance_id'));

                                return $row && $row['blocked'] === [] ? collect($row['destinations'])->mapWithKeys(fn ($target) => [$target['employee_id'] => $target['name'].' · Allocation '.$target['allocated_before'].' → '.($target['allocated_before'] + $row['quantity'])])->all() : [];
                            }),
                    ]),
                Textarea::make('reason')->required()->maxLength(2000),
                Checkbox::make('reviewed')->label('I reviewed each selected source, destination and unchanged physical/reserved stock')->accepted()->required(),
            ])
            ->modalSubmitActionLabel('Confirm reviewed allocation transfers')
            ->action(function (array $data, $livewire): void {
                try {
                    $targets = [];
                    foreach ($data['rows'] ?? [] as $row) {
                        if (! empty($row['employee_id'])) {
                            if (isset($targets[(int) $row['balance_id']])) {
                                throw ValidationException::withMessages(['rows' => 'A source row may only be selected once.']);
                            }
                            $targets[(int) $row['balance_id']] = (int) $row['employee_id'];
                        }
                    }
                    app(ResponsibilityStockReconciliationService::class)->reconcile((int) $data['employee_id'], $targets, $data['stock_plan'], $data['reason'], $data['operation_key'], auth()->user());
                } catch (ValidationException $exception) {
                    self::reject($exception, $livewire, 'Stock reconciliation was not applied');
                }
                Notification::make()->success()->title('Reviewed stock allocations reconciled')->body('Allocation custody updated once. Physical quantities, reservations and responsibility history are unchanged.')->send();
            });
    }
}
