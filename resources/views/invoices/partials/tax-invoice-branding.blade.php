@if(count($footerBranding['entries'] ?? []) > 0)
    <div class="branding-strip">
        <table class="branding-logos"><tr>
            @if($qrCodeDataUri ?? null)
                <td class="authenticity-footer-cell"><div class="authenticity-footer-art"><img src="{{ $qrCodeDataUri }}" alt="Invoice verification QR code"></div><div class="authenticity-footer-caption" aria-label="Verify Invoice Authenticity">Verify</div></td>
            @endif
            @foreach($footerBranding['entries'] as $entry)
                <td style="width: {{ 100 / (count($footerBranding['entries']) + (($qrCodeDataUri ?? null) ? 1 : 0)) }}%">
                    <div class="brand-art"><img src="{{ $entry['image'] }}" alt="{{ $entry['label'] }}"></div>
                    <div class="brand-caption">{{ $entry['caption'] }}</div>
                </td>
            @endforeach
        </tr></table>
        @if(filled($footerBranding['statement_en']) || filled($footerBranding['statement_ar']))
            <table class="branding-statement"><tr><td>{{ $footerBranding['statement_en'] }}</td><td class="{{ $arClass }}">{{ $isPdf ? app(\App\Services\Invoices\InvoiceFooterBrandingService::class)->preserveLatinRuns($ar($footerBranding['statement_ar'])) : $footerBranding['statement_ar'] }}</td></tr></table>
        @endif
    </div>
@elseif($qrCodeDataUri ?? null)
    <div class="authenticity-only">
        <table class="branding-logos"><tr><td class="authenticity-footer-cell" style="width:16mm"><div class="authenticity-footer-art"><img src="{{ $qrCodeDataUri }}" alt="Invoice verification QR code"></div><div class="authenticity-footer-caption" aria-label="Verify Invoice Authenticity">Verify</div></td></tr></table>
    </div>
@endif
