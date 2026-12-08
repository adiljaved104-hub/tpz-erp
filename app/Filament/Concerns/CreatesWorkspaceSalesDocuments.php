<?php

namespace App\Filament\Concerns;

use App\Filament\Pages\SalesWorkspace;
use App\Filament\Resources\TaxInvoices\TaxInvoiceResource;
use App\Filament\Resources\WebSalesOrders\Pages\CreateWebSalesOrder;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;
use App\Filament\Widgets\ErpDashboardOverview;
use App\Models\Order;
use App\Models\TaxInvoice;
use App\Services\Invoices\TaxInvoiceDocumentService;
use App\Services\Invoices\TaxInvoiceService;
use App\Services\Navigation\WorkspaceDestination;
use App\Services\Orders\WebSalesService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

trait CreatesWorkspaceSalesDocuments
{
    public function createWorkspaceWebSaleAction(): Action
    {
        return Action::make('createWorkspaceWebSale')
            ->label('Create Web Sale')
            ->modalHeading('Create Web Sale')
            ->modalWidth('4xl')
            ->extraModalWindowAttributes(['class' => 'tpz-sales-entry-modal'])
            ->modalSubmitActionLabel('Save & Confirm')
            ->model(Order::class)
            ->visible(fn (): bool => static::canAccess() && WebSalesOrderResource::canCreate())
            ->authorize(fn (): bool => static::canAccess() && WebSalesOrderResource::canCreate())
            ->schema(fn (Schema $schema): Schema => WebSalesOrderResource::form($schema))
            ->action(function (array $data): void {
                abort_unless(static::canAccess() && WebSalesOrderResource::canCreate(), 403);
                try {
                    $order = app(WebSalesService::class)->createConfirmed(
                        CreateWebSalesOrder::makeOrderData($data),
                        auth()->user(),
                    );
                } catch (ValidationException $exception) {
                    throw $exception;
                } catch (\Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title('Web Sale could not be saved')
                        ->body('Please review the form and try again.')->send();

                    throw new Halt;
                }

                if ($this instanceof SalesWorkspace) {
                    $this->activeTab = 'webSales';
                    $this->resetPage('web-sales-page');
                } else {
                    $this->dispatch('workspace-records-updated');
                }
                Notification::make()->success()->title('Web Sale confirmed')
                    ->body('Order '.$order->reference.' created.')->send();
                if ($this instanceof ErpDashboardOverview) {
                    $this->redirect(app(WorkspaceDestination::class)->forUrl(WebSalesOrderResource::getUrl(), $order->getKey()));
                }
            });
    }

    public function createWorkspaceTaxInvoiceAction(): Action
    {
        return Action::make('createWorkspaceTaxInvoice')
            ->label('Create Tax Invoice')
            ->modalHeading('Create Tax Invoice')
            ->modalDescription('Enter VAT-inclusive prices. VAT and totals are calculated automatically; the invoice number is assigned when saved.')
            ->modalWidth('6xl')
            ->extraModalWindowAttributes(['class' => 'tpz-tax-invoice-modal'])
            ->modalSubmitAction(false)
            ->extraModalFooterActions(fn (Action $action): array => [
                $action->makeModalSubmitAction('saveDownloadAndNew', arguments: ['downloadAndNew' => true])
                    ->label('Save, Download & New')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('primary'),
                $action->makeModalSubmitAction('saveInvoice', arguments: ['downloadAndNew' => false])
                    ->label('Save Invoice')
                    ->icon('heroicon-o-check')
                    ->color('gray'),
            ])
            ->model(TaxInvoice::class)
            ->visible(fn (): bool => static::canAccess() && TaxInvoiceResource::canCreate())
            ->authorize(fn (): bool => static::canAccess() && TaxInvoiceResource::canCreate())
            ->schema(fn (Schema $schema): Schema => TaxInvoiceResource::workspaceForm($schema))
            ->action(function (array $data, array $arguments): ?StreamedResponse {
                abort_unless(static::canAccess() && TaxInvoiceResource::canCreate(), 403);

                try {
                    $invoice = app(TaxInvoiceService::class)->create($data, auth()->user());
                } catch (ValidationException $exception) {
                    throw $exception;
                } catch (\Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title('Invoice could not be created')
                        ->body('Please review the form and try again.')->send();

                    throw new Halt;
                }

                if (($arguments['downloadAndNew'] ?? false) === false) {
                    Notification::make()->success()->title('Tax Invoice created')
                        ->body("Invoice {$invoice->invoice_number} saved.")->send();

                    if ($this instanceof ErpDashboardOverview) {
                        $this->redirect(app(WorkspaceDestination::class)->forUrl(TaxInvoiceResource::getUrl(), $invoice->getKey()));
                    }

                    return null;
                }

                try {
                    $documents = app(TaxInvoiceDocumentService::class);
                    $pdfContent = $documents->pdf($invoice)->output();
                    $filename = $documents->filename($invoice);
                } catch (\Throwable $exception) {
                    report($exception);
                    Notification::make()->warning()->title('Invoice saved, but PDF download failed')
                        ->body("{$invoice->invoice_number} was created. You can download its PDF from Tax Invoices.")->send();
                    $this->replaceMountedAction('createWorkspaceTaxInvoice');

                    return null;
                }

                Notification::make()->success()->title('Invoice created')
                    ->body("{$invoice->invoice_number} saved. Opening a new Invoice form.")->send();
                // Re-mounting creates a fresh form and idempotency key; no second
                // invoice is posted until the employee submits the next form.
                // Filament may close the mounted action while Livewire handles the
                // streamed PDF response. The workspace listens for this event and
                // explicitly opens a fresh, blank creation modal afterwards.
                $this->dispatch('tpz-tax-invoice-reopen');

                return response()->streamDownload(
                    static function () use ($pdfContent): void {
                        echo $pdfContent;
                    },
                    $filename,
                    ['Content-Type' => 'application/pdf'],
                );
            });
    }
}
