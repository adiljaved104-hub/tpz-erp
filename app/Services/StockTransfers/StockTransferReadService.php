<?php

namespace App\Services\StockTransfers;

use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class StockTransferReadService
{
    public function __construct(private readonly StockTransferResponsibilityScopeService $scope) {}

    public function query(User $user): Builder
    {
        $query = StockTransfer::query()->select('stock_transfers.*')->with([
            'sourceWarehouse:id,name,code,location_type,marketplace_platform_id,status',
            'destinationWarehouse:id,name,code,location_type,marketplace_platform_id,status',
            'handledBy:id,name,employee_id',
            'displayItems:id,stock_transfer_id,product_id,product_name,sku,quantity,dispatched_quantity,received_quantity,returned_quantity,lost_quantity',
        ]);

        return $this->scope->apply($query, $user);
    }
}
