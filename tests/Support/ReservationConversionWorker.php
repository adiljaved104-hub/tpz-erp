<?php

use App\Models\User;
use App\Services\Inventory\ManualReservationOrderConversion;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'tpz_reservation_conversion_test'
    || ! str_starts_with(DB::selectOne('SELECT VERSION() AS version')->version, '8.4.')) {
    throw new RuntimeException('Disposable MySQL 8.4 worker only.');
}
config(['reference_sequences.enforce_transaction_guard' => true]);
$actor = User::with('employee')->findOrFail((int) $argv[1]);
$order = app(ManualReservationOrderConversion::class)->convert((int) $argv[2], $actor, ship: ($argv[3] ?? 'convert') === 'ship');
echo $order->id.PHP_EOL;
