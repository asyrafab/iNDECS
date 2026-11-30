@extends('layouts.app')

@section('title', $application->application_reference.' · Daftar permohonan OSC')

@section('content')
    @php
        $pending = $application->current_stage === \App\Enums\ApplicationStage::PreConsultation;
        $applicant = $application->applicationParties->firstWhere('role', 'applicant');
    @endphp
    <div class="page-heading heading-with-action">
        <div>
            <a href="{{ route('osc.applications.index') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke Daftar permohonan OSC</a>
            <span class="eyebrow">{{ $application->responsibleDepartment?->name }} · {{ $application->application_type_id }}</span>
            <h1>{{ $application->base_file_reference ?: $application->application_reference }}</h1>
            <p>{{ $application->title }}</p>
        </div>
        <div class="action-links">
            @if ($application->activated_at || $application->base_file_reference)
                <a href="{{ route('osc.applications.docket', $application) }}" class="button button-secondary" target="_blank"><x-icon name="file-text" /> Cetak docket</a>
            @endif
            @if ($departmentUrl)
                <a href="{{ $departmentUrl }}" class="button button-ghost">Buka rekod jabatan</a>
            @endif
        </div>
    </div>

    @if ($pending)
        <section class="content-card detail-card osc-activation" id="pengaktifan">
            <div class="card-heading">
                <div>
                    <span class="eyebrow">Pra-rundingan</span>
                    <h2>Menunggu pengaktifan OSC</h2>
                </div>
            </div>
            <dl class="detail-grid">
                <div><dt>Daerah tapak</dt><dd>{{ $district ?: 'Belum direkodkan' }}</dd></div>
                <div><dt>PIC seterusnya (giliran)</dt><dd>{{ $nextPic?->name ?? 'Tiada pegawai dalam giliran daerah ini' }}</dd></div>
                <div><dt>Tempoh sasaran</dt><dd>{{ $plannedDays }} hari bekerja</dd></div>
            </dl>
            @if ($canActivate)
                @if ($errors->any())
                    <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>{{ $errors->first() }}</div></div>
                @endif
                <form method="POST" action="{{ route('osc.applications.activate', $application) }}" class="application-form activation-form" data-confirm="Aktifkan permohonan ini? Nombor fail, PIC dan pemasa akan ditetapkan.">
                    @csrf
                    <label class="field">
                        <span>Siri fail <b>*</b></span>
                        <input name="series" value="{{ old('series') }}" required maxlength="20" placeholder="Contoh: 39-75" pattern="[A-Za-z]{0,2}[0-9]{1,3}(-[0-9]{1,3})?">
                        <small class="helper-text">Nombor fail dijana sebagai MBSP/70/&lt;siri&gt;/&lt;nombor seterusnya&gt;.</small>
                    </label>
                    <button type="submit" class="button button-primary">Aktifkan</button>
                </form>
            @else
                <p class="muted">Hanya pegawai OSC dengan kebenaran pengaktifan boleh mengaktifkan permohonan ini.</p>
            @endif
        </section>
    @endif

    <section class="content-card detail-card">
        <div class="card-heading"><div><span class="eyebrow">Ringkasan OSC</span><h2>Maklumat permohonan</h2></div></div>
        <dl class="detail-grid">
            <div><dt>Rujukan iNDECS</dt><dd>{{ $application->application_reference }}</dd></div>
            <div><dt>No. fail induk</dt><dd>{{ $application->base_file_reference ?: '—' }}</dd></div>
            <div><dt>Rujukan OSC / luar</dt><dd>{{ $application->external_reference ?: '—' }}</dd></div>
            <div><dt>Tarikh diterima</dt><dd>{{ $application->submission_date?->format('d/m/Y') ?? '—' }}</dd></div>
            <div><dt>Peringkat</dt><dd>{{ $application->current_stage?->label() }}</dd></div>
            <div><dt>Status</dt><dd>{{ $application->current_status?->label() }}</dd></div>
            <div><dt>Pemohon</dt><dd>{{ $applicant?->submitted_snapshot['name'] ?? $applicant?->party?->name ?? '—' }}</dd></div>
            <div><dt>PIC</dt><dd>{{ $application->assignee?->name ?? '—' }}</dd></div>
            @if ($application->pkm)
                <div><dt>Kategori KM</dt><dd>{{ $application->pkm->permission_category ?: '—' }}</dd></div>
                <div><dt>Tambahan permohonan</dt><dd>{{ $application->pkm->additional_applications_text ?: '—' }}</dd></div>
            @endif
            <div><dt>Diaktifkan OSC</dt><dd>{{ $application->activated_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') ?? '—' }}</dd></div>
            <div><dt>Tarikh sasaran</dt><dd>
                {{ $application->due_date?->format('d/m/Y') ?? '—' }}
                @if ($progress)
                    <small class="{{ $progress['overdue'] ? 'timer-overdue' : 'muted' }}">· {{ $progress['used'] }} hari bekerja digunakan{{ $progress['overdue'] ? ' · lewat' : ' · '.$progress['left'].' hari lagi' }}{{ $application->timer_working_days ? ' daripada '.$application->timer_working_days : '' }}</small>
                @endif
            </dd></div>
        </dl>
    </section>

    <section class="content-card detail-card">
        <div class="card-heading"><div><span class="eyebrow">Tapak</span><h2>Tapak dan lot</h2></div></div>
        <dl class="detail-grid">
            @forelse ($application->sites as $site)
                <div class="detail-span-2"><dt>Alamat tapak</dt><dd>{{ $site->development_address }}</dd></div>
                <div><dt>Daerah</dt><dd>{{ $site->district ?: '—' }}</dd></div>
                <div><dt>Mukim</dt><dd>{{ $site->mukim ?: '—' }}</dd></div>
            @empty
                <div><dt>Tapak</dt><dd>Tiada tapak direkodkan</dd></div>
            @endforelse
            <div class="detail-span-2"><dt>Lot</dt><dd>{{ $application->lots->pluck('lot_number')->implode(', ') ?: '—' }}</dd></div>
        </dl>
    </section>

    @include('referrals.partials.record-panel', ['application' => $application])
    <section class="content-card detail-card">
        <div class="card-heading"><div><span class="eyebrow">Jejak audit</span><h2>Sejarah peringkat</h2></div></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Tarikh</th><th>Peringkat</th><th>Tindakan</th><th>Oleh</th><th>Catatan</th></tr></thead>
                <tbody>
                    @foreach ($application->stageHistory as $history)
                        <tr>
                            <td>{{ $history->created_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }}</td>
                            <td>{{ $history->new_stage?->label() ?? $history->new_stage }}</td>
                            <td>{{ $history->action }}</td>
                            <td>{{ $history->actor?->name ?? '—' }}</td>
                            <td>{{ $history->remarks }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
