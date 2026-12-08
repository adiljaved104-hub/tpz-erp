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
