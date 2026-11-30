<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'tpz_reservation_conversion_test'
    || ! str_starts_with($db->selectOne('SELECT VERSION() AS version')->version, '8.4.')
    || ! $db->getSchemaBuilder()->hasTable('migrations')) {
    throw new RuntimeException('Reservation QA requires the pre-migrated disposable MySQL 8.4 schema.');
}
echo 'Reservation QA: '.$db->getDatabaseName().'; MySQL '.$db->selectOne('SELECT VERSION() AS version')->version.PHP_EOL;
// The disposable schema is migrated once; ordinary tests roll back, never reset it.
// The separate committed-fixture concurrency test must be the final test process.
RefreshDatabaseState::$migrated = true;
$app->flush();
restore_error_handler();
restore_exception_handler();
