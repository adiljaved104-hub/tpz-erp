<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'tpz_marketplace_invoice_b6_test'
    || ! str_starts_with($db->selectOne('SELECT VERSION() AS version')->version, '8.4.')
    || ! $db->getSchemaBuilder()->hasTable('marketplace_order_invoices')) {
    throw new RuntimeException('Requires the migrated disposable B6 MySQL 8.4 database.');
}
echo 'B6 QA: '.$db->getDatabaseName().'; MySQL '.$db->selectOne('SELECT VERSION() AS version')->version.PHP_EOL;
// Transactional legacy permission tests may share this bootstrap, but must
// never reset the schema. B6 issuance tests intentionally use NO transaction trait.
RefreshDatabaseState::$migrated = true;
$app->flush();
restore_error_handler();
restore_exception_handler();
