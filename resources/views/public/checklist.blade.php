{{-- Guided start (ADR-414): printable required-document checklist. Generated from the published catalogue. --}}
<!DOCTYPE html>
<html lang="ms">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Senarai semak {{ $sheet['type']['id'] }} · iNDECS</title>
    <script src="{{ asset('js/theme.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('css/indecs.css') }}">
    <link rel="stylesheet" href="{{ asset('css/intake.css') }}">
</head>
<body class="checklist-sheet-page">
<main class="checklist-sheet">
    <header class="checklist-sheet-head">
        <x-mark class="mark-small" />
        <div>
            <span class="eyebrow">MBSP Kaunter Maya · Senarai semak dokumen</span>
            <h1>{{ $sheet['type']['id'] }} · {{ $sheet['type']['name'] }}</h1>
            @php($anyMaybe = collect($sheet['items'])->contains(fn ($item) => $item['status'] === 'maybe'))
            <p>{{ $tailored ? 'Disesuaikan dengan jawapan anda.' : 'Senarai lengkap untuk jenis permohonan ini.' }}
               @if ($anyMaybe){{ $tailored ? 'Sesetengah dokumen bergantung pada butiran yang belum dijawab.' : 'Sesetengah dokumen hanya wajib dalam keadaan tertentu.' }}@endif</p>
        </div>
        <button class="button button-primary button-small checklist-print" type="button" onclick="window.print()"><x-icon name="download" />Cetak / Simpan PDF</button>
    </header>
    <ol class="checklist-sheet-items">
        @foreach ($sheet['items'] as $item)
            <li>
                <span class="checklist-box" aria-hidden="true"></span>
                <div>
                    <strong>{{ $item['name'] }}</strong>
                    <span class="checklist-tag">
                        @if ($item['status'] === 'maybe')Mungkin diperlukan · {{ $item['condition'] }}
                        @elseif ($item['is_required'])Wajib
                        @else Pilihan
                        @endif
                    </span>
                    @if ($item['guidance'])<p>{{ $item['guidance'] }}</p>@endif
                </div>
            </li>
        @endforeach
    </ol>
    <footer class="checklist-sheet-foot">
        Dijana oleh Kaunter Maya MBSP pada {{ now()->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }} · Katalog versi {{ $sheet['catalogue']['version'] }} · {{ $sheet['catalogue']['source'] }}.
        Senarai ini untuk persediaan sahaja; pegawai MBSP yang memutuskan permohonan.
    </footer>
</main>
</body>
</html>
