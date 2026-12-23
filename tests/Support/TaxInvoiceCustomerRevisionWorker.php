<?php

use App\Models\TaxInvoice;
use App\Models\User;
use App\Services\Invoices\TaxInvoiceService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'tpz_b7_workspace_qa2_test'
    || ! str_starts_with(DB::selectOne('SELECT VERSION() AS version')->version, '8.4.')) {
    throw new RuntimeException('R01 worker requires the disposable workspace MySQL 8.4 database.');
}
$ready = $argv[5];
if (dirname($ready) !== sys_get_temp_dir() || ! preg_match('/^tpz-r01-ready-[a-f0-9-]+$/', basename($ready))) {
    throw new RuntimeException('Unexpected synthetic test signal path.');
}
$invoice = TaxInvoice::query()->findOrFail((int) $argv[1]);
$actor = User::with('employee')->findOrFail((int) $argv[2]);
file_put_contents($ready, 'ready', LOCK_EX);
$updated = app(TaxInvoiceService::class)->updateCustomerDetails($invoice, [
    'customer_name' => $argv[3], 'customer_address' => 'Synthetic corrected address',
    'customer_trn' => null, 'amendment_reason' => 'Synthetic concurrent customer correction.',
    'amendment_idempotency_key' => $argv[4],
], $actor);
echo $updated->id.PHP_EOL;
