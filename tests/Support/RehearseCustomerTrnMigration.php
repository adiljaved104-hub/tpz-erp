<?php

use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = DB::connection();
$disposable = ($connection->getDriverName() === 'mysql' && $connection->getDatabaseName() === 'tpz_customer_trn_rehearsal_test')
    || ($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:');
if (! $app->environment('testing') || ! $disposable || Schema::hasTable('migrations')) {
    throw new RuntimeException('Requires an empty, explicitly disposable Customer TRN rehearsal schema.');
}
$name = '2026_12_10_120000_add_invoice_customer_trn_to_orders';
$path = 'database/migrations/'.$name.'.php';
Artisan::call('migrate:install');
$migrator = app('migrator');
$files = $migrator->getMigrationFiles([database_path('migrations')]);
unset($files[$name]);
$migrator->runPending($files, []);
if (Schema::hasColumn('orders', 'invoice_customer_trn')) {
    throw new RuntimeException('Baseline unexpectedly has the candidate column.');
}
$user = User::factory()->create();
$warehouse = Warehouse::factory()->create();
$product = Product::factory()->create();
ProductInventory::factory()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'available_quantity' => 10, 'reserved_quantity' => 2]);
$order = fn (string $reference): array => [
    'reference' => $reference, 'warehouse_id' => $warehouse->id, 'order_date' => '2026-12-01',
    'idempotency_key' => (string) Str::uuid(), 'created_by_user_id' => $user->id,
    'created_at' => now(), 'updated_at' => now(),
];
$legacyId = DB::table('orders')->insertGetId($order('LEGACY-TRN-REHEARSAL'));
DB::table('tax_invoices')->insert([
    'invoice_number' => 'LEGACY-TRN-REHEARSAL', 'order_reference' => 'LEGACY-TRN-REHEARSAL',
    'invoice_date' => '2026-12-01', 'customer_name' => 'Synthetic historical customer',
    'customer_trn' => '100000000000001', 'vat_rate' => '5.00', 'subtotal_excluding_vat' => '100.00',
    'vat_amount' => '5.00', 'grand_total' => '105.00', 'seller_snapshot' => '{}',
    'terms_en_snapshot' => 'Historical terms', 'created_by_user_id' => $user->id, 'issued_at' => now(),
    'idempotency_key' => (string) Str::uuid(), 'verification_token' => bin2hex(random_bytes(32)),
    'created_at' => now(), 'updated_at' => now(),
]);
$tables = ['orders', 'order_items', 'tax_invoices', 'tax_invoice_items', 'tax_invoice_payment_events',
    'product_inventories', 'inventory_allocation_balances', 'inventory_reservations', 'stock_movements',
    'activity_logs', 'accounting_journals', 'accounting_journal_lines'];
$snapshot = function () use ($tables): array {
    $result = [];
    foreach ($tables as $table) {
        $rows = DB::table($table)->get()->map(function ($row): array {
            $data = (array) $row;
            unset($data['invoice_customer_trn']);
            ksort($data);

            return $data;
        })->all();
        sort($rows);
        $result[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    return $result;
};
$before = $snapshot();
$up = function () use ($path): void {
    if (Artisan::call('migrate', ['--path' => $path, '--force' => true, '--no-interaction' => true]) !== 0) {
        throw new RuntimeException('Customer TRN migration failed.');
    }
};
$up();
$column = collect(Schema::getColumns('orders'))->firstWhere('name', 'invoice_customer_trn');
if (! $column || ! $column['nullable'] || $before !== $snapshot()
    || DB::table('orders')->where('id', $legacyId)->value('invoice_customer_trn') !== null) {
    throw new RuntimeException('Additive migration changed historical data or failed nullable compatibility.');
}
// Old application inserts omit the new column; code-only rollback remains compatible.
$newId = DB::table('orders')->insertGetId($order('OLD-CODE-AFTER-UP'));
if (DB::table('orders')->where('id', $newId)->value('invoice_customer_trn') !== null) {
    throw new RuntimeException('Old-code insert must default to NULL.');
}
DB::table('orders')->where('id', $newId)->update(['invoice_customer_trn' => '100000000000002']);
if (DB::table('orders')->where('id', $newId)->value('invoice_customer_trn') !== '100000000000002') {
    throw new RuntimeException('Supplied TRN did not round-trip.');
}
$beforeDown = $snapshot();
if (Artisan::call('migrate:rollback', ['--path' => $path, '--step' => 1, '--force' => true, '--no-interaction' => true]) !== 0
    || Schema::hasColumn('orders', 'invoice_customer_trn') || $snapshot() !== $beforeDown) {
    throw new RuntimeException('Rollback changed data outside the new column.');
}
DB::table('orders')->insert($order('OLD-CODE-AFTER-DOWN'));
$beforeReapply = $snapshot();
$up();
if ($snapshot() !== $beforeReapply || DB::table('orders')->whereNotNull('invoice_customer_trn')->exists()
    || DB::table('tax_invoices')->value('customer_trn') !== '100000000000001') {
    throw new RuntimeException('Reapply changed historical data or invoice snapshots.');
}
echo 'PASS: nullable upgrade; old-code inserts; supplied TRN round-trip; targeted rollback; old-code after rollback; reapply; historical invoice/stock/accounting preservation.'.PHP_EOL;
echo 'Rollback discards only newly stored order TRNs. Prefer code-only rollback retaining the nullable column.'.PHP_EOL;
