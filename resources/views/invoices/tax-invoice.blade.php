<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $invoice->invoice_number }}</title>
    <style>
        @page { size: A4 portrait; margin: 6mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #fff; color: #171715; font-family: "DejaVu Sans", sans-serif; font-size: 10.5pt; line-height: 1.3; }
        table { border-collapse: collapse; width: 100%; }
        td, th { vertical-align: top; }
        .arabic, .arabic-pdf { font-family: "DejaVu Sans", sans-serif; text-align: right; white-space: pre-line; }
        .arabic { direction: rtl; unicode-bidi: embed; }
        .arabic-pdf { direction: ltr; unicode-bidi: bidi-override; }
        .document-header { table-layout: fixed; }
        .document-header td { vertical-align: middle; padding: 0 1mm .5mm; }
        .logo { height: auto; max-height: 25mm; max-width: 44mm; width: auto; }
        .company-name { color: #171715; font-size: 13.5pt; font-weight: bold; line-height: 1.12; text-transform: uppercase; }
        .company-name-ar { color: #171715; font-size: 10.5pt; font-weight: normal; margin-top: 1mm; }
        .copy-label { font-size: 8.5pt; font-weight: bold; margin: 0 0 1mm; text-align: right; }
        .title { color: #171715; font-size: 28pt; font-weight: bold; text-align: right; line-height: 1; white-space: nowrap; }
        .title-ar { color: #171715; font-size: 20pt; font-weight: bold; margin-top: 1.5mm; }
        .seller-details { font-size: 10.5pt; line-height: 1.05; margin-top: 0; table-layout: fixed; }
        .seller-details td { width: 50%; padding: .25mm 1mm; }
        .seller-details .right { text-align: right; padding-left: 2mm; }
        .address { white-space: pre-line; }
        .registration { font-size: 10pt; line-height: 1.08; table-layout: fixed; }
        .registration td { padding-top: .4mm; }
        .registration .label-en { width: 39%; text-align: left; }
        .registration .label-ar { text-align: right; width: 22%; padding-right: 1mm; }
        .registration .value { padding-left: 1mm; width: 39%; white-space: nowrap; }
        .registration .value { font-weight: bold; text-align: right; }
        .contact-label { color: #3e3b35; display: inline-block; width: 19mm; }
        .rule { border-top: 1px solid #ad915d; margin: 1.5mm 0; }
        .details-shell { table-layout: fixed; margin-bottom: .5mm; }
        .details-shell > tbody > tr > td:first-child { padding-right: 2mm; width: 56%; }
        .details-shell > tbody > tr > td:last-child { padding-left: 2mm; width: 44%; }
        .section-label { color: #90733d; font-size: 10.5pt; font-weight: bold; margin-bottom: 1mm; }
        .fields { table-layout: fixed; }
        .fields { line-height: 1; }
        .fields td { padding: .1mm .5mm; }
        .fields .label { color: #34312b; width: 27%; }
        .fields .value { border-bottom: .5px solid #d6c9aa; width: 73%; overflow-wrap: break-word; }
        .details-shell > tbody > tr > td:last-child .fields .label { width: 41%; }
        .details-shell > tbody > tr > td:last-child .fields .value { width: 59%; }
        .items-heading { border-top: 1px solid #c5ae79; margin: 0; padding: .3mm 0; }
        .items { margin-bottom: 0; table-layout: fixed; }
        .items thead { display: table-header-group; }
        .items tr { page-break-inside: avoid; }
        .items th { background: #f1e4c2; border-top: 1px solid #ad915d; border-bottom: 1px solid #bca36c; color: #201f1b; padding: .7mm .8mm; font-size: 10pt; line-height: 1.05; text-align: right; }
        .items th:first-child { text-align: left; color: #201f1b; }
        .items th .sub { color: #34312b; font-weight: normal; font-size: 9pt; margin-top: .6mm; }
        .items td { padding: .6mm 1mm; border-bottom: .5px solid #d6c9aa; font-size: 10.5pt; line-height: 1.08; overflow-wrap: break-word; }
        .items .num { text-align: right; }
        .items .description { color: #171715; font-family: "DejaVu Sans", sans-serif; font-size: 11pt; font-weight: 600; line-height: 1.05; white-space: pre-line; }
        .line-note { font-size: 9pt; color: #34312b; margin: 0; }
        .closing-section { margin-top: 1mm; }
        .closing-layout { table-layout: fixed; }
        .closing-layout > tbody > tr > td:first-child { width: 53%; padding-right: 5mm; }
        .closing-layout > tbody > tr > td:last-child { width: 47%; padding-left: 1mm; }
        /* Let the legal column and totals flow naturally. Keeping this complete
           table row together caused short one-item invoices to strand all
           payment details, the stamp and footer on a second page. */
        .closing-section.long-layout, .closing-layout, .closing-layout > tbody > tr { page-break-inside: auto; }
        .totals { table-layout: fixed; }
        .totals td { padding: .6mm .6mm; font-size: 10.5pt; }
        .totals .detail td:first-child, .totals .payment td:first-child, .totals .balance td:first-child { width: 38%; }
        .totals .detail .summary-ar, .totals .payment .summary-ar, .totals .balance .summary-ar { width: 25%; padding-right: 2.5mm; }
        .totals .detail td:last-child, .totals .payment td:last-child, .totals .balance td:last-child { width: 37%; padding-left: 2.5mm; }
        .totals .payment td:first-child, .totals .balance td:first-child { white-space: nowrap; }
        .totals .payment td:first-child, .totals .balance td:first-child { width: 45%; padding-right: 2mm; }
        .totals .payment td.summary-ar, .totals .balance td.summary-ar { width: 27%; padding-left: 2mm; padding-right: 2mm; }
        .totals .payment td.summary-ar, .totals .balance td.summary-ar { border-left: 1.5mm solid #fff; }
        .totals .payment td:last-child, .totals .balance td:last-child { width: 28%; padding-left: 2mm; }
        .totals .vat-note td { font-size: 9pt; color: #34312b; font-weight: normal; text-align: left; white-space: normal; padding: .5mm .6mm; }
        .items .continuation-reference { font-size: 7pt; font-weight: normal; margin-bottom: .5mm; }
        .totals td:last-child { text-align: right; white-space: nowrap; font-weight: bold; }
        .totals td.invoice-total-amount { font-size: 15pt; padding-left: 2mm; width: 50%; }
        .totals .detail td { border-bottom: .5px solid #d6c9aa; }
        .summary-ar { color: #34312b; font-size: 10pt; text-align: right; }
        .invoice-total-box { background: #f1e4c2; border: 1px solid #b59d6a; margin: 1.5mm 0; padding: 2mm; }
        .invoice-total-box table { table-layout: fixed; }
        .invoice-total-box table td:first-child { width: 50%; }
        .invoice-total-label { font-size: 11.5pt; font-weight: bold; line-height: 1.2; }
        .invoice-total-label .arabic-pdf { font-size: 11pt; margin-top: 1mm; }
        .invoice-total-amount { color: #171715; font-size: 16pt; font-weight: bold; text-align: right; white-space: nowrap; }
        .totals .payment td { border-bottom: .5px solid #d6c9aa; padding: .6mm .6mm; }
        .totals .balance td { font-weight: bold; padding-top: .7mm; }
        .stamp-slot { margin-top: .5mm; padding-top: 0; text-align: left; page-break-inside: avoid; }
        .compact-layout .document-header td { padding-bottom: .5mm; }
        .compact-layout .seller-details td { padding-top: .1mm; padding-bottom: .1mm; }
        .compact-layout .rule { margin: 1mm 0; }
        .compact-layout .items td { padding-top: .6mm; padding-bottom: .6mm; }
        .compact-layout .closing-layout > tbody > tr > td:first-child { padding-right: 2mm; width: 56%; }
        .compact-layout .closing-layout > tbody > tr > td:last-child { width: 44%; }
        .compact-layout .terms-table td { padding-top: .2mm; padding-bottom: .2mm; }
        .compact-layout .term-en, .compact-layout .term-ar { font-size: 9.5pt; line-height: 1.02; }
        .compact-layout .term-paragraph { line-height: 1.02; margin-bottom: .25mm; }
        .extended-terms { margin-top: 1mm; }
        .extended-terms .terms-table td { padding-top: .25mm; padding-bottom: .25mm; }
        .extended-terms .term-en, .extended-terms .term-ar { font-size: 9.5pt; line-height: 1.08; }
        /* Only unusually long terms on short invoices use a denser legal section.
           Normal invoices retain the approved font sizes and page margins. */
        .compact-extended .extended-terms .term-en, .compact-extended .extended-terms .term-ar { font-size: 9.5pt; line-height: 1; margin: 0; }
        .compact-extended .extended-terms .terms-table td { padding-top: .1mm; padding-bottom: .1mm; }
        .compact-extended .totals .detail td, .compact-extended .totals .payment td, .compact-extended .totals .balance td { padding-top: .5mm; padding-bottom: .5mm; }
        .compact-extended .invoice-total-box { margin: 1mm 0; padding: 1mm; }
        .compact-extended .copy-label { margin-bottom: 1mm; }
        .compact-extended .items th { padding-top: .8mm; padding-bottom: .8mm; line-height: 1.05; }
        /* Reserve real flow space for the verification footer rather than shrinking legal text.
           The long-terms sample previously left only the QR and URL on page two. */
        .compact-extended .fields { line-height: 1.05; }
        .compact-extended .fields td { padding-top: .1mm; padding-bottom: .1mm; }
        .compact-extended .items td { line-height: 1.05; padding-top: .6mm; padding-bottom: .6mm; }
        .compact-extended .items .description { line-height: 1.1; }
        .compact-extended .items th .sub { margin-top: .4mm; }
        .compact-extended .closing-layout > tbody > tr > td:first-child { width: 48%; }
        .compact-extended .closing-layout > tbody > tr > td:last-child { width: 52%; }
        .compact-extended .totals { line-height: 1.05; }
        .compact-extended .totals .detail td:first-child { width: 40%; }
        .compact-extended .totals .detail .summary-ar { width: 24%; }
        .compact-extended .totals .detail td:last-child { width: 36%; }
        .compact-extended .invoice-total-label { line-height: 1.05; }
        .compact-extended .invoice-total-label .arabic-pdf { margin-top: .4mm; }
        .compact-extended .title-ar { margin-top: .6mm; }
        .compact-extended .section-label { margin-bottom: .5mm; }
        .compact-extended .extended-terms { margin-top: .5mm; }
        .compact-extended .terms { padding-top: .5mm; }
        .compact-extended .terms-title { line-height: 1.05; }
        .compact-layout .footer { margin-top: 0; }
        .compact-layout .brand-art, .compact-layout .brand-art img { max-height: 6mm; }
        .compact-layout .brand-caption { font-size: 6.5pt; }
        .compact-layout .branding-statement { font-size: 7.5pt; }
        .stamp { height: auto; max-height: 16mm; max-width: 25mm; object-fit: contain; width: auto; }
        .verification { margin-top: 3mm; text-align: left; }
        .verification img { height: 14mm; width: 14mm; }
        .verification-caption { font-size: 8.5pt; margin-bottom: 1mm; }
        .document-page { position: relative; }
        .document-page.bottom-footer { min-height: 0; }
        .document-page.bottom-footer .closing-section.bottom-layout { margin-top: 4mm; }
        .document-page.bottom-footer[data-with-balance="true"] .closing-section.bottom-layout { margin-top: 1mm; }
        .document-page.bottom-footer .footer { margin-top: 3mm; position: static; width: 100%; }
        .document-page.bottom-footer[data-with-balance="true"] .footer { margin-top: 0; }
        .footer { color: #25241f; font-size: 8.5pt; margin-top: .5mm; page-break-inside: avoid; }
        .footer.has-branding { page-break-inside: auto; }
        .footer .multi-page-footer { margin-top: 2mm; }
        .terms { border-top: 1px solid #ad915d; padding-top: .5mm; page-break-inside: auto; }
        .terms-title { color: #201f1b; font-size: 10pt; font-weight: bold; }
        .terms-table { table-layout: fixed; page-break-inside: auto; }
        .terms-table tr { page-break-inside: avoid; }
        .terms-table td { padding: .5mm 1.5mm .5mm 0; }
        .terms-table td:last-child { padding: .5mm 0 .5mm 1.5mm; }
        .term-en { color: #201f1b; font-size: 9.75pt; line-height: 1; white-space: normal; }
        .terms-independent-row > td { vertical-align: top; }
        .term-paragraph { line-height: 1.1; margin: 0 0 .5mm; }
        .invoice-trn { direction: ltr; font-size: 9pt; font-variant-numeric: tabular-nums; letter-spacing: 0; unicode-bidi: embed; white-space: nowrap; }
        .term-paragraph:last-child { margin-bottom: 0; }
        .term-ar { color: #201f1b; font-size: 9.75pt; line-height: 1; }
        .company-footer { border-top: .6px solid #cbb992; font-size: 8.5pt; margin-top: 1mm; padding-top: 1mm; }
        .company-footer td { width: 50%; }
        .verification-footer { font-size: 7pt; line-height: 1.05; margin-top: .5mm; overflow-wrap: anywhere; text-align: center; word-break: break-all; }
        .verification-footer a { color: #34312b; text-decoration: none; }
        .branding-strip { border-top: .6px solid #ad915d; margin-top: 0; page-break-inside: avoid; }
        .authenticity-only { border-top: .6px solid #ad915d; margin-top: .5mm; page-break-inside: avoid; }
        .branding-logos { table-layout: fixed; }
        .branding-logos td { padding: .2mm .5mm 0; text-align: center; vertical-align: top; }
        .branding-logos .authenticity-footer-cell { padding-left: 0; padding-right: 2mm; width: 16mm; }
        .authenticity-footer-art { height: 10mm; line-height: 10mm; }
        .authenticity-footer-art img { height: 10mm; width: 10mm; }
        .authenticity-footer-caption { font-size: 6.5pt; line-height: 1; margin-top: .25mm; }
        .brand-art { height: 5.5mm; line-height: 5.5mm; }
        .brand-art img { max-height: 5.5mm; max-width: 15mm; vertical-align: middle; }
        .brand-caption { color: #25241f; font-size: 6.5pt; line-height: 1; margin-top: 0; overflow-wrap: break-word; }
        .branding-statement { border-top: .6px solid #cbb992; font-size: 7.5pt; line-height: 1; margin-top: .25mm; table-layout: fixed; }
        .branding-statement td { overflow-wrap: break-word; padding: .4mm .5mm 0 0; width: 50%; }
        .branding-statement td:last-child { padding-left: 1.5mm; padding-right: 0; }
        .footer .multi-page-footer .authenticity-footer-art { height: 7mm; line-height: 7mm; }
        .footer .multi-page-footer .authenticity-footer-art img { height: 7mm; width: 7mm; }
        .footer .multi-page-footer .authenticity-footer-caption { font-size: 6pt; margin-top: .25mm; }
        .footer .multi-page-footer .branding-logos td { padding: .2mm .5mm 0; }
        .footer .multi-page-footer .brand-art { height: 6mm; line-height: 6mm; }
        .footer .multi-page-footer .brand-art img { max-height: 6mm; }
        .footer .multi-page-footer .brand-caption { font-size: 6.5pt; margin-top: .25mm; }
        .footer .multi-page-footer .branding-statement { font-size: 7.5pt; line-height: 1; margin-top: .25mm; }
        .footer .multi-page-footer .branding-statement td { padding-top: .4mm; }
        .void { color: #b91c1c; font-size: 70pt; font-weight: bold; left: 20%; opacity: .14; position: fixed; top: 42%; transform: rotate(-25deg); z-index: 10; }
        @media print { body { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
    </style>
</head>
<body>
@php
    $seller = $invoice->seller_snapshot;
    $isPdf = ($documentMode ?? 'pdf') === 'pdf';
    $ar = function (?string $text, int $width = 62) use ($isPdf, $arabic): string {
        if (! $isPdf) { return (string) $text; }
        $lines = [];
        foreach (preg_split('/\R/u', (string) $text) ?: [] as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', $paragraph) ?: [] as $word) {
                if ($line !== '' && mb_strlen($line.' '.$word) > $width) { $lines[] = $line; $line = ''; }
                $line .= ($line === '' ? '' : ' ').$word;
            }
            $lines[] = $line;
        }
        return $arabic->forDompdf(implode("\n", $lines));
    };
    $arClass = $isPdf ? 'arabic-pdf' : 'arabic';
    $companyNameParts = preg_split('/\s+(?=ELECTRONICS\b)/i', trim((string) ($seller['company_name_en'] ?? '')), 2) ?: [];
    // Render only: a single newline is a soft line break (often copied from
    // email/PDF text), not a new paragraph. Preserve true blank lines and
    // numbered terms as paragraphs. Issued invoice snapshots are untouched.
    $termParagraphs = static function (?string $source): array {
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $source));
        if ($text === '') {
            return [];
        }
        $text = preg_replace('/\n(?=\s*\p{N}{1,2}[.)]\s)/u', "\n\n", $text) ?? $text;
        $blocks = preg_split('/\n(?:[ \t]*\n)+/u', $text) ?: [];
        return array_values(array_filter(array_map(
            static fn (string $block): string => trim(preg_replace('/[ \t]*\n[ \t]*/u', ' ', $block) ?? $block),
            $blocks
        ), static fn (string $paragraph): bool => $paragraph !== ''));
    };
    // Product names imported from email/PDF text often carry visual wraps as
    // single newlines. Join those for print while retaining explicit blank
    // paragraphs, bullets, numbered specifications and serial identifiers.
    $descriptionForPrint = static function (?string $source) use ($isPdf): string {
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $source));
        if (! $isPdf || $text === '') {
            return $text;
        }

        return preg_replace('/\n(?!\s*\n)(?!\s*(?:[•*–-]|\d+[.)]|(?:serial(?:\s*(?:no\.?|number))?|s\/n|sn|sku|model)\s*:))/iu', ' ', $text) ?? $text;
    };
    // Dompdf cannot reliably split one oversized table cell across pages.
    // Long legal text, including a single extremely long paragraph, must be
    // divided into bounded text groups before being placed in printable rows.
    $termsChunks = static function (array $paragraphs, int $limit = 480): array {
        $groups = [];
        $current = [];
        $currentLength = 0;
        foreach ($paragraphs as $paragraph) {
            $remaining = trim($paragraph);
            while (mb_strlen($remaining) > $limit) {
                $prefix = mb_substr($remaining, 0, $limit);
                $breakAt = mb_strrpos($prefix, ' ');
                if ($breakAt === false || $breakAt < (int) ($limit / 3)) {
                    $breakAt = $limit;
                }
                if ($current !== []) {
                    $groups[] = $current;
                    $current = [];
                    $currentLength = 0;
                }
                $piece = trim(mb_substr($remaining, 0, $breakAt));
                if ($piece !== '') {
                    $groups[] = [$piece];
                }
                $remaining = trim(mb_substr($remaining, $breakAt));
            }
            if ($remaining === '') {
                continue;
            }
            if ($current !== [] && $currentLength + mb_strlen($remaining) > $limit) {
                $groups[] = $current;
                $current = [];
                $currentLength = 0;
            }
            $current[] = $remaining;
            $currentLength += mb_strlen($remaining);
        }
        if ($current !== []) {
            $groups[] = $current;
        }

        return $groups;
    };
    $termsEn = $termParagraphs($invoice->terms_en_snapshot);
    $termsAr = $termParagraphs($invoice->terms_ar_snapshot);
    $renewedTermsEn = $termParagraphs($invoice->renewed_terms_en_snapshot);
    $renewedTermsAr = $termParagraphs($invoice->renewed_terms_ar_snapshot);
    $termsLayoutUnits = collect([...$termsEn, ...$termsAr, ...$renewedTermsEn, ...$renewedTermsAr])
        ->sum(fn ($line): int => filled($line) ? max(1, (int) ceil(mb_strlen($line) / 50)) : 0);
    $usesExtendedTerms = $termsLayoutUnits > 24;
    $englishTermsLength = mb_strlen(implode('', [...$termsEn, ...$renewedTermsEn]));
    $arabicTermsLength = mb_strlen(implode('', [...$termsAr, ...$renewedTermsAr]));
    $englishTermsHeavy = $usesExtendedTerms && $englishTermsLength > max(1, $arabicTermsLength) * 3;
    $termsEnglishWidth = $usesExtendedTerms && $englishTermsLength > max(1, $arabicTermsLength) * 3 ? 75
        : ($usesExtendedTerms && $arabicTermsLength > max(1, $englishTermsLength) * 3 ? 25 : 50);
    $itemLayoutUnits = $invoice->items->sum(fn ($item): int => max(1, (int) ceil(mb_strlen((string) $item->description) / 60)));
    $usesBottomFooter = $invoice->items->count() <= 3 && $itemLayoutUnits <= 5 && ! $usesExtendedTerms && $termsLayoutUnits <= 24
        && mb_strlen((string) $invoice->customer_name) <= 45 && mb_strlen((string) $invoice->customer_address) <= 110;
    $usesLongLayout = ! $usesBottomFooter && ! $usesExtendedTerms;
    $compactLayout = ! $usesBottomFooter && $invoice->items->count() <= 3;
    $usesMultiPageFooter = $invoice->items->count() >= 4 && $itemLayoutUnits >= 12;
    $context = $orderContext ?? ['heading' => 'ORDER ID', 'reference' => $invoice->order_reference];
    // Only a previously confirmed, immutable issuance snapshot may show paid.
    $paymentEvent = $paymentEvent ?? null;
    $paymentSnapshot = $seller['payment_receipt_snapshot'] ?? [];
    $paymentConfirmed = is_array($paymentSnapshot)
        && ($paymentSnapshot['status'] ?? null) === 'confirmed_paid_in_full'
        && (string) ($paymentSnapshot['amount_received_aed'] ?? '') === (string) $invoice->grand_total
        && (string) ($paymentSnapshot['balance_due_aed'] ?? '') === '0.00';
    $currentPaymentStatus = $paymentEvent?->status ?? ($paymentConfirmed ? 'paid' : 'unverified');
    $paymentRecorded = $paymentEvent !== null || $paymentConfirmed;
    $paymentReceivedAmount = $paymentEvent !== null
        ? (string) $paymentEvent->payment_received_aed
        : ($paymentConfirmed ? (string) $invoice->grand_total : null);
    $balanceDueAmount = $paymentEvent !== null
        ? (string) $paymentEvent->balance_due_aed
        : ($paymentConfirmed ? '0.00' : null);
    $paidInFull = $currentPaymentStatus === 'paid'
        && $paymentReceivedAmount !== null
        && bccomp($paymentReceivedAmount, (string) $invoice->grand_total, 2) === 0
        && $balanceDueAmount !== null && bccomp($balanceDueAmount, '0.00', 2) === 0;
    $stampWithTotals = $paidInFull || ($usesBottomFooter && ! $usesExtendedTerms);
@endphp
<div class="document-page{{ $usesBottomFooter ? ' bottom-footer' : '' }}{{ $compactLayout ? ' compact-layout' : '' }}{{ $compactLayout && $usesExtendedTerms ? ' compact-extended' : '' }}"{{ $usesBottomFooter && ! $paidInFull ? ' data-with-balance="true"' : '' }}>
@if($invoice->status === 'void')<div class="void">VOID</div>@endif
<table class="document-header">
    <tr>
        <td style="width: 22%">@if($logoDataUri)<img class="logo" src="{{ $logoDataUri }}" alt="Company logo">@endif</td>
        <td style="width: 46%">
            <div class="company-name">@if(count($companyNameParts) === 2){{ $companyNameParts[0] }}<br>{{ $companyNameParts[1] }}@else{{ $seller['company_name_en'] ?? '' }}@endif</div>
            @if(filled($seller['company_name_ar'] ?? null))<div class="company-name-ar {{ $arClass }}">{{ $ar($seller['company_name_ar'], 38) }}</div>@endif
        </td>
        <td style="width: 32%"><div class="copy-label">CUSTOMER COPY &nbsp; <span class="{{ $arClass }}">{{ $ar('نسخة العميل') }}</span></div><div class="title">TAX INVOICE</div><div class="title-ar {{ $arClass }}">{{ $ar('فاتورة ضريبية') }}</div></td>
    </tr>
</table>
<table class="seller-details">
    <tr>
        <td>
            @if(filled($seller['address_en'] ?? null))<div class="address">{{ $seller['address_en'] }}</div>@endif
            @if(filled($seller['emirate'] ?? null) || filled($seller['country'] ?? null))<div>{{ implode(', ', array_filter([$seller['emirate'] ?? null, $seller['country'] ?? null])) }}</div>@endif
            @foreach(['email' => 'Email', 'mobile' => 'Mobile', 'phone' => 'Phone', 'website' => 'Website'] as $field => $label)
                @if(filled($seller[$field] ?? null))<div><span class="contact-label">{{ $label }}</span> <strong>{{ $seller[$field] }}</strong></div>@endif
            @endforeach
        </td>
        <td class="right">
            @if(filled($seller['address_ar'] ?? null))<div class="address {{ $arClass }}">{{ $ar($seller['address_ar']) }}</div>@endif
            <table class="registration">
                @foreach(['trn' => ['VAT TRN:', 'الرقم الضريبي'], 'trade_license_number' => ['Trade License No:', 'رخصة تجارية'], 'ded_registration_number' => ['DED Reg No:', 'السجل التجاري']] as $field => [$label, $arabicLabel])
                    @if(filled($seller[$field] ?? null))<tr><td class="label-en">{{ $label }}</td><td class="label-ar {{ $arClass }}">{{ $ar($arabicLabel, 24) }}</td><td class="value">{{ $seller[$field] }}</td></tr>@endif
                @endforeach
            </table>
        </td>
    </tr>
</table>
<div class="rule"></div>
<table class="details-shell">
    <tr>
        <td>
            <div class="section-label">BILL TO <span class="{{ $arClass }}">{{ $ar('المستلم') }}</span></div>
            <table class="fields">
                <tr><td class="label">Customer</td><td class="value">{{ $invoice->customer_name }}</td></tr>
                <tr><td class="label">Billing address</td><td class="value address">{{ $invoice->customer_address }}</td></tr>
                @if(filled($invoice->customer_phone))<tr><td class="label">Phone:</td><td class="value">{{ $invoice->customer_phone }}</td></tr>@endif
                @if(filled($invoice->customer_trn))<tr><td class="label">Customer TRN:</td><td class="value invoice-trn" dir="ltr">{{ $invoice->customer_trn }}</td></tr>@endif
            </table>
        </td>
        <td>
            <div class="section-label">{{ $context['heading'] ?? 'ORDER ID' }} <span class="{{ $arClass }}">{{ $ar($context['headingAr'] ?? 'رقم الطلب') }}</span></div>
            <table class="fields">
                @if(filled($context['reference'] ?? null))<tr><td class="label">{{ $context['referenceLabel'] ?? 'Order ID' }}</td><td class="value"><strong>{{ $context['reference'] }}</strong></td></tr>@endif
                <tr><td class="label">Invoice #:</td><td class="value"><strong>{{ $invoice->invoice_number }}</strong></td></tr>
                <tr><td class="label">Invoice date</td><td class="value">{{ $invoice->invoice_date->format('d M Y') }}</td></tr>
                <tr><td class="label">Supply date</td><td class="value">@if(filled($seller['supply_date_snapshot'] ?? null)){{ \Illuminate\Support\Carbon::parse($seller['supply_date_snapshot'])->format('d M Y') }}@else Not recorded @endif</td></tr>
                <tr><td class="label">VAT included (AED)</td><td class="value">{{ number_format((float) $invoice->vat_amount, 2) }}</td></tr>
            </table>
        </td>
    </tr>
</table>
<div class="items-heading section-label">ITEMS <span class="{{ $arClass }}">{{ $ar('الأصناف') }}</span></div>
<table class="items">
    <thead>
    <tr>
        <th style="width: 42%">@if($invoice->items->count() > 3)<div class="continuation-reference">Invoice #: {{ $invoice->invoice_number }}</div>@endif Description / Serial no.<div class="sub {{ $arClass }}">{{ $ar('الوصف / الرقم التسلسلي') }}</div></th>
        <th style="width: 6%">Qty<div class="sub {{ $arClass }}">{{ $ar('الكمية') }}</div></th>
        <th style="width: 14%">Unit incl. VAT<div class="sub {{ $arClass }}">{{ $ar('سعر الوحدة') }}</div></th>
        <th style="width: 10%">VAT rate (%)<div class="sub {{ $arClass }}">{{ $ar('نسبة الضريبة') }}</div></th>
        <th style="width: 12%">VAT (AED)<div class="sub {{ $arClass }}">{{ $ar('مبلغ الضريبة') }}</div></th>
        <th style="width: 16%">Total incl. VAT<div class="sub {{ $arClass }}">{{ $ar('شامل الضريبة') }}</div></th>
    </tr></thead>
    <tbody>
    @foreach($invoice->items as $item)
        <tr>
            <td class="description{{ preg_match('/\p{Arabic}/u', $item->description) ? ' '.$arClass : '' }}">{{ preg_match('/\p{Arabic}/u', $item->description) ? $ar($descriptionForPrint($item->description), 55) : $descriptionForPrint($item->description) }}</td>
            <td class="num">{{ $item->quantity }}</td>
            <td class="num">{{ number_format((float) $item->unit_price_including_vat, 2) }}</td>
            <td class="num">{{ number_format((float) $invoice->vat_rate, 2) }}</td>
            <td class="num">{{ number_format((float) $item->vat_amount, 2) }}</td>
            <td class="num">{{ number_format((float) $item->total_including_vat, 2) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
<div class="closing-section{{ $usesLongLayout ? ' long-layout' : '' }}{{ $usesBottomFooter ? ' bottom-layout' : '' }}">
<table class="closing-layout">
    <tr>
        <td class="terms-column">
            @unless($usesExtendedTerms)
                @include('invoices.partials.tax-invoice-terms')
                @if(($stampDataUri ?? null) && ! $stampWithTotals)<div class="stamp-slot"><img class="stamp" src="{{ $stampDataUri }}" alt="Company stamp"></div>@endif
            @endunless
        </td>
        <td class="totals-column">
            <table class="totals">
                <tr class="vat-note"><td colspan="3">Unit prices include {{ number_format((float) $invoice->vat_rate, 2) }}% VAT</td></tr>
                <tr class="detail"><td>Subtotal (excl. VAT)</td><td class="summary-ar {{ $arClass }}">{{ $ar('المجموع الفرعي') }}</td><td>{{ number_format((float) $invoice->subtotal_excluding_vat, 2) }}</td></tr>
                <tr class="detail"><td>Total VAT</td><td class="summary-ar {{ $arClass }}">{{ $ar('إجمالي الضريبة') }}</td><td>{{ number_format((float) $invoice->vat_amount, 2) }}</td></tr>
                <tr class="invoice-total-row"><td colspan="3"><div class="invoice-total-box"><table><tr><td><div class="invoice-total-label" role="group" aria-label="Invoice total (AED)">INVOICE TOTAL<div class="arabic-pdf">{{ $ar('إجمالي الفاتورة') }}</div></div></td><td class="invoice-total-amount">AED {{ number_format((float) $invoice->grand_total, 2) }}</td></tr></table></div></td></tr>
                <tr class="payment"><td>Payment received</td><td class="summary-ar {{ $arClass }}">{{ $ar('المبلغ المستلم') }}</td><td>AED {{ $paymentRecorded ? number_format((float) $paymentReceivedAmount, 2) : 'Not recorded' }}</td></tr>
                @unless($paidInFull)
                    <tr class="balance"><td>Balance due</td><td class="summary-ar {{ $arClass }}">{{ $ar('الرصيد المستحق') }}</td><td>AED {{ $paymentRecorded ? number_format((float) $balanceDueAmount, 2) : 'Not verified' }}</td></tr>
                @endunless
            </table>
            @if(($stampDataUri ?? null) && $stampWithTotals)<div class="stamp-slot"><img class="stamp" src="{{ $stampDataUri }}" alt="Company stamp"></div>@endif
            {{-- Payment records and reasons remain in ERP audit history;
                 the customer-facing PDF shows only amounts and balances. --}}
        </td>
    </tr>
</table>
@if($usesExtendedTerms)<div class="extended-terms">@include('invoices.partials.tax-invoice-terms')@if(($stampDataUri ?? null) && ! $paidInFull)<div class="stamp-slot"><img class="stamp" src="{{ $stampDataUri }}" alt="Company stamp"></div>@endif</div>@endif
</div>
<div class="footer{{ ! empty($footerBranding['entries']) ? ' has-branding' : '' }}">
    @if($usesMultiPageFooter)<div class="multi-page-footer">@endif
    @include('invoices.partials.tax-invoice-branding')
    @if((filled($seller['legal_statement_en'] ?? null) && trim((string) ($seller['legal_statement_en'] ?? '')) !== trim((string) ($footerBranding['statement_en'] ?? ''))) || (filled($seller['legal_statement_ar'] ?? null) && trim((string) ($seller['legal_statement_ar'] ?? '')) !== trim((string) ($footerBranding['statement_ar'] ?? ''))))
        <div class="company-footer"><table><tr>
            <td>@if(filled($seller['legal_statement_en'] ?? null) && trim((string) ($seller['legal_statement_en'] ?? '')) !== trim((string) ($footerBranding['statement_en'] ?? '')))<div class="legal">{{ $seller['legal_statement_en'] }}</div>@endif</td>
            <td>@if(filled($seller['legal_statement_ar'] ?? null) && trim((string) ($seller['legal_statement_ar'] ?? '')) !== trim((string) ($footerBranding['statement_ar'] ?? '')))<div class="legal {{ $arClass }}">{{ $ar($seller['legal_statement_ar']) }}</div>@endif</td>
        </tr></table></div>
    @endif
    <div class="verification-footer">Verify this invoice: <a href="{{ $verificationUrl }}">{{ $verificationUrl }}</a></div>
    @if($usesMultiPageFooter)</div>@endif
</div>
</div>
@if(($documentMode ?? null) === 'print')<script>window.addEventListener('load', () => window.print())</script>@endif
</body>
</html>
