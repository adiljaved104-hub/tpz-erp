<?php

use App\Models\Order;
use App\Models\User;
use App\Services\Invoices\MarketplaceOrderInvoiceService;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'tpz_marketplace_invoice_b6_test') {
    throw new RuntimeException('Synthetic B6 worker database required.');
}
config(['reference_sequences.enforce_transaction_guard' => true]);
$invoice = app(MarketplaceOrderInvoiceService::class)->generate(Order::query()->findOrFail((int) $argv[1]), User::with('employee')->findOrFail((int) $argv[2]));
echo json_encode(['invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number], JSON_THROW_ON_ERROR).PHP_EOL;
