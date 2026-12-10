<?php

namespace App\Services\InventoryAnalytics;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CaptureGuard
{
    public function assertAllowed(): void
    {
        $environment = app()->environment();
        $connection = DB::connection();
        $database = $connection->getDatabaseName();
        if (! in_array($environment, ['testing', 'local', 'staging'], true) || preg_match('/uat|prod|main/i', $database)) {
            throw new RuntimeException('Inventory analytics capture is restricted to isolated tests or the approved Staging database.');
        }
        if ($connection->getDriverName() === 'mysql' && $connection->selectOne('SELECT DATABASE() AS actual_database')->actual_database !== $database) {
            throw new RuntimeException('Connected database identity does not match configuration.');
        }
        if ($environment === 'staging') {
            if ($connection->getDriverName() !== 'mysql' || $database !== config('inventory_analytics.staging_database')) {
                throw new RuntimeException('Staging analytics database identity does not match.');
            }
        } elseif (! ($connection->getDriverName() === 'sqlite' && $database === ':memory:') && ! preg_match('/^tpz_b77_h2_[a-z0-9_]*test$/', $database)) {
            throw new RuntimeException('Use a disposable tpz_b77_h2_*test database or in-memory SQLite.');
        }
    }
}
