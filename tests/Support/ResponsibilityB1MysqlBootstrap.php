<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'tpz_responsibility_b1_223_test'
    || ! str_starts_with($db->selectOne('SELECT VERSION() AS version')->version, '8.4.')
    || ! $db->getSchemaBuilder()->hasTable('migrations')) {
    throw new RuntimeException('B1 QA requires the pre-migrated disposable MySQL 8.4 test database.');
}
echo 'B1 QA: '.$db->getDatabaseName().'; MySQL '.$db->selectOne('SELECT VERSION() AS version')->version.PHP_EOL;
// The isolated schema is migrated once. RefreshDatabase then uses rollback-only
// transactions; it must never run migrate:fresh against any ERP database.
RefreshDatabaseState::$migrated = true;
$app->flush();
restore_error_handler();
restore_exception_handler();
