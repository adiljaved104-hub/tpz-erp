@props(['label' => '—'])
@php
    $label = (string) ($label ?? '—');
    $tone = \App\Support\WorkspaceVisuals::platformTone($label);
    $mark = match ($tone) {
        'amazon' => 'a', 'noon' => 'n', 'temu' => 'T', 'trendyol' => 't',
        'whatsapp' => 'W', 'sharafdg' => 'DG', 'carrefour' => 'C', 'microless' => 'M',
        default => null,
    };
@endphp
<span {{ $attributes->class(['tpz-platform-badge', 'tpz-platform-badge--'.$tone]) }}>
    <span class="tpz-platform-mark" aria-hidden="true">
        @if($mark){{ $mark }}@else<x-filament::icon :icon="$tone === 'website' ? 'heroicon-o-globe-alt' : 'heroicon-o-shopping-bag'" />@endif
    </span>
    <span>{{ $label }}</span>
</span>
