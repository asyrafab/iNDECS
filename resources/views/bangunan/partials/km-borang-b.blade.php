{{-- Workshop PRC-003 Part 1: the PKM this plan builds on, and Borang B / start of work. --}}
@php
    $kmService = app(\App\Services\Perancang\KmValidityService::class);
    $planRecord = $application->bangunan;
    $linkedPkm = $planRecord?->pkm_application_id ? \App\Models\Application::query()->with('pkm')->find($planRecord->pkm_application_id) : null;
    $linkedState = $kmService->state($linkedPkm?->pkm);
    $canRecordB = app(\App\Services\CorePermissionService::class)->userCan(auth()->user(), 'bangunan.borang_b.record', auth()->user()->department_id);
    $kmErrors = $errors->getBag('km');
@endphp
<section class="content-card detail-card" id="km-borang-b">
    <div class="card-heading"><div><span class="eyebrow">Kebenaran Merancang</span><h2>KM berkaitan dan Borang B</h2></div></div>
    @if ($kmErrors->any())
        <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>@foreach ($kmErrors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>
    @endif
    @if ($kmService->borangBAfterExpiry($planRecord, $linkedPkm?->pkm))
        <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>KM telah tamat tempoh sebelum tarikh Borang B. KM tidak dijadikan kekal; semak dengan Jabatan Perancang Bandar.</div></div>
    @endif
    <dl class="detail-grid">
        <div><dt>No. rujukan PKM</dt><dd>{{ $linkedPkm ? ($linkedPkm->base_file_reference ?: $linkedPkm->application_reference) : 'Belum dipautkan' }}</dd></div>
        <div><dt>Status KM</dt><dd>@if ($linkedPkm){{ $kmService->stateLabel($linkedState) }}@if ($linkedState !== 'kekal' && $linkedPkm->pkm?->approval_valid_until) · sah sehingga {{ $linkedPkm->pkm->approval_valid_until->format('d/m/Y') }}@endif @else — @endif</dd></div>
        <div><dt>Tarikh Borang B</dt><dd>{{ $planRecord?->borang_b_date?->format('d/m/Y') ?? 'Belum direkodkan' }}</dd></div>
        <div><dt>Kerja bermula di tapak</dt><dd>{{ $planRecord?->work_started_on?->format('d/m/Y') ?? 'Belum direkodkan' }}</dd></div>
    </dl>
    <p class="helper-text">Apabila Borang B dan tarikh kerja bermula direkodkan pada pelan yang dipautkan kepada PKM, KM menjadi kekal secara automatik jika masih sah pada tarikh Borang B.</p>
    @if ($canRecordB)
        <div class="km-forms">
            <form method="POST" action="{{ route('bangunan.pkm-link', $application) }}" class="application-form inline-fields">
                @csrf
                <label class="field"><span>No. rujukan PKM</span><input name="pkm_reference" value="{{ old('pkm_reference', $linkedPkm ? ($linkedPkm->base_file_reference ?: $linkedPkm->application_reference) : null) }}" maxlength="160" placeholder="Contoh: MBSP/70/39/1" required></label>
                <button type="submit" class="button button-secondary">{{ $linkedPkm ? 'Tukar PKM' : 'Pautkan PKM' }}</button>
            </form>
            <form method="POST" action="{{ route('bangunan.borang-b', $application) }}" class="application-form inline-fields">
                @csrf
                <label class="field"><span>Tarikh Borang B</span><input type="date" name="borang_b_date" value="{{ old('borang_b_date', $planRecord?->borang_b_date?->toDateString()) }}" max="{{ now('Asia/Kuala_Lumpur')->toDateString() }}" required></label>
                <label class="field"><span>Kerja bermula di tapak</span><input type="date" name="work_started_on" value="{{ old('work_started_on', $planRecord?->work_started_on?->toDateString()) }}" max="{{ now('Asia/Kuala_Lumpur')->toDateString() }}" required></label>
                <button type="submit" class="button button-secondary">Rekod Borang B</button>
            </form>
        </div>
    @endif
</section>
