@extends('layouts.verify')
@section('title', $record['kind_label'].' '.$record['reference_no'])
@section('content')
@php
    $badge = ['active' => 'status-approved', 'superseded' => 'status-pending', 'revoked' => 'status-rejected'][$record['status']] ?? 'status-pending';
    $code = \App\Services\Signing\VerificationCode::format($record['code']);
@endphp
<section class="content-card panel-stack" aria-labelledby="verify-title">
    <div class="card-heading">
        <h1 id="verify-title">{{ $record['kind_label'] }}</h1>
        <span class="status-badge {{ $badge }}">{{ $record['status_label'] }}</span>
    </div>
    @if ($record['status'] === 'revoked')
        <div class="alert alert-error" role="alert">Surat ini telah dibatalkan oleh MBSP pada {{ $record['revoked_date'] }}. Dokumen ini tidak lagi sah.</div>
    @elseif ($record['status'] === 'superseded')
        <div class="alert alert-info" role="status">Surat ini telah digantikan oleh surat yang lebih baharu.
            @if ($record['superseded_by_code'])<a href="{{ route('verify.show', $record['superseded_by_code']) }}">Lihat surat terkini</a>.@endif</div>
    @endif
    <p>Bandingkan butiran di bawah dengan dokumen di tangan anda. Butiran ini datang terus daripada rekod MBSP.</p>
    <dl class="detail-list">
        <div><dt>Kod pengesahan</dt><dd>{{ $code }}</dd></div>
        @if ($record['file_name'])<div><dt>Fail</dt><dd>{{ $record['file_name'] }}</dd></div>@endif
        <div><dt>Rujukan surat</dt><dd>{{ $record['reference_no'] }}</dd></div>
        <div><dt>Rujukan permohonan</dt><dd>{{ $record['application_reference'] }}</dd></div>
        <div><dt>Tajuk cadangan</dt><dd>{{ $record['title'] }}</dd></div>
        <div><dt>Keputusan</dt><dd>{{ $record['outcome_label'] }}</dd></div>
        <div><dt>Tarikh dikeluarkan</dt><dd>{{ $record['issued_date'] }}</dd></div>
        <div><dt>Lot</dt><dd>@foreach ($record['lots'] as $lot)Lot {{ $lot['lot_number'] }}, {{ $lot['mukim'] }}, {{ $lot['district'] }}@if (! $loop->last)<br>@endif @endforeach</dd></div>
        <div><dt>Pemilik / pemaju</dt><dd>{{ $record['owner_masked'] }}</dd></div>
        @if ($record['psp_masked'] !== '')<div><dt>Perunding (PSP)</dt><dd>{{ $record['psp_masked'] }}</dd></div>@endif
        <div><dt>Dikeluarkan oleh</dt><dd>{{ $record['issuer'] }}</dd></div>
        @if ($record['signature_level'])<div><dt>Tandatangan digital</dt><dd>{{ $record['signature_level'] }}, iNDECS MBSP</dd></div>@endif
    </dl>
    @if ($record['not_signed_reason_label'])<p class="muted">{{ $record['not_signed_reason_label'] }}</p>@endif
    @if ($record['kind'] !== 'letter')
        <p><a href="{{ route('verify.show', $record['letter_code']) }}">Lihat surat keputusan berkaitan</a></p>
    @endif
    @if ($record['plans'] !== [])
        <h2>Pelan dan dokumen dalam surat ini</h2>
        <ul class="plain-list">
            @foreach ($record['plans'] as $plan)
                <li><a href="{{ route('verify.show', $plan['code']) }}">{{ $plan['file_name'] }}</a> · {{ $plan['kind_label'] }} · {{ \App\Services\Signing\VerificationCode::format($plan['code']) }}</li>
            @endforeach
        </ul>
    @endif
</section>

<section class="content-card panel-stack" aria-labelledby="file-check-title" data-hash-check data-endpoint="{{ route('verify.hash', $record['code']) }}">
    <h2 id="file-check-title">Semak fail anda</h2>
    <p>Pilih fail PDF yang anda terima. Cap jari fail dikira dalam pelayar anda; fail itu tidak dimuat naik.</p>
    <label class="field"><span>Fail</span><input type="file" data-hash-input></label>
    <p data-hash-result role="status" aria-live="polite"></p>
    <p class="muted">Pelayar web tidak memaparkan tandatangan digital. Buka fail dalam Adobe Acrobat Reader atau gunakan halaman ini.</p>
</section>
@endsection
@push('scripts')
<meta name="csrf-token" content="{{ csrf_token() }}">
<script src="{{ asset('js/verify-hash.js') }}" defer></script>
@endpush
