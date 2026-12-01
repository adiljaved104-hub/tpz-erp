<?php

use App\Models\Order;
use App\Models\User;
use App\Services\Orders\WebSalesService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'tpz_renewed_direct_ship_test') {
    throw new RuntimeException('Disposable renewed shipment test database required.');
}
config(['reference_sequences.enforce_transaction_guard' => true]);
try {
    $order = Order::query()->findOrFail((int) ($argv[1] ?? 0));
    $actor = User::with('employee')->findOrFail((int) ($argv[2] ?? 0));
    $result = app(WebSalesService::class)->directShipRenewed($order, $argv[3] ?? '', 'Concurrent synthetic QA approval', $actor);
    echo json_encode(['status' => $result->status->value, 'fulfillment_id' => $result->fulfillment->id], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Synthetic shipment worker failed: '.$exception::class.PHP_EOL);
    exit(1);
}
