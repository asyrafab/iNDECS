{{-- KEJ-001 letter layout (ADR-392): MBSP crest, divider, iNDECS; Bahasa Melayu. Rendered by dompdf, so styles are inline. --}}
<!doctype html>
<html lang="ms">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 22mm 20mm 30mm 20mm; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; line-height: 1.45; color: #000; }
    .brand { width: 100%; border-bottom: 2px solid #000; padding-bottom: 6pt; margin-bottom: 14pt; }
    .brand td { vertical-align: middle; }
    .brand .name { font-size: 12pt; font-weight: bold; }
    .brand .sub { font-size: 9pt; }
    .meta { width: 100%; margin-bottom: 12pt; }
    .meta td { vertical-align: top; padding: 1pt 0; }
    .meta .label { width: 34%; }
    h1 { font-size: 11pt; font-weight: bold; text-transform: uppercase; margin: 12pt 0 8pt; }
    h2 { font-size: 10pt; font-weight: bold; margin: 12pt 0 4pt; }
    .pre { white-space: pre-line; }
    .plans { width: 100%; border-collapse: collapse; margin-top: 4pt; }
    .plans th, .plans td { border-top: 1px solid #000; padding: 3pt 2pt; text-align: left; font-size: 9pt; }
    .sign { margin-top: 24pt; }
    .watermark { position: fixed; top: 40%; left: 0; width: 100%; text-align: center; font-size: 38pt; font-weight: bold; color: #bbb; transform: rotate(-30deg); }
    .footer { position: fixed; bottom: -22mm; left: 0; right: 0; border-top: 2px solid #000; padding-top: 4pt; font-size: 7.5pt; }
    .footer td { vertical-align: top; }
</style>
</head>
<body>
@if ($draft)<div class="watermark">DRAF — BUKAN SURAT RASMI</div>@endif
<div class="footer">
    <table style="width:100%"><tr>
        <td>
            @if ($draft)
                DRAF — BUKAN SURAT RASMI. Pratonton dalaman sahaja; tiada tandatangan digital dan tiada kod pengesahan.
            @elseif ($legalFooter)
                Dokumen ini ditandatangani secara digital di bawah Akta Tandatangan Digital 1997. Fail PDF elektronik asal adalah dokumen rasmi yang sah. Jangan simpan semula (Print to PDF), mampatkan, atau gabungkan fail ini kerana tindakan tersebut akan membatalkan tandatangan digital. Salinan cetakan adalah untuk rujukan sahaja dan hendaklah disahkan melalui kod QR rasmi MBSP: {{ $verifyUrl }} (kod {{ $code }}).
            @else
                Dokumen ini ditandatangani secara digital oleh iNDECS, Majlis Bandaraya Seberang Perai. Sahkan di {{ $verifyUrl }} dengan kod {{ $code }}. Jangan simpan semula, mampat atau gabung fail ini kerana tandatangan digital akan terbatal.
            @endif
        </td>
        @if ($qr)
            <td style="width:72pt; text-align:right">
                <img src="{{ $qr }}" style="width:64pt; height:64pt" alt="Kod QR pengesahan">
                <div>{{ $code }}</div>
            </td>
        @endif
    </tr></table>
</div>
<table class="brand"><tr>
    <td style="width:56pt"><img src="{{ $crest }}" style="height:48pt" alt="Majlis Bandaraya Seberang Perai"></td>
    <td><div class="name">MAJLIS BANDARAYA SEBERANG PERAI</div><div class="sub">Jabatan Kejuruteraan · iNDECS</div></td>
</tr></table>
<table class="meta">
    <tr><td class="label">Rujukan surat</td><td>: {{ $letter['reference_no'] ?? '[Rujukan dijana semasa dikeluarkan]' }}</td></tr>
    <tr><td class="label">Rujukan permohonan</td><td>: {{ $letter['application_reference'] ?? '' }}</td></tr>
    <tr><td class="label">Tarikh</td><td>: {{ $letter['issued_date'] ?? '' }}</td></tr>
</table>
<div class="pre">{{ $letter['recipient'] ?? '' }}</div>
<p>Tuan/Puan,</p>
<h1>{{ $letter['subject'] ?? '' }}</h1>
<table class="meta">
    <tr><td class="label">Tajuk cadangan</td><td>: {{ $letter['title'] ?? '' }}</td></tr>
    <tr><td class="label">Pemilik / pemaju</td><td>: {{ $letter['owner'] ?? '' }}</td></tr>
    <tr><td class="label">Lot</td><td>: @foreach ($letter['lots'] ?? [] as $lot)Lot {{ $lot['lot_number'] }}, {{ $lot['mukim'] }}, {{ $lot['district'] }}@if (! $loop->last); @endif @endforeach</td></tr>
</table>
@yield('body')
<div class="sign">
    <p>Sekian, terima kasih.</p>
    <p>
        @if (filled($letter['signatory']['name'] ?? null))
            <strong>{{ $letter['signatory']['name'] }}</strong><br>{{ $letter['signatory']['post'] ?? '' }}<br>{{ $letter['signatory']['on_behalf'] ?? '' }}
        @else
            [Penandatangan belum ditetapkan]
        @endif
    </p>
    <p style="font-size:8.5pt">Surat ini dijana oleh iNDECS dan ditandatangani secara digital; tandatangan basah tidak diperlukan.</p>
</div>
</body>
</html>
