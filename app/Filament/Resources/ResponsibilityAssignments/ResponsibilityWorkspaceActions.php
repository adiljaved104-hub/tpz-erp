<?php

namespace App\Filament\Resources\ResponsibilityAssignments;

use App\Enums\EmployeeRole;
use App\Exceptions\DuplicateActiveResponsibilityException;
use App\Exceptions\InvalidResponsibilityScopeException;
use App\Models\Employee;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationTransitionLine;
use App\Models\Product;
use App\Models\User;
use App\Services\Responsibilities\EmployeeStockOwnershipReadService;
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
        return Action::make('reconcileStock')->label('Review stock handover')->icon('heroicon-o-arrows-right-left')->color('gray')
            ->visible(fn (): bool => auth()->user()?->employee?->role === EmployeeRole::Owner)
            ->authorize(function (): bool {
                $actor = auth()->user();
                if (! $actor instanceof User) {
                    return false;
                }

                return app(ResponsibilityStockReconciliationService::class)->allows($actor);
            })
            ->modalHeading('Review remaining stock ownership')->modalWidth('6xl')
            ->modalDescription('Eligible stock across all warehouses follows its unique current successor when confirmed. Review only ambiguous successors below. Restricted stock stays recorded with its holder. Physical quantities, reservations and history remain unchanged.')
            ->schema([
                Select::make('employee_id')->label('Current stock holder')->required()->searchable()->live()
                    ->options(fn () => Employee::query()->whereIn('id', InventoryAllocationAccount::query()->select('employee_id')->where('type', 'employee')->where(fn ($q) => $q->whereHas('balances', fn ($q) => $q->where('allocated_quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))->orWhereIn('id', InventoryAllocationTransitionLine::query()->select('account_id')->where('remaining_quantity', '>', 0))))->orderBy('name')->get(['id', 'name', 'status'])->mapWithKeys(fn ($employee) => [$employee->id => $employee->name.($employee->status ? '' : ' (Inactive)')]))
                    ->afterStateUpdated(function ($state, Set $set): void {
                        $plan = $state ? app(ResponsibilityStockReconciliationService::class)->preview((int) $state, auth()->user(), allWarehouses: true) : [];
                        $set('stock_plan', $plan);
                        $set('product_names', Product::query()->whereIn('id', array_column($plan, 'product_id'))->pluck('name', 'id')->all());
                        $set('rows', collect($plan)->filter(fn ($row) => $row['blocked'] === [] && (count($row['destinations']) > 1 || $row['source_still_authorized']))
                            ->map(fn ($row) => ['balance_id' => $row['balance_id'], 'employee_id' => null])->values()->all());
                        $set('reviewed', false);
                        $set('operation_key', (string) Str::uuid());
                    }),
                Placeholder::make('held_warning')->label('Existing transfer holds')->content(function (Get $get): string {
                    $employee = $get('employee_id') ? Employee::find($get('employee_id')) : null;
                    $summary = $employee ? app(EmployeeStockOwnershipReadService::class)->summary($employee, auth()->user()) : null;

                    return $summary && $summary['held'] > 0 ? $summary['held'].' units remain in an existing transfer lifecycle. These are excluded and are not recreated as available stock.' : 'No additional transfer-held custody.';
                }),
                Hidden::make('stock_plan')->default([]),
                Hidden::make('product_names')->default([])->dehydrated(false),
                Hidden::make('operation_key')->default(fn () => (string) Str::uuid())->required()->uuid(),
                Placeholder::make('plan_summary')->hiddenLabel()->content(fn (Get $get) => view('filament.pages.partials.responsibility-handover-summary', [
                    'plan' => $get('stock_plan') ?? [],
                    'productNames' => $get('product_names') ?? [],
                ])),
                Repeater::make('rows')->label('Owner exceptions - choose only where needed')->addable(false)->deletable(false)->reorderable(false)->columns(2)
                    ->visible(fn (Get $get): bool => count($get('rows') ?? []) > 0)
                    ->schema([
                        Hidden::make('balance_id')->required()->rules(['integer']),
                        Placeholder::make('stock')->label('Stock exception')->content(function (Get $get): string {
                            $row = collect($get('../../stock_plan') ?? [])->firstWhere('balance_id', (int) $get('balance_id'));

                            if (! $row) {
                                return 'No stock preview';
                            }
                            $productName = ($get('../../product_names') ?? [])[$row['product_id']] ?? null;

                            return ($productName ? $productName.' - ' : '').$row['sku'].' - '.$row['warehouse'].' - '.$row['quantity'].' units - '.($row['source_still_authorized'] ? 'Current holder still has scope' : 'Multiple eligible successors');
                        }),
                        Select::make('employee_id')->label('Transfer to - leave blank to exclude')->searchable()->nullable()
                            ->options(function (Get $get): array {
                                $row = collect($get('../../stock_plan') ?? [])->firstWhere('balance_id', (int) $get('balance_id'));

                                return $row && $row['blocked'] === [] ? collect($row['destinations'])->mapWithKeys(fn ($target) => [$target['employee_id'] => $target['name'].' - Allocation '.$target['allocated_before'].' -> '.($target['allocated_before'] + $row['quantity'])])->all() : [];
                            }),
                    ]),
                Textarea::make('reason')->required()->maxLength(2000),
                Checkbox::make('reviewed')->label('I reviewed each selected source, destination and unchanged physical/reserved stock')->accepted()->required(),
            ])
            ->modalSubmitActionLabel('Confirm reviewed allocation transfers')
            ->action(function (array $data, $livewire): void {
                try {
                    $targets = app(ResponsibilityStockReconciliationService::class)->suggestedTargets($data['stock_plan']);
                    $explicit = [];
                    foreach ($data['rows'] ?? [] as $row) {
                        if (! empty($row['employee_id'])) {
                            if (isset($explicit[(int) $row['balance_id']])) {
                                throw ValidationException::withMessages(['rows' => 'A source row may only be selected once.']);
                            }
                            $targets[(int) $row['balance_id']] = (int) $row['employee_id'];
                            $explicit[(int) $row['balance_id']] = true;
                        }
                    }
                    app(ResponsibilityStockReconciliationService::class)->reconcile((int) $data['employee_id'], $targets, $data['stock_plan'], $data['reason'], $data['operation_key'], auth()->user(), allWarehouses: true);
                } catch (ValidationException $exception) {
                    self::reject($exception, $livewire, 'Stock reconciliation was not applied');
                }
                Notification::make()->success()->title('Reviewed stock allocations reconciled')->body('Allocation custody updated once. Physical quantities, reservations and responsibility history are unchanged.')->send();
            });
    }
}
