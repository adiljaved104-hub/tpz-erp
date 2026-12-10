<?php

namespace App\Services\Invoices;

use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Models\MarketplacePlatform;

class MarketplaceInvoiceMetadata
{
    public function enabled(?int $platformId): bool
    {
        return $platformId !== null && MarketplacePlatform::query()->active()->whereKey($platformId)
            ->where('automatic_tax_invoice_enabled', true)->exists();
    }

    public function forOrder(SaveAndReserveOrderData $data): array
    {
        $enabled = $data->webSalesChannel === null && $this->enabled($data->platformId);

        return [
            'invoice_customer_name' => $enabled ? $this->text($data->invoiceCustomerName) : null,
            'invoice_customer_address' => $enabled ? $this->text($data->invoiceCustomerAddress) : null,
            'invoice_customer_trn' => ($enabled || $data->webSalesChannel !== null) ? $this->text($data->invoiceCustomerTrn) : null,
            'invoice_descriptions' => array_map(fn ($item) => $enabled ? $this->text($item->invoiceDescription) : null, array_values($data->items)),
        ];
    }

    private function text(?string $value): ?string
    {
        return filled(trim((string) $value)) ? trim($value) : null;
    }
}
