<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// CI-only, read-only proof that migration credentials did not reach application steps.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expected = $ciExpectedApplicationUser ?? ($argv[1] ?? '');
$connection = DB::connection();
if (! in_array($expected, ['tpz_test', 'tpz_qa'], true)
    || ! $app->environment('testing')
    || $connection->getDriverName() !== 'mysql'
    || ! in_array($connection->getDatabaseName(), ['tpz_qa', 'tpz_responsibility_b1_223_test', 'tpz_b7_workspace_qa2_test', 'tpz_invoice_design_ci_test'], true)
    || getenv('DB_USERNAME') !== $expected
    || $connection->getConfig('username') !== $expected
    || config('inventory_analytics.read_enabled')
    || config('inventory_analytics.scheduled_enabled')) {
    throw new RuntimeException('CI application identity or disabled analytics boundary failed.');
}

$principal = $connection->selectOne('SELECT CURRENT_USER() AS principal')->principal;
if (explode('@', $principal, 2)[0] !== $expected) {
    throw new RuntimeException('CI application connection inherited an unexpected database principal.');
}

fwrite(STDOUT, "Restricted application connection verified; analytics reads and hourly captures disabled.\n");
