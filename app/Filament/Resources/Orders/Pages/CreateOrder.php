<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Actions\Orders\SaveAsShippedOrder;
use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Enums\OrderPermission;
use App\Exceptions\InvalidOrderTransitionException;
use App\Exceptions\InventoryInvariantException;
use App\Filament\Pages\Inventory\RenewedQcWorkQueue;
use App\Filament\Resources\InventoryReservations\InventoryReservationResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Models\User;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Orders\OrderService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateOrder extends CreateRecord
{
    protected static string $resource = OrderResource::class;

    protected static bool $canCreateAnother = false;

    public bool $shipDirectly = false;

    #[Locked]
    public bool $qcOverrideCreation = false;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $dto = new SaveAndReserveOrderData(
                warehouseId: (int) $data['warehouse_id'],
                platformId: filled($data['marketplace_platform_id'] ?? null) ? (int) $data['marketplace_platform_id'] : null,
                externalOrderNumber: $data['external_order_number'] ?? null,
                orderDate: (string) $data['order_date'],
                handledByEmployeeId: filled($data['handled_by_employee_id'] ?? null) ? (int) $data['handled_by_employee_id'] : null,
                notes: $data['notes'] ?? null,
                items: array_map(fn (array $item): OrderItemData => new OrderItemData(
                    productId: (int) $item['product_id'],
                    quantity: (int) $item['quantity'],
                    sellingPrice: (string) $item['selling_price'],
                    discountTotal: (string) ($item['discount_total'] ?? '0.00'),
                    vatRate: (string) ($item['vat_rate'] ?? '0.0000'),
                    notes: $item['notes'] ?? null,
                    salesConfigurationId: filled($item['sales_configuration_id'] ?? null) ? (int) $item['sales_configuration_id'] : null,
                    upgradeRecipeId: filled($item['upgrade_recipe_id'] ?? null) ? (int) $item['upgrade_recipe_id'] : null,
                    allocationSources: $this->shipDirectly ? self::allocationSources($item['allocation_sources'] ?? []) : null,
                    invoiceDescription: $item['invoice_description'] ?? null,
                ), array_values($data['items'])),
                idempotencyKey: (string) $data['idempotency_key'],
                invoiceCustomerName: $data['invoice_customer_name'] ?? null,
                invoiceCustomerAddress: $data['invoice_customer_address'] ?? null,
                invoiceCustomerTrn: $data['invoice_customer_trn'] ?? null,
            );

            OrderForm::validateCreationStockSources($dto, auth()->user(), $this->shipDirectly);

            if ($this->qcOverrideCreation) {
                return app(OrderService::class)->saveAndDirectShipRenewed($dto, auth()->user(), (string) ($data['qc_override_reason'] ?? ''), (bool) ($data['confirm_qc_override'] ?? false));
            }

            if ($this->shipDirectly) {
                if (OrderForm::containsRenewed($data['items'])) {
                    throw ValidationException::withMessages(['items' => 'Use Stock Reservations and QC Pending Dispatch for renewed products.']);
                }
                if (! ($data['confirm_physical_shipment'] ?? false)) {
                    throw ValidationException::withMessages(['confirm_physical_shipment' => 'Confirm physical shipment before saving.']);
                }

                return app(SaveAsShippedOrder::class)->handle($dto, auth()->user());
            }
            throw ValidationException::withMessages(['items' => 'Use Stock Reservations for orders awaiting QC.']);
        } catch (ValidationException $exception) {
            OrderForm::surfaceCreationValidation($this, $this->form, $exception);

            throw (new Halt)->rollBackDatabaseTransaction();
        } catch (InvalidOrderTransitionException|InventoryInvariantException $exception) {
            OrderForm::surfaceCreationValidation($this, $this->form, ValidationException::withMessages(['items' => $exception->getMessage()]));

            throw (new Halt)->rollBackDatabaseTransaction();
        }
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('saveDirectShipQcOverride')->label('Save as Shipped (QC Override)')->color('warning')
                ->requiresConfirmation()->modalDescription('This waives QC assignment and QR scanning and deducts physical stock. Failed/rework QC and all stock and responsibility safeguards remain enforced. Enter a reason and confirm shipment in the form. Configured marketplace invoices may be issued separately after shipment. No bank receipt or accounting posting is created.')
                ->visible(fn (): bool => OrderForm::eligibleQcOverride((array) $this->form->getRawState(), auth()->user()))
                ->action(function (): void {
                    $this->shipDirectly = true;
                    $this->qcOverrideCreation = true;
                    parent::create();
                }),
            Action::make('saveAsShipped')
                ->label('Save as Shipped')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription('Use this only when all Products have already physically left the Warehouse.')
                ->visible(fn (): bool => $this->canFulfill() && ! OrderForm::containsRenewed($this->form->getRawState()['items'] ?? []))
                ->action(fn () => $this->createShipped()),
            Action::make('stockReservations')->label('Stock Reservations')->url(InventoryReservationResource::getUrl())
                ->visible(fn (): bool => OrderForm::containsRenewed($this->form->getRawState()['items'] ?? []) && InventoryReservationResource::canViewAny()),
            Action::make('qcDispatch')->label('QC Pending Dispatch')->url(RenewedQcWorkQueue::getUrl())
                ->visible(fn (): bool => OrderForm::containsRenewed($this->form->getRawState()['items'] ?? []) && RenewedQcWorkQueue::canAccess()),
            $this->getCancelFormAction(),
        ];
    }

    protected function createShipped(): void
    {
        $this->shipDirectly = true;
        $this->qcOverrideCreation = false;
        parent::create();
    }

    public function create(bool $another = false): void
    {
        $this->shipDirectly = true;
        $this->qcOverrideCreation = false;
        parent::create($another);
    }

    protected function getCreatedNotification(): ?Notification
    {
        return parent::getCreatedNotification()?->body($this->record->reference);
    }

    private function canFulfill(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(OrderAuthorization::class)->allows($user, OrderPermission::Fulfill);
    }

    /** @param array<int|string, array{account_id?:mixed,quantity?:mixed}> $rows
     * @return array<int, int>|null
     */
    private static function allocationSources(array $rows): ?array
    {
        $sources = collect($rows)
            ->filter(fn ($row): bool => is_array($row) && filled($row['account_id'] ?? null) && (int) ($row['quantity'] ?? 0) > 0)
            ->mapWithKeys(fn (array $row): array => [(int) $row['account_id'] => (int) $row['quantity']])
            ->all();

        return $sources === [] ? null : $sources;
    }
}
