<?php

namespace Tests\Feature\Inventory;

use App\Models\InventoryReservation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReservationMetadataSqliteMigrationTest extends TestCase
{
    public function test_complete_migration_chain_preserves_legacy_rows_constraints_and_nullable_metadata(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $path = 'database/migrations/2026_11_30_180000_add_manual_reservation_order_metadata.php';
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn ($file) => basename($file) !== basename($path)));
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $paths, '--realpath' => true, '--force' => true]));
        $legacy = InventoryReservation::factory()->create();
        $before = (array) DB::table('inventory_reservations')->find($legacy->id);
        $schemaBefore = DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'inventory_reservations'")->sql;
        $indexesBefore = Schema::getIndexes('inventory_reservations');
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $path, '--force' => true]));
        $after = (array) DB::table('inventory_reservations')->find($legacy->id);
        $this->assertSame($before, array_intersect_key($after, $before));
        foreach (['marketplace_platform_id', 'external_order_number', 'reservation_date', 'selling_price', 'converted_order_id', 'converted_at', 'converted_by_user_id'] as $column) {
            $this->assertArrayHasKey($column, $after);
            $this->assertNull($after[$column]);
        }
        $schemaAfter = DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'inventory_reservations'")->sql;
        // Native additions retain all original checks and inline uniqueness.
        foreach ($indexesBefore as $index) {
            $this->assertContains($index, Schema::getIndexes('inventory_reservations'));
        }
        preg_match_all('/CHECK\s*\([^)]*\)/i', $schemaBefore, $checks);
        foreach ($checks[0] as $check) {
            $this->assertStringContainsString($check, $schemaAfter);
        }
        $foreignKeys = collect(DB::select('PRAGMA foreign_key_list(inventory_reservations)'))->keyBy('from');
        foreach (['marketplace_platform_id' => 'marketplace_platforms', 'converted_order_id' => 'orders', 'converted_by_user_id' => 'users'] as $column => $table) {
            $this->assertSame($table, $foreignKeys[$column]->table);
            $this->assertSame('RESTRICT', $foreignKeys[$column]->on_delete);
            try {
                DB::table('inventory_reservations')->where('id', $legacy->id)->update([$column => 999999999]);
                $this->fail('A metadata foreign key accepted a missing parent.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
            }
        }
        $index = collect(Schema::getIndexes('inventory_reservations'))->firstWhere('name', 'inventory_reservations_converted_order_id_unique');
        $this->assertTrue($index['unique']);
        $orderId = DB::table('orders')->insertGetId(['reference' => 'SQLITE-QA-ORDER', 'warehouse_id' => $legacy->warehouse_id, 'order_date' => today()->toDateString(), 'idempotency_key' => (string) Str::uuid(), 'created_by_user_id' => $legacy->reserved_by_user_id]);
        DB::table('inventory_reservations')->where('id', $legacy->id)->update(['converted_order_id' => $orderId]);
        $other = InventoryReservation::factory()->create();
        try {
            DB::table('inventory_reservations')->where('id', $other->id)->update(['converted_order_id' => $orderId]);
            $this->fail('Two holds must never link to the same converted order.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }
        // Rehearse only this new migration's inverse, without resetting tables.
        (require base_path($path))->down();
        $this->assertFalse(Schema::hasColumn('inventory_reservations', 'converted_order_id'));
        $this->assertSame($before, (array) DB::table('inventory_reservations')->find($legacy->id));
    }
}
