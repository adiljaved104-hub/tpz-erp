<?php

namespace App\Services\InventoryAnalytics;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Analytics-only DDL. Operational identities are logical references, never foreign keys. */
final class AnalyticsSchema
{
    public static function create(string $name, array $definitions, array $indexes = []): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Inventory analytics supports MySQL and SQLite only.');
        }
        $table = 'inventory_analytics_'.$name;
        $definitions = array_map(fn ($sql) => str_replace('{identity}', $driver === 'mysql' ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql), $definitions);
        // SQLite requires all table-level constraints after the column definitions.
        usort($definitions, fn ($a, $b) => (int) preg_match('/^(CHECK|PRIMARY|UNIQUE|CONSTRAINT|FOREIGN)\b/', $a) <=> (int) preg_match('/^(CHECK|PRIMARY|UNIQUE|CONSTRAINT|FOREIGN)\b/', $b));
        DB::statement('CREATE TABLE '.$table.' ('.implode(',', $definitions).')'.($driver === 'mysql' ? ' ENGINE=InnoDB' : ''));
        foreach ($indexes as $key => $columns) {
            DB::statement('CREATE INDEX '.$key.' ON '.$table.' ('.$columns.')');
        }
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $operation) {
            if ($name === 'captures') {
                $condition = $operation === 'INSERT' ? 'NEW.published_at IS NOT NULL' : 'OLD.published_at IS NOT NULL';
            } else {
                $conditions = [];
                foreach ($operation === 'UPDATE' ? ['OLD', 'NEW'] : [$operation === 'DELETE' ? 'OLD' : 'NEW'] as $row) {
                    $conditions[] = 'EXISTS (SELECT 1 FROM inventory_analytics_captures WHERE id='.$row.'.capture_id AND published_at IS NOT NULL)';
                }
                $condition = implode(' OR ', $conditions);
            }
            $trigger = 'ia_'.$name.'_'.strtolower($operation);
            DB::unprepared($driver === 'mysql'
                ? "CREATE TRIGGER $trigger BEFORE $operation ON $table FOR EACH ROW BEGIN IF $condition THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published inventory observations are immutable'; END IF; END"
                : "CREATE TRIGGER $trigger BEFORE $operation ON $table WHEN $condition BEGIN SELECT RAISE(ABORT, 'Published inventory observations are immutable'); END");
        }
    }

    public static function dropEmpty(array $names): void
    {
        // Application rollback must retain observations. Never offer a destructive --force path.
        foreach ($names as $name) {
            if (DB::table('inventory_analytics_'.$name)->exists()) {
                throw new RuntimeException('Rollback refused: retain populated inventory analytics tables and revert application code only.');
            }
        }
        foreach ($names as $name) {
            DB::statement('DROP TABLE inventory_analytics_'.$name);
        }
    }
}
