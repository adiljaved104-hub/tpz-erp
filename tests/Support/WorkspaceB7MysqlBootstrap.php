<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'tpz_b7_workspace_qa2_test'
    || ! str_starts_with($db->selectOne('SELECT VERSION() AS version')->version, '8.4.')
    || ! $db->getSchemaBuilder()->hasColumn('products', 'internal_display_title')) {
    throw new RuntimeException('Requires the migrated disposable B7 MySQL 8.4 database.');
}
RefreshDatabaseState::$migrated = true;
$app->flush();
restore_error_handler();
restore_exception_handler();
