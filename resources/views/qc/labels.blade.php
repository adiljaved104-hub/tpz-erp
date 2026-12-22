<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ isset($filename) ? \Illuminate\Support\Str::beforeLast($filename, '.pdf') : 'TPZ QC Labels' }}</title>
    <style>
        @page{size:100mm 50mm;margin:0}
        * { box-sizing:border-box; }
        body { margin:0; font-family:Arial,sans-serif; color:#000; }
        .label { position:relative; width:100mm; height:50mm; padding:2.5mm; break-inside:avoid; overflow:hidden; }
        .label::after { content:""; position:absolute; top:1.5mm; right:1.5mm; bottom:1.5mm; left:1.5mm; border:.6pt solid #000; pointer-events:none; }
        .content { display:grid; grid-template-columns:minmax(0,1fr) 35mm; gap:3mm; height:45mm; align-items:center; }
        .identity { min-width:0; }
        .brand { font-size:11pt; font-weight:bold; line-height:1.1; }
        .verified { font-size:8pt; font-weight:bold; line-height:1.2; margin:.5mm 0 1mm; }
        .title { font-size:9pt; font-weight:bold; line-height:1.12; overflow-wrap:anywhere; max-height:10mm; overflow:hidden; }
        .spec { font-size:7pt; line-height:1.15; margin:.6mm 0; overflow-wrap:anywhere; max-height:6mm; overflow:hidden; }
        .serial { font-size:8.5pt; font-weight:bold; line-height:1.1; overflow-wrap:anywhere; margin:1mm 0; }
        .serial-long { font-size:6pt; }
        .meta { font-size:7pt; line-height:1.15; overflow-wrap:anywhere; margin:.8mm 0; }
        .qr-area { width:35mm; text-align:center; background:#fff; }
        .qr { display:block; width:35mm; height:35mm; background:#fff; }
        .qr-caption { font-size:7pt; margin:1mm 0 0; }
        .tools { padding:12px; }
        .label-renewed .content { grid-template-columns:minmax(0,1fr) 26mm; }
        .label-renewed .qr-area { width:26mm; }
        .label-renewed .qr { width:26mm; height:26mm; }
        .label-renewed .brand { font-size:9.5pt; }
        .label-renewed .verified { font-size:7pt; }
        .label-renewed .title { font-size:8pt; }
        .label-renewed .serial { font-size:7.5pt; }
        .label-renewed .serial-long { font-size:6pt; }
        .label-renewed .spec, .label-renewed .meta, .label-renewed .qr-caption { font-size:6.5pt; }
        @media print {
            html, body { width:100mm; margin:0; padding:0; }
            body > :not(.qc-label-sheet), .qc-label-sheet > :not(.label) { display:none!important; }
            .qc-label-sheet > .label ~ .label { page-break-before:always; break-before:page; }
        }
        @if($pdf ?? false)
            /* Dompdf measures width and height before padding. */
            .label { width:95mm; height:45mm; page-break-inside:avoid; }
            .label::after { right:auto; bottom:auto; width:97mm; height:47mm; }
            body { font-family:"DejaVu Sans",sans-serif; }
            .content { display:block; position:relative; width:95mm; height:45mm; }
            .identity { position:absolute; left:0; top:4mm; width:57mm; }
            .qr-area { position:absolute; right:0; top:3mm; }
            .label-renewed .identity { width:66mm; }
            .label-renewed .qr-area { top:8mm; }
            .serial { word-wrap:break-word; }
        @endif
    </style>
</head>
<body>
@unless($pdf ?? false)
    <div class="tools">
        @isset($downloadUrl)<a href="{{ $downloadUrl }}">Download PDF</a>@endisset
        <button onclick="window.print()">Print / Save as PDF</button>
        Use 100 × 50 mm paper at actual size (100%) with headers and footers off.
    </div>
@endunless
<main class="qc-label-sheet">
@foreach($labels as $label)
    @php($s = $label['snapshot'])
    <section @class(['label', 'label-renewed' => $s['product']['condition'] === 'renewed'])>
        <div class="content">
            <div class="identity">
                <div class="brand">TECH POINT ZONE</div>
                <div class="verified">QC VERIFIED</div>
                <div class="title">{{ \Illuminate\Support\Str::limit($s['product']['label_title'], 51) }}</div>
                <div class="spec">{{ isset($s['final']['cpu']) ? \Illuminate\Support\Str::limit($s['final']['cpu'], 36).' · ' : '' }}{{ isset($s['final']['ram_mb']) ? ($s['final']['ram_mb'] / 1024).' GB · ' : '' }}{{ $s['final']['storage_gb'] }} GB</div>
                <div @class(['serial', 'serial-long' => strlen($s['serial']) > 40])>Serial / IMEI:<br>{{ $s['serial'] }}</div>
                <div class="meta">QC: {{ $s['reference'] }} · v{{ $label['certificate']->version }}</div>
                <div class="meta">{{ ucfirst($s['product']['condition']) }} · Grade {{ $s['grade'] }} · {{ $s['product']['sku'] }}</div>
            </div>
            <div class="qr-area"><img class="qr" src="{{ $label['qr'] }}" alt="Device verification QR"><div class="qr-caption">Scan to Verify QC</div></div>
        </div>
    </section>
@endforeach
</main>
</body>
</html>
