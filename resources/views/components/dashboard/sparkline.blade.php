@props(['values' => [], 'label' => 'Activity in the selected period', 'decimal' => false])
@php
    $points = array_values(array_map($decimal ? 'floatval' : 'intval', $values));
    $maximum = $points === [] ? 0 : max($points);
    $coordinates = [];
    foreach ($points as $i => $value) {
        $coordinates[] = [count($points) === 1 ? 50 : 2 + 96 * $i / (count($points) - 1), $maximum > 0 ? 27 - 23 * $value / $maximum : 27];
    }
    if (count($points) === 1) {
        $y = $maximum > 0 ? 4 : 27;
        $coordinates = [[2, $y], [98, $y]];
    }
    $line = '';
    foreach ($coordinates as $i => [$x, $y]) {
        if ($i === 0) {
            $line = 'M '.$x.' '.$y;
            continue;
        }
        [$previousX, $previousY] = $coordinates[$i - 1];
        $third = ($x - $previousX) / 3;
        // Controls stay within each pair's bounds: smoothing never invents an
        // overshooting peak, and the line passes through every actual sample.
        $line .= ' C '.($previousX + $third).' '.$previousY.' '.($x - $third).' '.$y.' '.$x.' '.$y;
    }
    $gradient = 'tpz-sparkline-'.str()->uuid();
@endphp
@if($points !== [])
    <svg class="tpz-kpi-sparkline" viewBox="0 0 100 32" role="img" aria-label="{{ $label }}: {{ implode(', ', $points) }}" preserveAspectRatio="none">
        <title>{{ $label }}: {{ implode(', ', $points) }}</title>
        <defs>
            <linearGradient id="{{ $gradient }}" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stop-color="currentColor" stop-opacity=".22" />
                <stop offset="100%" stop-color="currentColor" stop-opacity="0" />
            </linearGradient>
        </defs>
        <path class="tpz-kpi-sparkline-area" d="{{ $line }} L 98 32 L 2 32 Z" fill="url(#{{ $gradient }})" stroke="none" />
        <path class="tpz-kpi-sparkline-line" d="{{ $line }}" fill="none" stroke="currentColor" stroke-width="1.8" vector-effect="non-scaling-stroke" stroke-linecap="round" stroke-linejoin="round" />
    </svg>
@else
    <small class="tpz-history-unavailable">Historical trend unavailable</small>
@endif
