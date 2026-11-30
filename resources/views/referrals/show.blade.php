@extends('layouts.app')

@section('title', ($application->base_file_reference ?: $application->application_reference).' · Rujukan jabatan')

@section('content')
    @php($applicant = $application->applicationParties->firstWhere('role', 'applicant'))
    <div class="page-heading">
        <a href="{{ route('referrals.index') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke Rujukan jabatan</a>
        <span class="eyebrow">Rujukan daripada {{ $referral->fromDepartment?->name }} · {{ $referral->statusLabel() }}</span>
        <h1>{{ $application->base_file_reference ?: $application->application_reference }}</h1>
        <p>{{ $application->title }}</p>
    </div>

    @php($referralMessages = [...$errors->all(), ...$errors->getBag('referral')->all()])
    @if ($referralMessages !== [])
        <div class="alert alert-error validation-summary" role="alert">
            <x-icon name="circle-alert" />
            <div><strong>Sila semak maklumat yang dimasukkan.</strong><ul>@foreach ($referralMessages as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        </div>
    @endif

    <section class="content-card detail-card referral-request">
        <div class="card-heading"><div><span class="eyebrow">Perkara dirujuk</span><h2>Permintaan ulasan</h2></div></div>
        <p class="referral-reason">{{ $referral->reason }}</p>
        <dl class="detail-grid">
            <div><dt>Dirujuk oleh</dt><dd>{{ $referral->requester?->name }} · {{ $referral->fromDepartment?->name }}</dd></div>
            <div><dt>Tarikh dirujuk</dt><dd>{{ $referral->created_at->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }}</dd></div>
            <div><dt>Jawapan diperlukan sebelum</dt><dd @class(['timer-overdue' => $referral->isOverdue()])>{{ $referral->reply_by?->format('d/m/Y') ?? 'Tiada tarikh ditetapkan' }}</dd></div>
            <div><dt>Diambil oleh</dt><dd>{{ $referral->taker?->name ?? 'Belum diambil' }}</dd></div>
            @if ($referral->trigger === 'detection')
                <div class="detail-span-2"><dt>Dikesan oleh iNDECS</dt><dd>{{ implode(', ', $referral->matched_terms ?? []) }}</dd></div>
            @endif
        </dl>
    </section>

    <section class="content-card detail-card">
        <div class="card-heading"><div><span class="eyebrow">Ringkasan baca sahaja</span><h2>Maklumat permohonan</h2></div></div>
        <dl class="detail-grid">
            <div><dt>Rujukan iNDECS</dt><dd>{{ $application->application_reference }}</dd></div>
            <div><dt>No. fail induk</dt><dd>{{ $application->base_file_reference ?: '—' }}</dd></div>
            <div><dt>Jenis</dt><dd>{{ $application->applicationType?->name ?? $application->application_type_id }}</dd></div>
            <div><dt>Peringkat</dt><dd>{{ $application->current_stage?->label() }}</dd></div>
            <div><dt>Pemohon</dt><dd>{{ $applicant?->submitted_snapshot['name'] ?? $applicant?->party?->name ?? '—' }}</dd></div>
            @if ($application->pkm)
                <div><dt>Kategori KM</dt><dd>{{ $application->pkm->permission_category ?: '—' }}</dd></div>
            @endif
            @if (filled($application->description))
                <div class="detail-span-2"><dt>Keterangan</dt><dd>{{ $application->description }}</dd></div>
            @endif
            @forelse ($application->sites as $site)
                <div class="detail-span-2"><dt>Alamat tapak</dt><dd>{{ $site->development_address }}</dd></div>
                <div><dt>Daerah</dt><dd>{{ $site->district ?: '—' }}</dd></div>
                <div><dt>Mukim</dt><dd>{{ $site->mukim ?: '—' }}</dd></div>
            @empty
                <div><dt>Tapak</dt><dd>Tiada tapak direkodkan</dd></div>
            @endforelse
            <div class="detail-span-2"><dt>Lot</dt><dd>{{ $application->lots->pluck('lot_number')->implode(', ') ?: '—' }}</dd></div>
        </dl>
        <p class="helper-text">Rekod penuh dan dokumen kekal dalam {{ $referral->fromDepartment?->name }}. Hubungi pegawai yang merujuk jika memerlukan maklumat lanjut.</p>
    </section>

    <section class="content-card detail-card" id="jawapan">
        <div class="card-heading"><div><span class="eyebrow">Jawapan jabatan</span><h2>{{ $referral->status === 'dijawab' ? 'Jawapan direkodkan' : 'Rekod jawapan' }}</h2></div></div>
        @if ($referral->status === 'dijawab')
            <dl class="detail-grid">
                <div><dt>Pendirian</dt><dd>{{ $referral->positionLabel() }}</dd></div>
                <div><dt>Dijawab oleh</dt><dd>{{ $referral->replier?->name }} · {{ $referral->replied_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }}</dd></div>
                <div class="detail-span-2"><dt>Ulasan</dt><dd class="referral-comments">{{ $referral->comments ?: '—' }}</dd></div>
            </dl>
        @elseif ($referral->status === 'ditarik_balik')
            <p class="muted">Rujukan ini telah ditarik balik oleh jabatan yang merujuk.</p>
        @else
            @if ($referral->status === 'menunggu')
                <form method="POST" action="{{ route('referrals.take', $referral) }}" class="referral-take">
                    @csrf
                    <button type="submit" class="button button-secondary">Ambil rujukan ini</button>
                </form>
            @endif
            <form method="POST" action="{{ route('referrals.reply', $referral) }}" class="application-form">
                @csrf
                <fieldset class="addon-choices">
                    <legend>Pendirian <b>*</b></legend>
                    @foreach ($positions as $key => $label)
                        <label class="checkbox-field"><input type="radio" name="position" value="{{ $key }}" @checked(old('position') === $key) required><span>{{ $label }}</span></label>
                    @endforeach
                </fieldset>
                <label class="field">
                    <span>Ulasan <small>(wajib kecuali Tidak berkaitan)</small></span>
                    <textarea name="comments" rows="6" maxlength="5000">{{ old('comments') }}</textarea>
                </label>
                <p class="helper-text">Jawapan tidak boleh diubah selepas disimpan. Pegawai yang merujuk akan dimaklumkan melalui e-mel.</p>
                <button type="submit" class="button button-primary" data-confirm="Simpan jawapan ini? Jawapan tidak boleh diubah selepas disimpan.">Simpan jawapan</button>
            </form>
        @endif
    </section>
@endsection
