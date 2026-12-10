<?php

namespace Tests\Feature\InventoryAnalytics;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class InventoryObservationPresentationTest extends TestCase
{
    public function test_observations_use_actual_time_spacing_and_one_observation_is_a_dot(): void
    {
        $html = Blade::render('<x-dashboard.sparkline :values="[0,10,0]" :timestamps="$times" label="Observed snapshots" />', ['times' => ['2026-12-09 00:00:00', '2026-12-09 01:00:00', '2026-12-09 10:00:00']]);
        $this->assertStringContainsString('11.6 4', $html);
        $this->assertStringContainsString('Observed snapshots: 0, 10, 0', $html);
        $single = Blade::render('<x-dashboard.sparkline :values="[7]" :timestamps="[\'2026-12-09 01:00:00\']" />');
        $this->assertStringContainsString('<circle', $single);
        $this->assertStringNotContainsString('tpz-kpi-sparkline-line', $single);
    }
}
