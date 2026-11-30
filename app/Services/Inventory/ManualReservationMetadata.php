<?php

namespace App\Services\Inventory;

use App\DTOs\Inventory\ReserveInventoryData;
use App\Enums\OrderPermission;
use App\Models\MarketplacePlatform;
use App\Models\ProductInventory;
use App\Models\User;
use App\Services\Authorization\OrderAuthorization;
use App\Services\BusinessTimezone;
use App\Services\Orders\OrderFulfillmentLocationService;
use App\Services\Orders\OrderResponsibilityScopeService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManualReservationMetadata
{
    public function validate(ReserveInventoryData $data, User $actor, ProductInventory $inventory): array
    {
        $values = Validator::make([
            'marketplace_platform_id' => $data->platformId,
            'reservation_date' => $data->reservationDate ?? app(BusinessTimezone::class)->date(now())->toDateString(),
            'selling_price' => $data->sellingPrice,
            'external_order_number' => filled($data->externalOrderNumber) ? trim($data->externalOrderNumber) : null,
        ], [
            'marketplace_platform_id' => ['nullable', 'integer', Rule::exists('marketplace_platforms', 'id')->where('status', true)],
            'reservation_date' => ['required', 'date_format:Y-m-d'],
            'selling_price' => ['nullable', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/'],
            'external_order_number' => ['nullable', 'string', 'max:255', Rule::prohibitedIf($data->platformId === null)],
        ])->validate();
        if ($data->sellingPrice !== null) {
            app(OrderAuthorization::class)->authorize($actor, OrderPermission::ViewSellingPrice);
            app(OrderAuthorization::class)->authorize($actor, OrderPermission::EditSellingPrice);
            $values['selling_price'] = bcadd($data->sellingPrice, '0', 2);
        }
        if ($data->platformId !== null) {
            $platform = MarketplacePlatform::query()->findOrFail($data->platformId);
            if (! app(OrderFulfillmentLocationService::class)->isSelectable($inventory->warehouse, $platform)
                || ! app(OrderResponsibilityScopeService::class)->canAccessProduct($actor, $inventory->product_id, $data->platformId, $inventory->warehouse_id)) {
                throw ValidationException::withMessages(['marketplace_platform_id' => 'Choose a Platform within your current responsibility and location scope.']);
            }
        }

        return $values;
    }
}
