<?php

namespace Tests\Feature\Dashboard;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class KpiSparklinePresentationTest extends TestCase
{
    public function test_curve_keeps_actual_samples_and_uses_an_independent_gradient(): void
    {
        $html = Blade::render('<x-dashboard.sparkline :values="$values" label="Actual activity" />', ['values' => [0, 4, 0]]);
        $this->assertStringContainsString('Actual activity: 0, 4, 0', $html);
        $this->assertStringContainsString('M 2 27 C 18 27 34 4 50 4 C 66 4 82 27 98 27', $html);
        $this->assertStringContainsString('tpz-kpi-sparkline-area', $html);
        $this->assertStringContainsString('stop-opacity=".22"', $html);
        preg_match('/linearGradient id="([^"]+)"/', $html, $first);
        $other = Blade::render('<x-dashboard.sparkline :values="[0, 1]" />');
        $this->assertStringNotContainsString('id="'.$first[1].'"', $other);
    }

    public function test_zero_single_point_and_missing_history_are_not_fabricated(): void
    {
        $zero = Blade::render('<x-dashboard.sparkline :values="[0, 0]" />');
        $this->assertStringContainsString('M 2 27 C 34 27 66 27 98 27', $zero);
        $single = Blade::render('<x-dashboard.sparkline :values="[7]" />');
        $this->assertStringContainsString('M 2 4 C 34 4 66 4 98 4', $single);
        $missing = Blade::render('<x-dashboard.sparkline :values="[]" />');
        $this->assertStringContainsString('Historical trend unavailable', $missing);
        $this->assertStringNotContainsString('tpz-kpi-sparkline-line', $missing);
    }
}
