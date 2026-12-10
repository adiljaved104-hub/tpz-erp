<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
$mysql = $db->getDriverName() === 'mysql' && preg_match('/^tpz_b94a_[a-z0-9_]*test$/', $db->getDatabaseName())
    && str_starts_with($db->selectOne('SELECT VERSION() AS version')->version, '8.4.');
$sqlite = $db->getDriverName() === 'sqlite' && basename($db->getDatabaseName()) === 'b94a-performance-test.sqlite';
if (! $app->environment('testing') || (! $mysql && ! $sqlite)
    || ! $db->getSchemaBuilder()->hasColumn('products', 'internal_display_title')
    || ! $db->getSchemaBuilder()->hasTable('inventory_allocation_reservation_lines')) {
    throw new RuntimeException('Requires the pre-migrated disposable B9.4A test database.');
}
RefreshDatabaseState::$migrated = true;
$app->flush();
restore_error_handler();
restore_exception_handler();
