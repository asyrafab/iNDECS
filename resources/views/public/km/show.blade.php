@extends('layouts.portal')
@section('title', ($application->base_file_reference ?: $application->application_reference).' · Kebenaran Merancang')
@section('content')
    <div class="page-heading">
        <a href="{{ route('portal.km.index') }}" class="back-link"><x-icon name="arrow-left" /> Kebenaran Merancang saya</a>
        <span class="eyebrow">Kebenaran Merancang</span>
        <h1>{{ $application->base_file_reference ?: $application->application_reference }}</h1>
        <p>{{ $application->title }}</p>
    </div>

    @if (session('success'))<div class="alert alert-success" role="status"><div>{{ session('success') }}</div></div>@endif
    @if ($errors->any())<div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>@endif

    <section class="content-card detail-card">
        <div class="card-heading"><div><span class="eyebrow">Tempoh sah</span><h2>Status KM</h2></div><span @class(['km-state', 'km-state-'.$state])>{{ $validity->stateLabel($state) }}</span></div>
        <dl class="detail-grid">
            <div><dt>KM dikeluarkan</dt><dd>{{ $application->pkm?->km_issued_on?->format('d/m/Y') ?? '—' }}</dd></div>
            <div><dt>Sah sehingga</dt><dd>{{ $state === 'kekal' ? 'Kekal' : ($application->pkm?->approval_valid_until?->format('d/m/Y') ?? '—') }}</dd></div>
            <div><dt>Perlanjutan</dt><dd>{{ $extensions->count() }} daripada {{ \App\Services\Perancang\KmValidityService::MAX_EXTENSIONS }}</dd></div>
        </dl>
        <p class="helper-text">Setiap perlanjutan menambah 1 tahun, sehingga 4 kali (5 tahun keseluruhan). KM menjadi kekal selepas Borang B dan kerja bermula di tapak direkodkan oleh Jabatan Bangunan.</p>
    </section>

    <section class="content-card detail-card">
        <div class="card-heading"><div><span class="eyebrow">Perlanjutan</span><h2>Mohon perlanjutan</h2></div></div>
        @if ($blocked)
            <p class="muted">{{ $blocked }}</p>
        @else
            @php
                $nextExtensionQuote = app(\App\Services\Perancang\PkmFeeSchedule::class)
                    ->extensionQuoteForPkm($application->pkm, $extensions->count() + 1);
            @endphp
            <form method="POST" action="{{ route('portal.km.request', $application) }}" enctype="multipart/form-data" class="application-form">
                @csrf
                <label class="field"><span>Surat permohonan (PDF, maksimum 20 MB) <b>*</b></span><input type="file" name="letter" accept="application/pdf,.pdf" required></label>
                <label class="field"><span>Catatan</span><textarea name="notes" rows="3" maxlength="2000">{{ old('notes') }}</textarea></label>
                <p class="helper-text">Kadar fi perlanjutan (JPN Bil. 1/2025): {{ $nextExtensionQuote['summary'] }}.{{ $nextExtensionQuote['technical_referral_note'] ? ' '.$nextExtensionQuote['technical_referral_note'] : '' }}</p>
                <p class="helper-text">Bayaran perlanjutan dijelaskan di kaunter MBSP. Pegawai PIC akan menyemak permohonan dan anda dimaklumkan melalui e-mel.</p>
                <button type="submit" class="button button-primary">Hantar permohonan</button>
            </form>
        @endif
    </section>

    @if ($requests->isNotEmpty())
        <section class="content-card detail-card">
            <div class="card-heading"><div><span class="eyebrow">Sejarah</span><h2>Permohonan perlanjutan anda</h2></div></div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Dihantar</th><th>Surat</th><th>Status</th><th>Catatan pegawai</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($requests as $request)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($request->created_at)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}</td>
                                <td><a href="{{ route('portal.km.letter', $request->id) }}">{{ $request->letter_name }}</a></td>
                                <td>{{ \App\Services\Perancang\KmPortalService::STATUSES[$request->status] ?? $request->status }}</td>
                                <td>{{ $request->decision_note ?: '—' }}</td>
                                <td>
                                    @if ($request->status === 'menunggu')
                                        <form method="POST" action="{{ route('portal.km.withdraw', $request->id) }}">@csrf<button type="submit" class="button button-ghost button-small" data-confirm="Tarik balik permohonan ini?">Tarik balik</button></form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
@endsection
