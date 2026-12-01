<?php

use App\Models\User;
use App\Services\Qc\QcInspectionService;
use App\Services\Qc\QcRecordedRenewedStockIntakeService;
use App\Services\Qc\QcRecordedStockIntakeAdjustmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

$phase = 'input';
try {
    if (count($argv) !== 8) {
        throw new RuntimeException('Invalid worker arguments.');
    }
    [, $database, $barrier, $action, $intakeId, $actorId, $key, $slot] = $argv;
    if (! preg_match('/\Atpz_b3_race_[a-f0-9]{16}\z/', $database)
        || realpath(dirname($barrier)) !== realpath(sys_get_temp_dir())
        || ! preg_match('/\Atpz-b3-qc-[a-f0-9-]{36}\z/', basename($barrier))
        || ! in_array($action, ['start', 'adjust'], true) || ! ctype_digit($intakeId) || ! ctype_digit($actorId)
        || ! preg_match('/\A[a-f0-9-]{36}\z/', $key) || ! in_array($slot, ['0', '1'], true)) {
        throw new RuntimeException('Disposable synthetic fixture required.');
    }
    $root = dirname(__DIR__, 2);
    foreach (['APP_BASE_PATH' => $root, 'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('0', 32)),
        'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $database, 'DB_URL' => '', 'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'ERP_BACKUP_SCHEDULE_ENABLED' => 'false'] as $name => $value) {
        $_ENV[$name] = $_SERVER[$name] = $value;
        putenv($name.'='.$value);
    }
    $phase = 'bootstrap';
    $loader = require $root.'/vendor/autoload.php';
    $loader->setPsr4('App\\', $root.'/app');
    foreach ($loader->getClassMap() as $class => $file) {
        if (str_starts_with($class, 'App\\')) {
            $loader->addClassMap([$class => $root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php']);
        }
    }
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
        || DB::connection()->getDatabaseName() !== $database
        || ! str_starts_with(DB::selectOne('SELECT VERSION() AS version')->version, '8.4.')
        || DB::transactionLevel() !== 0 || (int) DB::selectOne('SELECT @@foreign_key_checks AS enabled')->enabled !== 1) {
        throw new RuntimeException('MySQL 8.4 disposable worker integrity check failed.');
    }
    config(['reference_sequences.enforce_transaction_guard' => true]);
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $actor = User::with('employee')->findOrFail((int) $actorId);
    $intake = app(QcRecordedRenewedStockIntakeService::class)->findForStart((int) $intakeId, $actor);
    $phase = 'barrier';
    if (! touch($barrier.'.ready.'.$slot)) {
        throw new RuntimeException('Readiness failed.');
    }
    $deadline = microtime(true) + 45;
    while (! is_file($barrier.'.go')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Barrier timeout.');
        }
        usleep(10000);
    }
    $phase = $action;
    try {
        if ($action === 'start') {
            app(QcInspectionService::class)->start(['product_id' => $intake->product_id, 'warehouse_id' => $intake->warehouse_id,
                'recorded_stock_intake_id' => $intake->id, 'serial' => 'INTAKE-RACE-'.$slot, 'features' => [], 'idempotency_key' => $key], $actor);
            $outcome = 'started';
        } else {
            app(QcRecordedStockIntakeAdjustmentService::class)->adjust($intake->id, $actor,
                ['adjustment_quantity' => 3, 'reason' => 'Synthetic concurrent intake recount.', 'idempotency_key' => $key]);
            $outcome = 'adjusted';
        }
    } catch (ValidationException) {
        $outcome = 'rejected';
    }
    echo json_encode(['outcome' => $outcome], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode(['phase' => $phase, 'error_class' => $exception::class, 'error_code' => (string) $exception->getCode()], JSON_THROW_ON_ERROR));
    exit(1);
}
