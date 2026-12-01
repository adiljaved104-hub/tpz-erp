<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'tpz_web_sales_condition_test'
    || ! str_starts_with($db->selectOne('SELECT VERSION() AS version')->version, '8.4.')
    || ! $db->getSchemaBuilder()->hasTable('migrations')) {
    throw new RuntimeException('Requires the migrated disposable Web Sales MySQL 8.4 test schema.');
}
echo 'Web Sales QA: '.$db->getDatabaseName().'; MySQL '.$db->selectOne('SELECT VERSION() AS version')->version.PHP_EOL;
// Existing RefreshDatabase suites roll back without destructive schema resets.
// Run the new non-transactional form suite last, so real reference enforcement
// is enabled without RefreshDatabase's outer test transaction.
RefreshDatabaseState::$migrated = true;
$app->flush();
restore_error_handler();
restore_exception_handler();
