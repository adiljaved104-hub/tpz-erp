<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Dashboard\InventoryHistoryService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class InventoryHistoryTest extends TestCase
{
    public function test_denied_inventory_permission_returns_no_history_before_reading_stock(): void
    {
        $this->mock(InventoryAuthorization::class, function ($mock): void {
            $mock->shouldReceive('allows')->once()->andReturnFalse();
        });
        $this->assertSame([], app(InventoryHistoryService::class)->forUser(new User, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-02')));
    }

    private function row(): object
    {
        return (object) ['available_quantity' => 8, 'reserved_quantity' => 2, 'damaged_quantity' => 1, 'qc_pending_quantity' => 0, 'marketplace_non_sellable_quantity' => 0, 'average_cost' => '120.0000', 'qc_pending_value' => '0.0000', 'marketplace_non_sellable_value' => '0.0000'];
    }

    private function movements(): array
    {
        return [(object) ['id' => 1, 'occurred_at' => '2026-12-01 10:00:00', 'available_before' => 0, 'available_after' => 10, 'available_delta' => 10, 'reserved_before' => 0, 'reserved_after' => 0, 'reserved_delta' => 0, 'damaged_before' => 0, 'damaged_after' => 0, 'damaged_delta' => 0, 'average_cost_before' => null, 'average_cost_after' => '100.0000'],
            (object) ['id' => 2, 'occurred_at' => '2026-12-02 10:00:00', 'available_before' => 10, 'available_after' => 8, 'available_delta' => -2, 'reserved_before' => 0, 'reserved_after' => 2, 'reserved_delta' => 2, 'damaged_before' => 0, 'damaged_after' => 1, 'damaged_delta' => 1, 'average_cost_before' => '100.0000', 'average_cost_after' => '120.0000']];
    }

    public function test_selected_instants_use_recorded_balances_and_costs_not_current_cost(): void
    {
        $history = app(InventoryHistoryService::class)->statesAt($this->row(), $this->movements(), [], [CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'), CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC')], true);
        $this->assertSame(10, $history[0]['available']);
        $this->assertSame('100.0000', $history[0]['cost']);
        $this->assertSame(6, $history[1]['available'] - $history[1]['reserved']);
        $this->assertSame('120.0000', $history[1]['cost']);
        $this->assertSame(1, $history[1]['damaged']);
    }

    public function test_missing_origin_gap_and_projection_drift_are_unavailable(): void
    {
        $service = app(InventoryHistoryService::class);
        $point = [CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC')];
        $this->assertNull($service->statesAt($this->row(), [], [], $point, false));
        $this->assertNull($service->statesAt($this->row(), $this->movements(), [], [CarbonImmutable::parse('2026-11-01', 'UTC')], false));
        $moves = $this->movements();
        $moves[1]->available_before = 9;
        $this->assertNull($service->statesAt($this->row(), $moves, [], $point, false));
        $row = $this->row();
        $row->available_quantity = 11;
        $this->assertNull($service->statesAt($row, $this->movements(), [], $point, false));
    }

    public function test_qc_bucket_history_is_separate_and_reconciled(): void
    {
        $row = $this->row();
        $row->qc_pending_quantity = 3;
        $row->qc_pending_value = '90.0000';
        $buckets = [2 => [(object) ['bucket' => 'qc_pending', 'quantity_before' => 0, 'quantity_after' => 3, 'quantity_delta' => 3, 'value_before' => '0.0000', 'value_after' => '90.0000', 'value_delta' => '90.0000']]];
        $history = app(InventoryHistoryService::class)->statesAt($row, $this->movements(), $buckets, [CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'), CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC')], true);
        $this->assertSame(0, $history[0]['qc_pending']);
        $this->assertSame(3, $history[1]['qc_pending']);
        $this->assertSame('90.0000', $history[1]['qc_value']);
        $this->assertNull(app(InventoryHistoryService::class)->statesAt($row, $this->movements(), [], [CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC')], false));
    }

    private function coverage(array $rows, array $moves, array $buckets = []): array
    {
        $start = CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC');
        $end = CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC');
        foreach ($rows as $i => $row) {
            $row->id ??= $i + 1;
            $row->warehouse_id ??= $i + 1;
        }
        foreach ($moves as $move) {
            $move->product_inventory_id ??= 1;
        }

        return app(InventoryHistoryService::class)->evaluate($rows, $moves, $buckets, [1 => 'MAIN', 2 => 'AMAZON'], [$start->subSecond(), $end->subSecond()], true, $start, $end);
    }

    public function test_cost_failure_does_not_suppress_verified_quantities(): void
    {
        $moves = $this->movements();
        $moves[1]->average_cost_before = '999.0000';
        $result = $this->coverage([$this->row()], $moves);
        $this->assertSame(9, $result['inventory_units']['value']);
        $this->assertSame(6, $result['sellable_inventory']['value']);
        $this->assertSame(9, $result['warehouse:MAIN']['value']);
        $this->assertArrayNotHasKey('inventory_value', $result);
    }

    public function test_reservation_failure_only_suppresses_metrics_that_require_it(): void
    {
        $row = $this->row();
        $row->reserved_quantity = 3;
        $result = $this->coverage([$row], $this->movements());
        $this->assertSame(1, $result['damaged']['value']);
        $this->assertSame(9, $result['inventory_units']['value']);
        $this->assertSame('1080.0000', $result['inventory_value']['value']);
        $this->assertArrayNotHasKey('sellable_inventory', $result);
    }

    public function test_incomplete_warehouse_never_suppresses_another_or_creates_a_partial_total(): void
    {
        $bad = $this->row();
        $bad->available_quantity = 99;
        $good = $this->row();
        $otherMoves = $this->movements();
        foreach ($otherMoves as $move) {
            $move->id += 10;
            $move->product_inventory_id = 2;
        }
        $result = $this->coverage([$bad, $good], [...$this->movements(), ...$otherMoves]);
        $this->assertArrayNotHasKey('inventory_units', $result);
        $this->assertArrayNotHasKey('sellable_inventory', $result);
        $this->assertArrayNotHasKey('warehouse:MAIN', $result);
        $this->assertSame(9, $result['warehouse:AMAZON']['value']);
        $this->assertSame(2, $result['damaged']['value']);
        $this->assertSame(0, $result['qc_pending']['value']);
    }

    public function test_old_break_before_a_verified_opening_does_not_invalidate_the_complete_tail(): void
    {
        $moves = $this->movements();
        $moves[0]->available_before = 99; // old self-inconsistent record
        $point = [CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC')];
        $fields = app(InventoryHistoryService::class)->fieldsAt($this->row(), $moves, [], $point, true);
        $this->assertSame([8], $fields['available']);
        $earlier = app(InventoryHistoryService::class)->fieldsAt($this->row(), $moves, [], [CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC')], true);
        $this->assertNull($earlier['available']);
    }

    public function test_zero_pooled_stock_does_not_require_an_invented_average_cost(): void
    {
        $row = $this->row();
        $row->available_quantity = 0;
        $row->reserved_quantity = 0;
        $row->damaged_quantity = 0;
        $row->average_cost = null;
        $move = $this->movements()[0];
        $move->available_after = 0;
        $move->available_delta = 0;
        $move->average_cost_after = null;
        $result = $this->coverage([$row], [$move]);
        $this->assertSame('0.0000', $result['inventory_value']['value']);
        $row->available_quantity = 1;
        $move->available_after = 1;
        $move->available_delta = 1;
        $unknown = $this->coverage([$row], [$move]);
        $this->assertArrayNotHasKey('inventory_value', $unknown);
        $this->assertSame(1, $unknown['inventory_units']['value']);
    }

    public function test_bucket_quantity_does_not_depend_on_bucket_value_and_unknown_opening_is_rejected(): void
    {
        $row = $this->row();
        $row->qc_pending_quantity = 3;
        $row->qc_pending_value = '90.0000';
        $move = $this->movements()[0];
        $bucket = (object) ['stock_movement_id' => 1, 'bucket' => 'qc_pending', 'quantity_before' => 0, 'quantity_after' => 3, 'quantity_delta' => 3, 'value_before' => '0.0000', 'value_after' => '80.0000', 'value_delta' => '80.0000'];
        $result = $this->coverage([$row], $this->movements(), [$bucket]);
        $this->assertSame(3, $result['qc_pending']['value']);
        $this->assertSame(12, $result['inventory_units']['value']);
        $this->assertArrayNotHasKey('inventory_value', $result);
        $start = CarbonImmutable::parse('2026-11-01', 'UTC');
        $moves = $this->movements();
        foreach ($moves as $movement) {
            $movement->product_inventory_id = 1;
        }
        $unknown = app(InventoryHistoryService::class)->evaluate([$row], $moves, [$bucket], [1 => 'MAIN'], [$start, $start->addDay()], true, $start, $start->addDay());
        $this->assertArrayNotHasKey('qc_pending', $unknown);
    }

    public function test_zero_origins_require_proven_row_birth_and_complete_reconciliation(): void
    {
        $row = $this->row();
        $row->id = 1;
        $row->warehouse_id = 1;
        $row->created_at = '2026-12-01 10:00:00';
        $moves = $this->movements();
        foreach ($moves as $move) {
            $move->product_inventory_id = 1;
        }
        $start = CarbonImmutable::parse('2026-11-01', 'UTC');
        $end = CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC');
        $service = app(InventoryHistoryService::class);
        $known = $service->evaluate([$row], $moves, [], [1 => 'MAIN'], [$start, $end], true, $start, $end);
        $this->assertSame(9, $known['warehouse:MAIN']['value']);
        $this->assertSame('No comparison', $known['warehouse:MAIN']['trend']['label']);
        $row->created_at = '2026-12-02 10:00:00'; // a backdated movement is not a proven new-row origin
        $unknown = $service->evaluate([$row], $moves, [], [1 => 'MAIN'], [$start, $end], true, $start, $end);
        $this->assertArrayNotHasKey('warehouse:MAIN', $unknown);
        $row->created_at = '2026-12-01 10:00:00';
        $moves[0]->available_before = 5;
        $moves[0]->available_delta = 5;
        $carried = $service->evaluate([$row], $moves, [], [1 => 'MAIN'], [$start, $end], true, $start, $end);
        $this->assertArrayNotHasKey('warehouse:MAIN', $carried);
    }

    public function test_operational_colors_and_zero_comparisons_do_not_fabricate_percentages(): void
    {
        $service = app(InventoryHistoryService::class);
        $start = CarbonImmutable::parse('2026-12-01', 'UTC');
        $end = $start->addDay();
        $this->assertSame('bad', $service->series([3], 1, true, $start, $end)['trend']['tone']);
        $this->assertSame('good', $service->series([1], 3, true, $start, $end)['trend']['tone']);
        $this->assertSame('neutral', $service->series(['120.0000'], '100.0000', false, $start, $end)['trend']['tone']);
        $this->assertSame('No comparison', $service->series([1], 0, false, $start, $end)['trend']['label']);
        $this->assertSame('0%', $service->series([0], 0, false, $start, $end)['trend']['label']);
    }
}
