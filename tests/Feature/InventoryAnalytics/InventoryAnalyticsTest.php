<?php

namespace Tests\Feature\InventoryAnalytics;

use App\DTOs\StockTransfers\CreateStockTransferData;
use App\DTOs\StockTransfers\StockTransferItemData;
use App\Enums\EmployeeRole;
use App\Models\EmployeePermissionOverride;
use App\Models\InventoryAllocationAccount;
use App\Models\InventoryAllocationBalance;
use App\Models\InventoryReservation;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ResponsibilityAssignment;
use App\Models\Warehouse;
use App\Services\InventoryAnalytics\CaptureGuard;
use App\Services\InventoryAnalytics\InventorySnapshotCapture;
use App\Services\InventoryAnalytics\InventorySnapshotHistory;
use App\Services\StockTransfers\StockTransferService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class InventoryAnalyticsTest extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function fixture(): array
    {
        config(['inventory_analytics.read_enabled' => true]);
        CarbonImmutable::setTestNow('2026-12-08 00:00:00 UTC');
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        EmployeePermissionOverride::query()->create(['employee_id' => $staff->employee->id, 'permission_key' => 'inventory.view', 'effect' => 'allow', 'granted_by_user_id' => $owner->id]);
        $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
        $product = Product::factory()->create();
        $inventory = ProductInventory::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'available_quantity' => 100, 'reserved_quantity' => 82,
            'damaged_quantity' => 2, 'qc_pending_quantity' => 3, 'marketplace_non_sellable_quantity' => 4, 'average_cost' => '125.1234', 'qc_pending_value' => '9.2500', 'marketplace_non_sellable_value' => '8.1250']);
        InventoryReservation::factory()->create(['product_inventory_id' => $inventory->id, 'quantity' => 82, 'status' => 'active', 'reserved_by_user_id' => $owner->id]);
        $account = InventoryAllocationAccount::query()->create(['identity_key' => 'employee:'.$staff->employee->id, 'type' => 'employee', 'employee_id' => $staff->employee->id, 'name' => 'Synthetic custody', 'is_system' => false, 'status' => true]);
        InventoryAllocationBalance::query()->create(['account_id' => $account->id, 'product_inventory_id' => $inventory->id, 'allocated_quantity' => 100, 'reserved_quantity' => 82]);
        $this->grantInventoryResponsibility($staff->employee, $inventory, $owner);

        return compact('owner', 'staff', 'warehouse', 'product', 'inventory', 'account');
    }

    private function capture(array $f): int
    {
        return app(InventorySnapshotCapture::class)->capture($f['owner']);
    }

    private function history($user): array
    {
        return app(InventorySnapshotHistory::class)->forUser($user, CarbonImmutable::parse('2026-12-08 00:00:00 UTC'), CarbonImmutable::now('UTC'));
    }

    public function test_atomic_observation_is_idempotent_precise_and_preserves_82_reserved_units(): void
    {
        $f = $this->fixture();
        $before = (array) DB::table('product_inventories')->where('id', $f['inventory']->id)->first();
        $id = $this->capture($f);
        $this->assertSame($id, $this->capture($f));
        $this->assertDatabaseCount('inventory_analytics_captures', 1);
        $this->assertDatabaseHas('inventory_analytics_positions', ['capture_id' => $id, 'reserved_qty' => 82, 'reserved_coverage' => 1]);
        $this->assertDatabaseHas('inventory_analytics_allocations', ['capture_id' => $id, 'reserved_qty' => 82, 'physical_reconciliation_code' => 1]);
        $this->assertSame($before, (array) DB::table('product_inventories')->where('id', $f['inventory']->id)->first());
        $this->assertSame(82, (int) DB::table('inventory_reservations')->where('status', 'active')->sum('quantity'));
        CarbonImmutable::setTestNow('2026-12-08 01:00:00 UTC');
        $this->capture($f);
        $history = $this->history($f['owner']);
        $this->assertSame(109, $history['inventory_units']['value']);
        $this->assertSame(18, $history['sellable_inventory']['value']);
        $this->assertSame('12779.9618', $history['inventory_value']['value']);
        $this->assertSame('observed', $history['inventory_units']['basis']);
        $this->assertSame('0.0%', ltrim($history['inventory_units']['trend']['label'], '+'));
        $this->assertTrue($history['inventory_units']['comparisonValid']);
        $this->assertCount(1, $history['inventory_units']['timestamps']);
        $this->assertDatabaseCount('inventory_analytics_source_watermarks', 24);
    }

    public function test_cost_and_reservation_failures_do_not_suppress_independent_quantities_or_warehouses(): void
    {
        $f = $this->fixture();
        $f['inventory']->update(['average_cost' => null]);
        // Deliberate disposable discrepancy: capture must observe it, never repair it.
        DB::table('inventory_reservations')->where('product_inventory_id', $f['inventory']->id)->update(['quantity' => 81]);
        $this->capture($f);
        CarbonImmutable::setTestNow('2026-12-08 01:00:00 UTC');
        $this->capture($f);
        $h = $this->history($f['owner']);
        $this->assertSame(109, $h['inventory_units']['value']);
        $this->assertSame(109, $h['warehouse:MAIN']['value']);
        $this->assertSame(2, $h['damaged']['value']);
        $this->assertArrayNotHasKey('inventory_value', $h);
        $this->assertArrayNotHasKey('sellable_inventory', $h);
        $this->assertSame(82, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_employee_reads_only_own_currently_authorized_custody_and_never_financial_sql(): void
    {
        $f = $this->fixture();
        $this->capture($f);
        CarbonImmutable::setTestNow('2026-12-08 01:00:00 UTC');
        $this->capture($f);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $h = $this->history($f['staff']);
        $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
        DB::disableQueryLog();
        $this->assertSame(100, $h['inventory_units']['value']);
        $this->assertSame(18, $h['sellable_inventory']['value']);
        $this->assertArrayNotHasKey('inventory_value', $h);
        $this->assertArrayNotHasKey('damaged', $h);
        $this->assertStringNotContainsString('position_values', $queries);
        $this->assertStringNotContainsString('transit_values', $queries);
        ResponsibilityAssignment::query()->where('employee_id', $f['staff']->employee->id)->update(['ended_at' => now()]);
        $revoked = $this->history($f['staff']);
        $this->assertSame(0, $revoked['inventory_units']['value']);
        $this->expectException(AuthorizationException::class);
        app(InventorySnapshotCapture::class)->capture($f['staff']);
    }

    public function test_published_facts_and_header_cannot_be_edited_deleted_or_appended_and_rollback_preserves_them(): void
    {
        $f = $this->fixture();
        $id = $this->capture($f);
        foreach (['header' => fn () => DB::table('inventory_analytics_captures')->where('id', $id)->update(['low_stock_threshold' => 99]),
            'position' => fn () => DB::table('inventory_analytics_positions')->where('capture_id', $id)->update(['available_qty' => 0]),
            'delete' => fn () => DB::table('inventory_analytics_allocations')->where('capture_id', $id)->delete(),
            'append' => fn () => DB::table('inventory_analytics_source_watermarks')->insert(['capture_id' => $id, 'source_code' => 'forged', 'source_row_count' => 0, 'validation_code' => 1])] as $name => $write) {
            try {
                $write();
                $this->fail('Published '.$name.' mutation should fail.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
        }
        $migration = require database_path('migrations/2026_12_08_160003_create_inventory_analytics_3.php');
        try {
            $migration->down();
            $this->fail('Populated rollback must fail.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('retain', $e->getMessage());
        }
        $this->assertDatabaseCount('inventory_analytics_captures', 1);
        $this->assertSame(82, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_failed_capture_rolls_back_every_fact_and_same_slot_can_recover(): void
    {
        $f = $this->fixture();
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $isolated = clone $dispatcher;
        $isolated->listen(QueryExecuted::class, function ($event): void {
            if (str_starts_with(strtolower($event->sql), 'insert into') && str_contains($event->sql, 'inventory_analytics_allocations')) {
                throw new RuntimeException('Synthetic capture failure');
            }
        });
        $connection->setEventDispatcher($isolated);
        try {
            $this->capture($f);
            $this->fail('Capture should fail.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Synthetic capture failure', $e->getMessage());
        } finally {
            $connection->setEventDispatcher($dispatcher);
        }
        foreach (['captures', 'products', 'positions', 'position_values', 'allocations'] as $table) {
            $this->assertDatabaseCount('inventory_analytics_'.$table, 0);
        }
        $this->capture($f);
        $this->assertDatabaseCount('inventory_analytics_captures', 1);
        $this->assertSame(82, $f['inventory']->fresh()->reserved_quantity);
    }

    public function test_late_capture_never_backdates_observations_and_missing_opening_has_no_percentage(): void
    {
        $f = $this->fixture();
        CarbonImmutable::setTestNow('2026-12-08 06:00:00 UTC');
        $id = app(InventorySnapshotCapture::class)->capture($f['owner'], CarbonImmutable::parse('2026-12-08 01:00:00 UTC'));
        $header = DB::table('inventory_analytics_captures')->find($id);
        $this->assertStringStartsWith('2026-12-08 06:00:00', $header->observed_at);
        $this->assertStringStartsWith('2026-12-08 01:00:00', $header->scheduled_for);
        $h = $this->history($f['owner']);
        $this->assertSame('No comparison', $h['inventory_units']['trend']['label']);
        $this->assertFalse($h['inventory_units']['comparisonValid']);
        $this->assertStringContainsString('incomplete interval', $h['inventory_units']['label']);
    }

    public function test_manual_and_scheduled_capture_guards_fail_closed(): void
    {
        $f = $this->fixture();
        $this->artisan('inventory:analytics-capture', ['--actor' => $f['owner']->id])->assertFailed();
        $this->artisan('inventory:analytics-capture', ['--scheduled' => true])->assertFailed();
        $this->assertDatabaseCount('inventory_analytics_captures', 0);
        $this->artisan('inventory:analytics-capture', ['--actor' => $f['owner']->id, '--expected-environment' => 'testing', '--expected-database' => DB::connection()->getDatabaseName(), '--confirm' => 'CAPTURE-OBSERVATION'])->assertSuccessful();
        $this->assertDatabaseCount('inventory_analytics_captures', 1);
        $this->app->instance('env', 'production');
        $this->expectException(RuntimeException::class);
        app(CaptureGuard::class)->assertAllowed();
    }

    public function test_analytics_reads_are_batched_not_per_card_or_point(): void
    {
        $f = $this->fixture();
        for ($hour = 0; $hour <= 12; $hour++) {
            CarbonImmutable::setTestNow('2026-12-08 '.str_pad((string) $hour, 2, '0', STR_PAD_LEFT).':00:00 UTC');
            $this->capture($f);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $started = hrtime(true);
        $h = $this->history($f['owner']);
        $elapsed = (hrtime(true) - $started) / 1e6;
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();
        $analyticsReads = $queries->filter(fn ($q) => str_contains($q['query'], 'inventory_analytics_'));
        $this->assertLessThanOrEqual(6, $analyticsReads->count());
        $this->assertCount(12, $h['inventory_units']['values']);
        $this->assertSame(109, $h['inventory_units']['value']);
        if (! is_dir(base_path('.codex'))) {
            mkdir(base_path('.codex'), 0777, true);
        }
        file_put_contents(base_path('.codex/analytics-query-'.DB::getDriverName().'.json'), json_encode(['queries' => $analyticsReads->count(), 'elapsed_ms' => $elapsed, 'driver' => DB::getDriverName()], JSON_PRETTY_PRINT));
    }

    private function pendingClone(int $capture): int
    {
        $row = (array) DB::table('inventory_analytics_captures')->find($capture);
        unset($row['id']);
        $row['capture_key'] .= ':synthetic';
        $row['scheduled_for'] = $row['observed_at'] = $row['read_started_at'] = $row['read_completed_at'] = '2026-12-08 01:00:00.000000';
        $row['published_at'] = null;
        $id = DB::table('inventory_analytics_captures')->insertGetId($row);
        foreach (['products', 'warehouses', 'accounts', 'positions', 'position_values', 'transit_positions', 'transit_values', 'allocations', 'source_watermarks'] as $table) {
            foreach (DB::table('inventory_analytics_'.$table)->where('capture_id', $capture)->get() as $fact) {
                $fact = (array) $fact;
                $fact['capture_id'] = $id;
                DB::table('inventory_analytics_'.$table)->insert($fact);
            }
        }

        return $id;
    }

    public function test_one_incomplete_location_does_not_suppress_another_verified_observed_location(): void
    {
        $f = $this->fixture();
        $other = Warehouse::factory()->create(['code' => 'SYNTHETIC']);
        ProductInventory::factory()->create(['product_id' => $f['product']->id, 'warehouse_id' => $other->id, 'available_quantity' => 5, 'reserved_quantity' => 0, 'damaged_quantity' => 0]);
        $id = $this->pendingClone($this->capture($f));
        DB::table('inventory_analytics_positions')->where('capture_id', $id)->where('inventory_id', $f['inventory']->id)->update(['qc_qty' => null, 'qc_coverage' => 0]);
        DB::table('inventory_analytics_captures')->where('id', $id)->update(['published_at' => '2026-12-08 01:00:00.000000']);
        CarbonImmutable::setTestNow('2026-12-08 01:00:00 UTC');
        $h = $this->history($f['owner']);
        $this->assertSame(5, $h['warehouse:SYNTHETIC']['value']);
        $this->assertArrayNotHasKey('warehouse:MAIN', $h);
        $this->assertArrayNotHasKey('inventory_units', $h);
        $this->assertSame(23, $h['sellable_inventory']['value']);
        $this->assertSame(2, $h['damaged']['value']);
    }

    public function test_capture_qualified_foreign_keys_and_known_unknown_constraints_are_enforced(): void
    {
        $f = $this->fixture();
        $capture = $this->capture($f);
        $id = $this->pendingClone($capture);
        foreach ([fn () => DB::table('inventory_analytics_positions')->where('capture_id', $id)->update(['warehouse_id' => 999999]),
            fn () => DB::table('inventory_analytics_positions')->where('capture_id', $id)->update(['available_qty' => 1]),
            fn () => DB::table('inventory_analytics_position_values')->where('capture_id', $id)->update(['average_cost' => -1]),
            fn () => DB::table('inventory_analytics_positions')->where('capture_id', $id)->update(['available_qty' => null, 'available_coverage' => 1])] as $write) {
            try {
                $write();
                $this->fail('Invalid temporal fact must fail.');
            } catch (QueryException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $this->assertNull(DB::table('inventory_analytics_captures')->where('id', $id)->value('published_at'));
    }

    public function test_transit_is_counted_once_and_observed_values_retain_their_original_recorded_costs(): void
    {
        $f = $this->fixture();
        $first = $this->capture($f);
        $destination = Warehouse::factory()->create();
        $service = app(StockTransferService::class);
        $transfer = $service->createDraft(new CreateStockTransferData(
            sourceWarehouseId: $f['warehouse']->id, destinationWarehouseId: $destination->id, transferDate: '2026-12-08',
            items: [new StockTransferItemData($f['product']->id, 2)], idempotencyKey: (string) str()->uuid(),
        ), $f['owner']);
        $service->dispatch($transfer, (string) str()->uuid(), $f['owner']);
        CarbonImmutable::setTestNow('2026-12-08 01:00:00 UTC');
        $id = $this->capture($f);
        $h = $this->history($f['owner']);
        $this->assertSame(109, $h['inventory_units']['value']);
        $this->assertSame(107, $h['warehouse:MAIN']['value']);
        $this->assertSame('12779.9618', $h['inventory_value']['value']);
        $this->assertDatabaseHas('inventory_analytics_transit_positions', ['capture_id' => $id, 'source_kind' => 'transfer', 'outstanding_qty' => 2]);
        $f['inventory']->refresh()->update(['average_cost' => '999.0000']);
        $this->assertSame('125.1234', number_format((float) DB::table('inventory_analytics_position_values')->where('capture_id', $first)->value('average_cost'), 4, '.', ''));
        $this->assertSame(82, (int) DB::table('inventory_reservations')->where('status', 'active')->sum('quantity'));
    }
}
