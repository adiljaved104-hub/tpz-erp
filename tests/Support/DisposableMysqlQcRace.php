<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Copies only synthetic, uncommitted test fixtures; never commits the parent test. */
final class DisposableMysqlQcRace
{
    private function __construct(public readonly Connection $connection, private readonly string $database) {}

    public static function capture(): self
    {
        $source = DB::connection();
        if (! app()->environment('testing') || $source->getDriverName() !== 'mysql'
            || $source->getDatabaseName() !== 'tpz_responsibility_b1_223_test'
            || ! str_starts_with($source->selectOne('SELECT VERSION() AS version')->version, '8.4.')
            || $source->transactionLevel() < 1) {
            throw new RuntimeException('A transactional synthetic MySQL 8.4 fixture is required.');
        }
        $database = 'tpz_b3_race_'.bin2hex(random_bytes(8));
        $name = 'b3_snapshot_'.$database;
        $config = $source->getConfig();
        $config['url'] = null;
        config(['database.connections.'.$name => $config]);
        // Separate connection: DDL must never implicitly commit the parent fixture.
        $copy = DB::connection($name);
        $copy->statement('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        DB::purge($name);
        $config['database'] = $database;
        config(['database.connections.'.$name => $config]);
        $copy = DB::connection($name);
        $tables = $source->select('SHOW FULL TABLES WHERE Table_type = ?', ['BASE TABLE']);
        $constraints = [];
        foreach ($tables as $row) {
            $table = array_values((array) $row)[0];
            $quoted = '`'.str_replace('`', '``', $table).'`';
            $copy->statement('CREATE TABLE '.$quoted.' LIKE `'.$source->getDatabaseName().'`.'.$quoted);
            $definition = array_values((array) $source->selectOne('SHOW CREATE TABLE '.$quoted))[1];
            $generated = collect($source->select('SHOW COLUMNS FROM '.$quoted))
                ->filter(fn ($column) => preg_match('/(?:VIRTUAL|STORED) GENERATED/', $column->Extra))->pluck('Field')->all();
            preg_match_all('/^\s*(CONSTRAINT .*FOREIGN KEY .*?)\s*,?$/m', $definition, $matches);
            foreach ($matches[1] as $foreignKey) {
                $constraints[$quoted][] = 'ADD '.rtrim($foreignKey, ',');
            }
            foreach ($source->table($table)->get()->chunk(100) as $records) {
                $copy->table($table)->insert($records->map(fn ($record) => array_diff_key((array) $record, array_flip($generated)))->all());
            }
        }
        // CREATE LIKE omits FKs. Restore and validate every FK before workers run;
        // FOREIGN_KEY_CHECKS is never disabled, including while adding constraints.
        foreach ($constraints as $quoted => $clauses) {
            $sql = 'ALTER TABLE '.$quoted.' '.implode(', ', $clauses);
            $copy->statement(str_replace('`'.$source->getDatabaseName().'`.', '`'.$database.'`.', $sql));
        }
        foreach ($source->select('SHOW TRIGGERS') as $trigger) {
            $copy->unprepared('CREATE TRIGGER `'.$trigger->Trigger.'` '.$trigger->Timing.' '.$trigger->Event.' ON `'.$trigger->Table.'` FOR EACH ROW '
                .str_replace('`'.$source->getDatabaseName().'`.', '`'.$database.'`.', $trigger->Statement));
        }
        $foreignKeyCount = fn (Connection $db): int => (int) $db->selectOne("SELECT COUNT(*) AS total FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'")->total;
        if ($foreignKeyCount($source) !== $foreignKeyCount($copy)
            || count($source->select('SHOW TRIGGERS')) !== count($copy->select('SHOW TRIGGERS'))
            || (int) $copy->selectOne('SELECT @@foreign_key_checks AS enabled')->enabled !== 1
            || $source->transactionLevel() < 1) {
            throw new RuntimeException('The disposable snapshot did not preserve integrity controls.');
        }

        // No DROP, TRUNCATE or source commit. CI destroys its disposable service;
        // local synthetic snapshots remain available for diagnostics.
        return new self($copy, $database);
    }

    /** @param array<int, int> $actors @return array<int, string> */
    public function race(string $action, int $intakeId, array $actors): array
    {
        $barrier = sys_get_temp_dir().'/tpz-b3-qc-'.Str::uuid();
        $workers = [];
        try {
            foreach ($actors as $slot => $actorId) {
                $config = $this->connection->getConfig();
                $worker = new Process([PHP_BINARY, base_path('tests/Support/QcRecordedStockMysqlWorker.php'),
                    $this->database, $barrier, $action, (string) $intakeId, (string) $actorId,
                    (string) Str::uuid(), (string) $slot], base_path(), env: [
                        'DB_HOST' => (string) $config['host'], 'DB_PORT' => (string) $config['port'],
                        'DB_USERNAME' => (string) $config['username'], 'DB_PASSWORD' => (string) $config['password'],
                    ], timeout: 90);
                $worker->start();
                $workers[] = $worker;
            }
            $deadline = microtime(true) + 40;
            while ((! is_file($barrier.'.ready.0') || ! is_file($barrier.'.ready.1')) && microtime(true) < $deadline) {
                foreach ($workers as $slot => $worker) {
                    if (! is_file($barrier.'.ready.'.$slot) && ! $worker->isRunning()) {
                        throw new RuntimeException('QC race worker failed before readiness: '.$worker->getErrorOutput());
                    }
                }
                usleep(10000);
            }
            if (! is_file($barrier.'.ready.0') || ! is_file($barrier.'.ready.1') || ! touch($barrier.'.go')) {
                throw new RuntimeException('Both independent MySQL workers must reach the barrier.');
            }
            $outcomes = [];
            foreach ($workers as $worker) {
                $worker->wait();
                if (! $worker->isSuccessful()) {
                    throw new RuntimeException('QC race worker failed: '.$worker->getErrorOutput());
                }
                $outcomes[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR)['outcome'];
            }
            sort($outcomes);

            return $outcomes;
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            foreach (['.go', '.ready.0', '.ready.1'] as $suffix) {
                if (is_file($barrier.$suffix)) {
                    unlink($barrier.$suffix);
                }
            }
        }
    }
}
