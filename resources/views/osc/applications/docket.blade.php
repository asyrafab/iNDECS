<!doctype html>
<html lang="ms" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Docket {{ $application->base_file_reference }} · iNDECS</title>
    <link rel="stylesheet" href="{{ asset('css/tokens.css') }}">
    <link rel="stylesheet" href="{{ asset('css/docket.css') }}">
</head>
<body>
@php
    $applicant = $application->applicationParties->firstWhere('role', 'applicant');
    $site = $application->sites->first();
@endphp
<main class="docket">
    <header class="docket-header">
        <div>
            <p class="docket-org">Majlis Bandaraya Seberang Perai · Jabatan Perancang Bandar</p>
            <h1>{{ $application->base_file_reference ?: 'No. fail belum dijana' }}</h1>
            <p class="docket-sub">Docket fail permohonan · {{ $application->application_reference }}</p>
        </div>
        <button type="button" class="docket-print" onclick="window.print()">Cetak</button>
    </header>

    <section>
        <h2>Cadangan</h2>
        <p class="docket-title">{{ $application->title }}</p>
    </section>

    <dl class="docket-grid">
        <div><dt>Kategori KM</dt><dd>{{ $application->pkm?->permission_category ?: $application->application_type_id }}</dd></div>
        <div><dt>Tambahan permohonan</dt><dd>{{ $application->pkm?->additional_applications_text ?: '—' }}</dd></div>
        <div><dt>Pemohon</dt><dd>{{ $applicant?->submitted_snapshot['name'] ?? '—' }}</dd></div>
        <div><dt>Rujukan OSC</dt><dd>{{ $application->external_reference ?: '—' }}</dd></div>
        <div class="docket-wide"><dt>Alamat tapak</dt><dd>{{ $site?->development_address ?: '—' }}</dd></div>
        <div><dt>Daerah</dt><dd>{{ $site?->district ?: '—' }}</dd></div>
        <div><dt>Mukim</dt><dd>{{ $site?->mukim ?: '—' }}</dd></div>
        <div class="docket-wide"><dt>Lot</dt><dd>{{ $application->lots->pluck('lot_number')->implode(', ') ?: '—' }}</dd></div>
        <div><dt>Tarikh diterima</dt><dd>{{ $application->submission_date?->format('d/m/Y') ?? '—' }}</dd></div>
        <div><dt>Tarikh diaktifkan OSC</dt><dd>{{ $application->activated_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') ?? '—' }}</dd></div>
        <div><dt>PIC kawasan</dt><dd>{{ $application->assignee?->name ?? '—' }}</dd></div>
        <div><dt>Tarikh sasaran</dt><dd>{{ $application->due_date?->format('d/m/Y') ?? '—' }}{{ $application->timer_working_days ? ' ('.$application->timer_working_days.' hari bekerja)' : '' }}</dd></div>
    </dl>

    <section class="docket-log">
        <h2>Pergerakan fail</h2>
        <table>
            <thead><tr><th>Tarikh</th><th>Daripada</th><th>Kepada</th><th>Tindakan</th><th>Tandatangan</th></tr></thead>
            <tbody>
                @for ($row = 0; $row < 8; $row++)
                    <tr><td></td><td></td><td></td><td></td><td></td></tr>
                @endfor
            </tbody>
        </table>
    </section>
    <p class="docket-footer">Dijana oleh iNDECS pada {{ now('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }}.</p>
</main>
</body>
</html>
