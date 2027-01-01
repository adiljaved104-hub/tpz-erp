<?php

namespace App\Filament\Resources\CustomerReturns;

use App\Enums\CustomerReturnPermission as Permission;
use App\Exceptions\ReturnRefundException;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Returns\ReturnRefundService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RefundAction
{
    public static function make(string $name, \Closure $resolve): Action
    {
        return Action::make($name)->label('Record Customer Refund')->modalSubmitActionLabel('Confirm record')->modalCancelActionLabel('Refund Later')
            ->visible(function (array $arguments) use ($resolve) {
                $r = $resolve($arguments);
                if (! $r) {
                    return false;
                }
                $auth = app(CustomerReturnAuthorization::class);

                return $auth->allows(auth()->user(), Permission::ViewRefundAmount, $r) && $auth->allows(auth()->user(), Permission::RecordRefund, $r)
                && DB::table('return_refund_assessments')->where('customer_return_id', $r->id)->exists() && ! $r->refund?->warranty_repair_id;
            })
            ->schema(function (array $arguments) use ($resolve) {
                $r = $resolve($arguments);
                if (! $r) {
                    return [];
                }
                $auth = app(CustomerReturnAuthorization::class);
                if (! $auth->allows(auth()->user(), Permission::ViewRefundAmount, $r) || ! $auth->allows(auth()->user(), Permission::RecordRefund, $r)) {
                    return [];
                }
                $cap = DB::table('return_refund_assessments')->where('customer_return_id', $r->id)->value('ceiling');
                $entries = DB::table('return_refund_entries')->where('customer_return_id', $r->id)->get();
                $open = $entries->where('kind', 'report')->whereNotIn('id', $entries->pluck('resolves')->filter());
                $reversible = $entries->whereIn('kind', ['payment', 'external'])->whereNotIn('id', $entries->pluck('reverses')->filter());
                $labels = fn ($rows) => $rows->mapWithKeys(fn ($e) => [$e->id => "#{$e->id} · {$e->effective_date} · AED {$e->amount} · {$e->reference}"])->all();
                $options = $cap === null ? ['approve' => 'Approve refundable ceiling'] : ['payment' => 'Record Refund', 'external' => 'Already Refunded · verified marketplace'];
                $options['report'] = 'Report missing reference to Accounts';
                if ($reversible->isNotEmpty()) {
                    $options['reverse'] = 'Reverse incorrect entry';
                }

                return [
                    Hidden::make('key')->default(fn () => (string) Str::uuid()),
                    Select::make('kind')->label($r->reference.' · '.($cap === null ? 'Assessment required' : 'Approved AED '.$cap.' · recorded AED '.($r->refund?->refund_amount ?? '0.00')))->options($options)->required()->live()->native(false)->helperText('Records only. No payment is issued.'),
                    TextInput::make('ceiling')->label('Approved maximum AED · zero if no refund due')->numeric()->minValue(0)->required()->visible(fn (Get $get) => $get('kind') === 'approve'),
                    Textarea::make('basis')->label('Approval basis · confirm paid amount, discounts and previous credits')->required()->visible(fn (Get $get) => $get('kind') === 'approve'),
                    Select::make('reverses')->label('Entry to reverse')->options($labels($reversible))->required()->visible(fn (Get $get) => $get('kind') === 'reverse'),
                    Select::make('resolves')->label('Related unverified report')->options($labels($open))->visible(fn (Get $get) => $get('kind') === 'external' && $open->isNotEmpty()),
                    TextInput::make('amount')->label('Refund amount AED')->numeric()->required()->visible(fn (Get $get) => in_array($get('kind'), ['report', 'payment', 'external'])),
                    DatePicker::make('date')->label('Effective date')->required()->default(today())->maxDate(today()),
                    Select::make('method')->options(['Bank' => 'Bank', 'Card' => 'Card', 'Cash' => 'Cash', 'Other' => 'Other'])->required()->visible(fn (Get $get) => $get('kind') === 'payment'),
                    TextInput::make('reference')->label('Unique transaction reference')->required()->visible(fn (Get $get) => in_array($get('kind'), ['payment', 'external'])),
                    Checkbox::make('verified')->label('I verified this transaction against the marketplace statement')->accepted()->visible(fn (Get $get) => $get('kind') === 'external'),
                    Textarea::make('note')->label('Notes / reason')->required(fn (Get $get) => in_array($get('kind'), ['reverse', 'report']))->maxLength(2000),
                ];
            })->action(function (array $data, array $arguments, $livewire) use ($resolve, $name) {
                $r = $resolve($arguments);
                try {
                    app(ReturnRefundService::class)->post($r, auth()->user(), $data);
                } catch (ReturnRefundException $e) {
                    Notification::make()->danger()->title('Cannot record refund')->body($e->getMessage())->send();
                    throw new Halt;
                }
                $r->refresh();
                Notification::make()->success()->title(match ($data['kind']) {
                    'report' => 'Reported for review · no payment recorded','approve' => 'Ceiling approved','reverse' => 'Reversal recorded',default => 'Refund recorded'
                })->send();
                $livewire->dispatch('workspace-records-updated');
                if ($data['kind'] === 'approve' && (float) $data['ceiling'] > 0) {
                    $livewire->replaceMountedAction($name, $arguments);
                }
            });
    }
}
