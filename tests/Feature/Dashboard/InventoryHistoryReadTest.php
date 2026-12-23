<?php

namespace Tests\Feature\Dashboard;

use App\Enums\EmployeeRole;
use App\Enums\InventoryPermission;
use App\Models\ProductInventory;
use App\Models\StockMovement;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Dashboard\InventoryHistoryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ResponsibilityTestFoundation;
use Tests\TestCase;

class InventoryHistoryReadTest extends TestCase
{
    use RefreshDatabase;
    use ResponsibilityTestFoundation;

    public function test_scoped_read_reconstructs_selected_range_and_valuation_in_bounded_queries(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $row = ProductInventory::factory()->create(['available_quantity' => 8, 'reserved_quantity' => 2, 'damaged_quantity' => 1, 'average_cost' => '120.0000', 'qc_pending_quantity' => 0, 'qc_pending_value' => '0.0000', 'marketplace_non_sellable_quantity' => 0, 'marketplace_non_sellable_value' => '0.0000']);
        $base = ['product_inventory_id' => $row->id, 'product_id' => $row->product_id, 'warehouse_id' => $row->warehouse_id, 'actor_user_id' => $owner->id];
        StockMovement::factory()->create($base + ['occurred_at' => '2026-12-01 10:00:00', 'available_before' => 0, 'available_after' => 10, 'available_delta' => 10, 'reserved_before' => 0, 'reserved_after' => 0, 'reserved_delta' => 0, 'damaged_before' => 0, 'damaged_after' => 0, 'damaged_delta' => 0, 'average_cost_before' => null, 'average_cost_after' => '100.0000']);
        StockMovement::factory()->create($base + ['occurred_at' => '2026-12-03 10:00:00', 'available_before' => 10, 'available_after' => 8, 'available_delta' => -2, 'reserved_before' => 0, 'reserved_after' => 2, 'reserved_delta' => 2, 'damaged_before' => 0, 'damaged_after' => 1, 'damaged_delta' => 1, 'average_cost_before' => '100.0000', 'average_cost_after' => '120.0000']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $result = app(InventoryHistoryService::class)->forUser($owner, CarbonImmutable::parse('2026-12-02', 'UTC'), CarbonImmutable::parse('2026-12-04', 'UTC'));
        $queryLog = collect(DB::getQueryLog());
        $queries = $queryLog->pluck('query');
        DB::disableQueryLog();
        $this->assertSame(9, $result['inventory_units']['value']);
        $this->assertSame(6, $result['sellable_inventory']['value']);
        $this->assertSame('1080.0000', $result['inventory_value']['value']);
        $this->assertSame(10, $result['sellable_inventory']['values'][0]);
        $this->assertCount(12, $result['sellable_inventory']['values']);
        $this->assertSame(1, $queries->filter(fn ($query) => str_contains($query, 'from "stock_movements"') || str_contains($query, 'from `stock_movements`'))->count());
        $historyTables = ['stock_movements', 'stock_movement_bucket_changes', 'warehouses', 'stock_transfer_items', 'marketplace_return_removal_items'];
        $historyQueries = $queryLog->filter(fn (array $entry) => collect($historyTables)->contains(
            fn (string $table) => str_contains($entry['query'], 'from "'.$table.'"') || str_contains($entry['query'], 'from `'.$table.'`'),
        ));
        $this->assertCount(5, $historyQueries);
        $this->assertSame(0, $historyQueries->sum(fn (array $entry) => count($entry['bindings'])), 'Internal history IDs should not consume SQL bind parameters.');

        $earlier = app(InventoryHistoryService::class)->forUser($owner, CarbonImmutable::parse('2026-11-01', 'UTC'), CarbonImmutable::parse('2026-11-02', 'UTC'));
        $this->assertArrayNotHasKey('inventory_units', $earlier);
        $this->assertStringContainsString('incomplete', $earlier['reason']);
    }

    public function test_nonfinancial_reader_never_selects_historical_cost_columns(): void
    {
        $owner = $this->responsibilityUser(EmployeeRole::Owner);
        $this->mock(InventoryAuthorization::class, function ($mock): void {
            $mock->shouldReceive('allows')->andReturnUsing(fn ($user, $permission) => $permission !== InventoryPermission::ViewFinancials);
        });
        $row = ProductInventory::factory()->create(['available_quantity' => 1, 'reserved_quantity' => 0, 'damaged_quantity' => 0]);
        StockMovement::factory()->create(['product_inventory_id' => $row->id, 'actor_user_id' => $owner->id, 'available_before' => 0, 'available_after' => 1, 'available_delta' => 1, 'reserved_before' => 0, 'reserved_after' => 0, 'reserved_delta' => 0, 'occurred_at' => '2026-12-01 10:00:00']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $result = app(InventoryHistoryService::class)->forUser($owner, CarbonImmutable::parse('2026-12-02', 'UTC'), CarbonImmutable::parse('2026-12-03', 'UTC'));
        $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
        DB::disableQueryLog();
        $this->assertArrayNotHasKey('inventory_value', $result);
        foreach (['average_cost', 'qc_pending_value', 'value_before', 'value_after'] as $column) {
            $this->assertStringNotContainsString($column, $queries);
        }
        $this->assertSame(1, $result['inventory_units']['value']);
    }

    public function test_employee_history_never_substitutes_physical_company_balances(): void
    {
        $staff = $this->responsibilityUser(EmployeeRole::Staff);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $result = app(InventoryHistoryService::class)->forUser($staff, CarbonImmutable::parse('2026-12-01', 'UTC'), CarbonImmutable::parse('2026-12-02', 'UTC'));
        $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
        DB::disableQueryLog();
        $this->assertArrayNotHasKey('inventory_value', $result);
        $this->assertArrayNotHasKey('inventory_units', $result);
        $this->assertStringNotContainsString('stock_movements', $queries);
    }
}
