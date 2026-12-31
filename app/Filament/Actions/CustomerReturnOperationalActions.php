<?php

namespace App\Filament\Actions;

use App\Actions\Returns\CancelCustomerReturn;
use App\Actions\Returns\InspectCustomerReturnItem;
use App\Actions\Returns\ReceiveCustomerReturn;
use App\DTOs\Returns\InspectCustomerReturnItemData;
use App\Enums\CustomerReturnStatus;
use App\Exceptions\CustomerReturnException;
use App\Filament\Resources\CustomerReturns\CustomerReturnResource;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnItem;
use App\Services\UserTimezoneResolver;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Str;

/** Shared UI adapters. All receiving/QC/cancellation posting stays in existing actions. */
final class CustomerReturnOperationalActions
{
    /** @param Closure(Action): CustomerReturn $record
     * @return list<Action>
     */
    public static function make(Closure $record): array
    {
        $receive = fn (Action $action): bool => self::allowed($record($action), 'return.receive', CustomerReturnStatus::Draft);
        $inspect = fn (Action $action): bool => self::allowed($record($action), 'return.inspect', CustomerReturnStatus::QcPending)
            && self::remainingItems($record($action)) !== [];
        $cancel = fn (Action $action): bool => self::allowed($record($action), 'return.cancel', CustomerReturnStatus::Draft);

        return [
            Action::make('receive')->label('Receive Return')->color('warning')->requiresConfirmation()
                ->schema([DatePicker::make('received_date')->label('Received Date')->required()
                    ->default(fn (): string => CarbonImmutable::now(app(UserTimezoneResolver::class)->resolve())->toDateString())
                    ->maxDate(fn (): string => CarbonImmutable::now(app(UserTimezoneResolver::class)->resolve())->toDateString())
                    ->helperText('Actual date the return arrived at this company warehouse. Stock is posted now; audit timestamps are preserved.')])
                ->visible($receive)->authorize($receive)
                ->action(fn (Action $action, array $data) => self::run($action, $record($action), 'Cannot receive return',
                    fn () => app(ReceiveCustomerReturn::class)->handle($record($action), auth()->user(), $data['received_date'] ?? null))),
            Action::make('inspect')->label('Continue QC')->color('success')->modalWidth('6xl')
                ->schema([
                    Select::make('item_id')->label('Return Item')->options(fn ($livewire): array => self::remainingItems($record($livewire->getMountedAction())))->required(),
                    TextInput::make('sellable_quantity')->label('Sellable Qty')->integer()->minValue(0)->default(0)->required(),
                    TextInput::make('damaged_quantity')->label('Damaged Qty')->integer()->minValue(0)->default(0)->live()->required(),
                    Select::make('problem_type')->label('Recorded problem')->options([
                        'damaged' => 'Damaged', 'defective' => 'Defective',
                        'missing_accessories' => 'Missing Accessories', 'other' => 'Other',
                    ])->visible(fn (Get $get): bool => (int) $get('damaged_quantity') > 0),
                    Textarea::make('notes')->label('QC remarks')->maxLength(2000),
                ])->visible($inspect)->authorize($inspect)
                ->action(fn (Action $action, array $data) => self::run($action, $record($action), 'Cannot inspect return', function () use ($action, $record, $data): void {
                    $return = $record($action);
                    if (! array_key_exists((int) $data['item_id'], self::remainingItems($return))) {
                        throw new CustomerReturnException('This item has no ordinary QC quantity remaining.');
                    }
                    app(InspectCustomerReturnItem::class)->handle(CustomerReturnItem::findOrFail($data['item_id']),
                        new InspectCustomerReturnItemData((int) $data['sellable_quantity'], (int) $data['damaged_quantity'],
                            (string) Str::uuid(), $data['notes'] ?? null, $data['problem_type'] ?? null), auth()->user());
                })),
            Action::make('cancel')->label('Cancel Draft')->color('danger')->requiresConfirmation()
                ->schema([Textarea::make('reason')->required()->maxLength(2000)])
                ->visible($cancel)->authorize($cancel)
                ->action(fn (Action $action, array $data) => self::run($action, $record($action), 'Cannot cancel return',
                    fn () => app(CancelCustomerReturn::class)->handle($record($action), $data['reason'], auth()->user()))),
        ];
    }

    private static function allowed(CustomerReturn $record, string $permission, CustomerReturnStatus $status): bool
    {
        return $record->status === $status && CustomerReturnResource::canView($record)
            && auth()->user()?->can($permission, $record);
    }

    /** Existing ordinary-QC ceiling: exclude identity/quarantine and unreceived removals. @return array<int, string> */
    private static function remainingItems(CustomerReturn $record): array
    {
        return $record->items()->with('quarantine:id,customer_return_item_id')->get()
            ->filter(function (CustomerReturnItem $item): bool {
                if ($item->quarantine !== null || $item->hasIdentityDiscrepancy()) {
                    return false;
                }
                $ceiling = (int) $item->marketplaceDispositions()->sum('quantity') > 0
                    ? (int) $item->removalItems()->sum('received_quantity') : $item->return_quantity;

                return $ceiling > $item->inspectedQuantity();
            })->mapWithKeys(fn (CustomerReturnItem $item): array => [
                $item->id => "{$item->sku_snapshot} — {$item->product_name_snapshot}",
            ])->all();
    }

    private static function run(Action $action, CustomerReturn $record, string $title, Closure $operation): void
    {
        try {
            $operation();
            $record->refresh();
            Notification::make()->success()->title('Return updated')
                ->body($record->reference.' — '.$record->status->label())->send();
            $action->getLivewire()->dispatch('workspace-records-updated');
        } catch (CustomerReturnException $exception) {
            Notification::make()->danger()->title($title)->body($exception->getMessage())->send();
            throw new Halt;
        }
    }
}
