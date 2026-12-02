<?php

namespace App\Services\Invoices;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Serialize number allocation AND issue, outside a business transaction. */
class MarketplaceInvoiceLock
{
    public function run(int $orderId, Closure $operation): mixed
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Marketplace invoice issuance must run after shipment commits.');
        }
        $key = 'tpz:mi:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16).':'.$orderId;
        if (DB::getDriverName() !== 'mysql') {
            // SQLite QA uses an interprocess file lock, not the array cache.
            return Cache::store('file')->lock($key, 60)->block(15, $operation);
        }
        $connection = DB::connection();
        if ((int) $connection->selectOne('SELECT GET_LOCK(?, 15) AS acquired', [$key])->acquired !== 1) {
            throw ValidationException::withMessages(['invoice' => 'Invoice generation is already processing. Refresh the order before retrying.']);
        }
        try {
            return $operation();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$key]);
        }
    }
}
