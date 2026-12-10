<?php

namespace App\Filament\Resources\WebSalesOrders\Pages;

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\WebSalesOrderData;
use App\Enums\OrderPermission;
use App\Enums\ProductCondition;
use App\Enums\WebSalesChannel;
use App\Enums\WebSalesDeliveryType;
use App\Filament\Pages\Inventory\RenewedQcWorkQueue;
use App\Filament\Resources\InventoryReservations\InventoryReservationResource;
use App\Filament\Resources\WebSalesOrders\Schemas\WebSalesOrderForm;
use App\Filament\Resources\WebSalesOrders\WebSalesOrderResource;
use App\Models\User;
use App\Services\Authorization\OrderAuthorization;
use App\Services\Orders\WebSalesService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateWebSalesOrder extends CreateRecord
{
    protected static string $resource = WebSalesOrderResource::class;

    protected static bool $canCreateAnother = false;

    public bool $completeDirectly = false;

    #[Locked]
    public bool $qcOverrideCreation = false;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $dto = self::makeOrderData($data);

            if ($this->qcOverrideCreation) {
                return app(WebSalesService::class)->createAndDirectShipRenewed($dto, auth()->user(), (string) ($data['qc_override_reason'] ?? ''), (bool) ($data['confirm_qc_override'] ?? false));
            }

            return $this->completeDirectly
                ? app(WebSalesService::class)->completeSale($dto, auth()->user())
                : app(WebSalesService::class)->createConfirmed($dto, auth()->user());
        } catch (ValidationException $exception) {
            $itemKeys = array_keys($this->form->getRawState()['items'] ?? []);
            foreach ($exception->errors() as $key => $messages) {
                foreach ($messages as $message) {
                    $this->addError($this->visibleErrorPath($key, $itemKeys), $message);
                }
            }
            $this->dispatch('form-validation-error', livewireId: $this->getId());
            Notification::make()->danger()->title('Web Sale could not be saved')->body(collect($exception->errors())->flatten()->unique()->join(' '))->send();
            throw (new Halt)->rollBackDatabaseTransaction();
        }
    }

    /**
     * Shared with the Sales Workspace modal so the two entry points create
     * exactly the same Web Sales payload and retain one service workflow.
     *
     * @param  array<string, mixed>  $data
     */
    public static function makeOrderData(array $data): WebSalesOrderData
    {
        return new WebSalesOrderData(
            customerName: (string) $data['customer_name'],
            customerPhone: (string) $data['customer_phone'],
            customerAddress: $data['customer_address'] ?? null,
            customerTrn: $data['invoice_customer_trn'] ?? null,
            channel: $data['web_sales_channel'] instanceof WebSalesChannel
                ? $data['web_sales_channel']
                : WebSalesChannel::from($data['web_sales_channel']),
            deliveryType: $data['delivery_type'] instanceof WebSalesDeliveryType
                ? $data['delivery_type']
                : WebSalesDeliveryType::from($data['delivery_type']),
            courierName: $data['courier_name'] ?? null,
            trackingNumber: $data['tracking_number'] ?? null,
            items: array_map(fn (array $item): OrderItemData => new OrderItemData(
                productId: (int) ($item['product_id'] ?? 0), quantity: (int) $item['quantity'], sellingPrice: (string) $item['selling_price'],
                salesConfigurationId: filled($item['sales_configuration_id'] ?? null) ? (int) $item['sales_configuration_id'] : null,
                upgradeRecipeId: filled($item['upgrade_recipe_id'] ?? null) ? (int) $item['upgrade_recipe_id'] : null,
                allocationSources: self::allocationSources($item['allocation_sources'] ?? []),
                sourceType: (string) ($item['source_type'] ?? 'existing_product'),
                manualDescription: $item['manual_description'] ?? null,
                manualBrand: $item['manual_brand'] ?? null,
                manualCategory: $item['manual_category'] ?? null,
                manualModel: $item['manual_model'] ?? null,
                manualCondition: self::manualCondition($item['manual_condition'] ?? null),
                supplierId: filled($item['supplier_id'] ?? null) ? (int) $item['supplier_id'] : null,
                supplierName: filled($item['supplier_name'] ?? null) ? trim((string) $item['supplier_name']) : null,
                sourceMode: (string) ($item['source_mode'] ?? 'warehouse_receipt'),
                actualUnitCost: $item['actual_unit_cost'] ?? null,
                purchaseCurrency: $item['purchase_currency'] ?? null,
                purchasedOn: $item['purchased_on'] ?? null,
            ), array_values($data['items'])),
            idempotencyKey: (string) $data['idempotency_key'],
            notes: $data['notes'] ?? null,
        );
    }

    private static function manualCondition(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Filament enum options dehydrate to enum instances; legacy callers
        // supply backed strings. Keep the DTO strict and reject invalid input.
        $condition = $value instanceof ProductCondition
            ? $value
            : (is_string($value) ? ProductCondition::tryFrom($value) : null);

        if ($condition === null) {
            throw ValidationException::withMessages(['items' => 'Select a valid product condition.']);
        }

        return $condition->value;
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Save & Confirm');
    }

    protected function getFormActions(): array
    {
        return [
            $this->getCreateFormAction(),
            Action::make('saveDirectShipQcOverride')->label('Save as Shipped (QC Override)')->color('warning')->requiresConfirmation()
                ->modalDescription('Waive QC assignment and QR scanning and post physical shipment. Stock ownership and QC failure safeguards remain enforced.')
                ->visible(fn (): bool => WebSalesOrderForm::eligibleQcOverride((array) $this->form->getRawState(), auth()->user()))
                ->action(function (): void {
                    $this->qcOverrideCreation = true;
                    parent::create();
                }),
            Action::make('completeSale')->label('Complete Sale')->color('success')->requiresConfirmation()
                ->modalDescription('For Walk-in + Shop Pickup only. This immediately fulfils the sale from Main Warehouse.')
                ->visible(fn (): bool => $this->canFulfill() && ! WebSalesOrderForm::containsRenewed($this->form->getRawState()['items'] ?? []))->action(fn () => $this->createCompleted()),
            Action::make('stockReservations')->label('Stock Reservations')->url(InventoryReservationResource::getUrl())
                ->visible(fn (): bool => WebSalesOrderForm::containsRenewed($this->form->getRawState()['items'] ?? []) && InventoryReservationResource::canViewAny()),
            Action::make('qcDispatch')->label('QC Pending Dispatch')->url(RenewedQcWorkQueue::getUrl())
                ->visible(fn (): bool => WebSalesOrderForm::containsRenewed($this->form->getRawState()['items'] ?? []) && RenewedQcWorkQueue::canAccess()),
            $this->getCancelFormAction(),
        ];
    }

    public function create(bool $another = false): void
    {
        $this->completeDirectly = false;
        $this->qcOverrideCreation = false;
        parent::create($another);
    }

    private function createCompleted(): void
    {
        $this->completeDirectly = true;
        $this->qcOverrideCreation = false;
        parent::create();
    }

    private function canFulfill(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(OrderAuthorization::class)->allows($user, OrderPermission::Fulfill);
    }

    /** @param array<int, int|string> $itemKeys */
    private function visibleErrorPath(string $key, array $itemKeys): string
    {
        if (in_array($key, ['reason', 'confirmed'], true)) {
            return $key === 'reason' ? 'data.qc_override_reason' : 'data.confirm_qc_override';
        }
        if (preg_match('/^items\.(\d+)\.(product_id|quantity|selling_price|allocation_sources)$/', $key, $matches)) {
            return 'data.items.'.($itemKeys[(int) $matches[1]] ?? $matches[1]).'.'.$matches[2];
        }

        return 'data.'.(str_starts_with($key, 'items.') ? 'items' : $key);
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
