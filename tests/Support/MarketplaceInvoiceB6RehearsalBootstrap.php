<?php

use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || ! str_starts_with($db->getDatabaseName(), 'tpz_b6_migration_rehearsal_')
    || $db->getSchemaBuilder()->getTableListing() !== []) {
    throw new RuntimeException('An empty disposable B6 migration-rehearsal schema is mandatory.');
}
$app->flush();
restore_error_handler();
restore_exception_handler();
