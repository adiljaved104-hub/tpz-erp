<?php

use Illuminate\Foundation\Testing\RefreshDatabaseState;

// Reuse the schema created by the dedicated CI DDL step, with restricted tests.
$ciExpectedApplicationUser = 'tpz_qa';
require dirname(__DIR__, 2).'/scripts/quality/verify-ci-application-db.php';
$db = $app->make('db')->connection();
$migrator = $app->make('migrator');
if ($db->getDatabaseName() !== 'tpz_qa'
    || ! str_starts_with($db->selectOne('SELECT VERSION() AS version')->version, '8.4.')
    || ! $migrator->repositoryExists()
    || array_diff(array_keys($migrator->getMigrationFiles(database_path('migrations'))), $migrator->getRepository()->getRan()) !== []
    || ! $db->getSchemaBuilder()->hasTable('inventory_analytics_allocations')) {
    throw new RuntimeException('Requires the fully migrated disposable QA MySQL 8.4 schema.');
}

// RefreshDatabase still starts and rolls back each test transaction. Only its
// redundant schema rebuild is replaced by the verified migration step above.
RefreshDatabaseState::$migrated = true;
$app->flush();
restore_error_handler();
restore_exception_handler();
