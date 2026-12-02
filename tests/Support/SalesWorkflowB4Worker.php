<?php

use App\DTOs\Orders\OrderItemData;
use App\DTOs\Orders\SaveAndReserveOrderData;
use App\Models\User;
use App\Services\Orders\OrderService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'tpz_platform_direct_ship_test') {
    throw new RuntimeException('Disposable B4 MySQL schema required.');
}
config(['reference_sequences.enforce_transaction_guard' => true]);
try {
    $actor = User::with('employee')->findOrFail((int) ($argv[1] ?? 0));
    $key = $argv[5] ?? '';
    $data = new SaveAndReserveOrderData((int) $argv[3], (int) $argv[4], 'SYNTHETIC-B4-'.$key, today()->toDateString(),
        $actor->employee->id, 'Synthetic B4 concurrent QA', [new OrderItemData((int) $argv[2], 1, '1500.00')], $key);
    $order = app(OrderService::class)->saveAndDirectShipRenewed($data, $actor, 'Synthetic B4 concurrent approval', true);
    echo json_encode(['id' => $order->id], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Synthetic B4 worker failed: '.$exception::class.PHP_EOL);
    exit(1);
}
