<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$db = $app->make('db')->connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
    throw new RuntimeException('SQLite compatibility QA is restricted to an empty in-memory database.');
}
if ($kernel->call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
    throw new RuntimeException('The complete SQLite migration chain failed.');
}
echo 'Complete SQLite migration chain: PASS (in-memory only)'.PHP_EOL;
// Keep the migrated in-memory PDO for rollback-only tests; never reset a schema.
RefreshDatabaseState::$inMemoryConnections[null] = $db->getPdo();
RefreshDatabaseState::$inMemoryConnections['sqlite'] = $db->getPdo();
RefreshDatabaseState::$migrated = true;
$app->flush();
restore_error_handler();
restore_exception_handler();
