@props(['branding'])
<div class="tpz-enterprise-mark" data-auth-branding aria-label="TPZ ONE">
    @if(filled($branding['logo_url'] ?? null))
        <img src="{{ $branding['logo_url'] }}" alt="Tech Point Zone" class="tpz-enterprise-mark-logo" />
    @else
        <strong class="tpz-enterprise-mark-monogram">TPZ</strong>
    @endif
    <div class="tpz-enterprise-mark-name">TPZ <span>ONE</span></div>
    <span class="sr-only">{{ $branding['title'] }} · {{ $branding['subtitle'] }}</span>
</div>