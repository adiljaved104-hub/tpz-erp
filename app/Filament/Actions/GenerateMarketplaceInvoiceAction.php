<?php

namespace App\Filament\Actions;

use App\Models\Order;
use App\Services\Authorization\MarketplaceInvoiceAuthorization;
use App\Services\Invoices\MarketplaceOrderInvoiceService;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Throwable;

class GenerateMarketplaceInvoiceAction
{
    public static function make(): Action
    {
        $resolve = fn (?Order $record, array $arguments): ?Order => $record
            ?? (isset($arguments['orderId']) ? Order::query()->find((int) $arguments['orderId']) : null);

        return Action::make('generateMarketplaceInvoice')->label('Generate Invoice')->icon('heroicon-o-document-plus')
            ->modalHeading('Generate marketplace Tax Invoice')->modalWidth('4xl')->databaseTransaction(false)
            ->modalDescription('Creates one official, stamped, Paid Tax Invoice. Customer name, address, marketplace Order ID and every Product Title are required; Customer TRN is optional. Invoice Date follows the Sales Order date and the original supply date is retained. This does not ship again, deduct stock, record a bank receipt or create an accounting posting.')
            ->visible(function (?Order $record, array $arguments) use ($resolve): bool {
                $order = $resolve($record, $arguments);

                return $order && app(MarketplaceInvoiceAuthorization::class)->allows(auth()->user(), $order)
                    && app(MarketplaceOrderInvoiceService::class)->summary($order, auth()->user())['can_generate'];
            })
            ->fillForm(function (?Order $record, array $arguments) use ($resolve): array {
                $order = $resolve($record, $arguments);
                abort_unless($order, 404);
                $order->refresh()->loadMissing('items');
                app(MarketplaceInvoiceAuthorization::class)->authorize(auth()->user(), $order);

                return [
                    'invoice_customer_name' => $order->invoice_customer_name,
                    'invoice_customer_address' => $order->invoice_customer_address,
                    'invoice_customer_trn' => $order->invoice_customer_trn,
                    'items' => $order->items->map(fn ($item): array => ['id' => $item->id, 'product' => $item->product_name,
                        'invoice_description' => $item->invoice_description])->all(),
                ];
            })
            ->schema([
                TextInput::make('invoice_customer_name')->label('Customer Name')->required()->maxLength(255),
                Textarea::make('invoice_customer_address')->label('Customer Address')->required()->maxLength(2000)->rows(2),
                TextInput::make('invoice_customer_trn')->label('Customer TRN Number')->rules(['nullable', 'string', 'regex:/^[0-9]{15}$/'])->maxLength(15),
                Repeater::make('items')->schema([
                    Hidden::make('id')->required(),
                    TextInput::make('product')->label('Product')->disabled()->dehydrated(false),
                    Textarea::make('invoice_description')->label('Product Title for Tax Invoice')->required()->maxLength(2000)->rows(2),
                ])->addable(false)->deletable(false)->reorderable(false),
            ])
            ->action(function (array $data, ?Order $record, array $arguments, Action $action) use ($resolve): void {
                $order = $resolve($record, $arguments);
                abort_unless($order, 404);
                try {
                    $invoice = app(MarketplaceOrderInvoiceService::class)->generate($order, auth()->user(), $data);
                    Notification::make()->success()->title('Tax Invoice generated')->body($invoice->invoice_number)->send();
                } catch (ValidationException $e) {
                    Notification::make()->warning()->title('Invoice details need attention')
                        ->body(collect($e->errors())->flatten()->unique()->implode(' '))->send();
                    throw $e;
                } catch (AuthorizationException $e) {
                    throw $e;
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->danger()->title('Invoice could not be generated')->body('Shipment remains completed. Refresh the Order and retry the Invoice action.')->send();
                    $action->halt();
                }
            });
    }
}
