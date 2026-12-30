<?php

namespace App\Services\Returns;

use App\Enums\InventoryLocationType;
use App\Enums\MarketplaceReturnHandlingMode;
use App\Models\CustomerReturn;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Orders\OrderResponsibilityScopeService;
use Illuminate\Database\Eloquent\Builder;

class CustomerReturnReadService
{
    public function usesMarketplaceDisposition(Warehouse $warehouse): bool
    {
        return $warehouse->location_type === InventoryLocationType::MarketplaceFulfilment
            && $warehouse->marketplacePlatform?->return_handling_mode !== MarketplaceReturnHandlingMode::ReturnDirectlyToCompany;
    }

    public function query(User $user): Builder
    {
        return app(OrderResponsibilityScopeService::class)->applyCustomerReturns(CustomerReturn::query(), $user);
    }
}
