@props(['values' => [], 'label' => 'Activity in the selected period'])
@php
    $points = array_values(array_map('intval', $values));
    $maximum = $points === [] ? 0 : max($points);
    $coordinates = [];
    foreach ($points as $i => $value) {
        $coordinates[] = (count($points) === 1 ? 50 : 2 + 96 * $i / (count($points) - 1)).','.($maximum > 0 ? 27 - 23 * $value / $maximum : 27);
    }
    if (count($points) === 1) {
        $y = $maximum > 0 ? 4 : 27;
        $coordinates = ['2,'.$y, '98,'.$y];
    }
@endphp
@if($points !== [])
    <svg class="tpz-kpi-sparkline" viewBox="0 0 100 32" role="img" aria-label="{{ $label }}: {{ implode(', ', $points) }}" preserveAspectRatio="none">
        <title>{{ $label }}: {{ implode(', ', $points) }}</title>
        <polyline points="{{ implode(' ', $coordinates) }}" fill="none" stroke="currentColor" stroke-width="1.8" vector-effect="non-scaling-stroke" stroke-linecap="round" stroke-linejoin="round" />
    </svg>
@else
    <small class="tpz-history-unavailable">Historical trend unavailable</small>
@endif
