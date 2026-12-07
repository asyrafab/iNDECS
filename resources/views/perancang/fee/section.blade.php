{{-- Jadual Fi PKM MBSP (Akta 172 Jadual Ketiga & JPN Bil. 1/2025). --}}
@php
    $feeSchedule = app(\App\Services\Perancang\PkmFeeSchedule::class);
    $feePkm = $application->pkm;
    $feeSuggestion = $feeSchedule->suggestForPkm($feePkm);
    $canRecordFee = auth()->user()->canPerformPkm('perancang.pkm.review') || auth()->user()->canPerformPkm('perancang.pkm.register');
    $feeErrors = $errors->getBag('pkmFee');
    $defaultSqft = $feePkm?->total_floor_area_sqft !== null
        ? (float) $feePkm->total_floor_area_sqft
        : ($feePkm?->total_floor_area_sqm !== null ? round((float) $feePkm->total_floor_area_sqm * \App\Services\Perancang\PkmFeeSchedule::SQM_TO_SQFT, 2) : null);
@endphp
@if ($feePkm?->plan_fee_amount !== null || $feeSuggestion['amount'] !== null || $application->current_stage === \App\Enums\ApplicationStage::FeeAssessment || $canRecordFee)
    <section class="content-card detail-card" id="fi-pelan">
        <div class="card-heading">
            <div>
                <span class="eyebrow">Jadual Ketiga Akta 172 · JPN Bil. 1/2025</span>
                <h2>Fi permohonan &amp; penilaian bayaran pelan</h2>
            </div>
            @if ($feePkm?->plan_fee_paid_at)
                <span class="status-badge status-approved">Dibayar {{ $feePkm->plan_fee_paid_at->format('d/m/Y') }}</span>
            @elseif ($feePkm?->plan_fee_amount !== null)
                <span class="status-badge status-awaiting_payment">Dinilai RM {{ number_format((float) $feePkm->plan_fee_amount, 2) }}</span>
            @endif
        </div>

        @if ($feeErrors->any())
            <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>@foreach ($feeErrors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>
        @endif

        <dl class="detail-grid">
            <div>
                <dt>Fi pelan direkodkan</dt>
                <dd>{{ $feePkm?->plan_fee_amount !== null ? 'RM '.number_format((float) $feePkm->plan_fee_amount, 2) : 'Belum direkodkan' }}</dd>
            </div>
            <div>
                <dt>Tarikh bayaran pelan</dt>
                <dd>{{ $feePkm?->plan_fee_paid_at?->format('d/m/Y') ?? 'Belum disahkan' }}</dd>
            </div>
            @if ($feeSuggestion['amount'] !== null)
                <div class="detail-span-2">
                    <dt>Anggaran jadual fi MBSP (panduan pegawai)</dt>
                    <dd>
                        <strong>RM {{ number_format($feeSuggestion['amount'], 2) }}</strong>
                        @if ($feeSuggestion['breakdown'] !== [])
                            <small class="block muted">{{ implode(' · ', $feeSuggestion['breakdown']) }}</small>
                        @endif
                    </dd>
                </div>
            @endif
        </dl>

        @if ($canRecordFee)
            <details class="public-details" @if ($feeErrors->any() || $application->current_stage === \App\Enums\ApplicationStage::FeeAssessment) open @endif>
                <summary>{{ $feePkm?->plan_fee_amount !== null ? 'Kemas kini fi pelan atau kira mengikut jadual' : 'Kira & rekod fi pelan PKM' }}</summary>
                <form method="POST" action="{{ route('perancang.fee.update', $application) }}" class="application-form">
                    @csrf
                    <div class="form-grid">
                        <label class="field">
                            <span>Jumlah fi pelan disahkan (RM) <b>*</b></span>
                            <input type="number" step="0.01" min="0" name="plan_fee_amount" value="{{ old('plan_fee_amount', $feePkm?->plan_fee_amount ?? ($feeSuggestion['amount'] !== null ? number_format($feeSuggestion['amount'], 2, '.', '') : '')) }}" required>
                        </label>
                        <label class="field">
                            <span>Tarikh bayaran diterima <small>(jika telah dijelaskan)</small></span>
                            <input type="date" name="plan_fee_paid_at" value="{{ old('plan_fee_paid_at', $feePkm?->plan_fee_paid_at?->toDateString()) }}" max="{{ now('Asia/Kuala_Lumpur')->toDateString() }}">
                        </label>
                    </div>

                    <div class="note-panel">
                        <span>Kalkulator Jadual Fi JPBD (pilihan — tandakan kotak di bawah untuk guna kiraan automatik)</span>
                        <div class="form-grid">
                            <label class="field">
                                <span>Kategori Jadual Ketiga</span>
                                <select name="basis">
                                    @foreach (\App\Services\Perancang\PkmFeeSchedule::BASIS_OPTIONS as $code => $label)
                                        <option value="{{ $code }}" @selected(old('basis') === $code)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="field">
                                <span>Bilangan unit kediaman</span>
                                <input type="number" min="0" name="calc_units" value="{{ old('calc_units', $feePkm?->number_of_units ?? 0) }}">
                            </label>
                            <label class="field">
                                <span>Ruang lantai bukan kediaman (kaki persegi)</span>
                                <input type="number" step="0.01" min="0" name="calc_floor_area_sqft" value="{{ old('calc_floor_area_sqft', $defaultSqft ?? 0) }}">
                            </label>
                            <label class="field">
                                <span>Bilangan pelot pecah sempadan</span>
                                <input type="number" min="0" name="calc_plots" value="{{ old('calc_plots', 0) }}">
                            </label>
                            <label class="field">
                                <span>Pelan Nama Taman &amp; Jalan</span>
                                <select name="park_naming">
                                    <option value="tiada">Tidak berkaitan</option>
                                    <option value="sebelum_apdl" @selected(in_array('nama_taman_jalan', $feePkm?->additional_applications ?? [], true))>Sebelum kelulusan APDL (+RM 200)</option>
                                    <option value="selepas_apdl">Selepas kelulusan APDL (+RM 800)</option>
                                </select>
                            </label>
                            <label class="field">
                                <span>Denda kerja tanpa kebenaran (JPN Bil. 1/2025)</span>
                                <select name="penalty_mode">
                                    @foreach (\App\Services\Perancang\PkmFeeSchedule::PENALTY_MODES as $mode => $label)
                                        <option value="{{ $mode }}" @selected(old('penalty_mode', 'tiada') === $mode)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
                        <label class="checkbox-row">
                            <input type="checkbox" name="include_phasing" value="1" @checked(old('include_phasing'))>
                            <span>Sertakan Pelan Pembahagian Fasa Pembangunan (+RM 100.00)</span>
                        </label>
                        <label class="checkbox-row">
                            <input type="checkbox" name="use_schedule_calculation" value="1" @checked(old('use_schedule_calculation'))>
                            <span>Gunakan kiraan jadual di atas sebagai jumlah fi pelan yang direkodkan</span>
                        </label>
                    </div>

                    <div class="action-row">
                        <button type="submit" class="button button-primary">Simpan penilaian fi</button>
                    </div>
                </form>
            </details>
        @endif
    </section>
@endif
