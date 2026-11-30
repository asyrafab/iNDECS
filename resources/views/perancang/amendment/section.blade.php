{{-- Workshop PRC-008: Lulus dengan pindaan on the PKM page. --}}
@php
    $amendmentService = app(\App\Services\Perancang\PkmAmendmentFollowupService::class);
    $followup = $amendmentService->current($application);
    $amendmentRounds = $followup ? $amendmentService->rounds($followup) : collect();
    $canAmend = auth()->user()->canPerformPkm('perancang.km.amendment');
    $amendmentErrors = $errors->getBag('pindaan');
    $isOpen = $followup && in_array($followup->state, \App\Services\Perancang\PkmAmendmentFollowupService::OPEN, true);
    $statusValue = $application->current_status?->value;
    $canRecordNew = $canAmend && ! $isOpen && ! in_array($statusValue, ['rejected', 'withdrawn', 'closed'], true);
@endphp
@if ($followup || $canRecordNew)
    <section class="content-card detail-card" id="lulus-pindaan">
        <div class="card-heading">
            <div><span class="eyebrow">Keputusan mesyuarat OSC</span><h2>Lulus dengan pindaan</h2></div>
            @if ($followup)<span @class(['km-state', 'km-state-tamat' => in_array($followup->state, ['perlu_manual', 'disyorkan_tolak'], true)])>{{ \App\Services\Perancang\PkmAmendmentFollowupService::STATES[$followup->state] ?? $followup->state }}</span>@endif
        </div>
        @if ($amendmentErrors->any())
            <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>@foreach ($amendmentErrors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>
        @endif

        @if ($followup)
            @if ($followup->state === 'perlu_manual')
                <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div><strong>Perlu dicadangkan secara manual.</strong> {{ $followup->manual_reason }} Cadangkan PKM ini ke mesyuarat OSC seterusnya melalui modul mesyuarat.</div></div>
            @elseif ($followup->state === 'disyorkan_tolak')
                <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>Pindaan belum dipatuhi selepas mesyuarat akhir. Penolakan disyorkan untuk keputusan jawatankuasa; rekod keputusan selepas mesyuarat.</div></div>
            @endif
            <dl class="detail-grid">
                <div><dt>Diputuskan</dt><dd>{{ \Illuminate\Support\Carbon::parse($followup->decided_on)->format('d/m/Y') }}{{ $followup->meeting_number ? ' · Bil. '.$followup->meeting_number : '' }}</dd></div>
                <div><dt>Pusingan</dt><dd>Pusingan {{ $followup->current_round }} daripada {{ $followup->max_rounds }}</dd></div>
                <div class="detail-span-2"><dt>Pindaan yang diperlukan</dt><dd class="referral-comments">{{ $followup->amendments }}</dd></div>
                @if ($followup->complied_on)
                    <div class="detail-span-2"><dt>Pindaan dipatuhi</dt><dd>{{ \Illuminate\Support\Carbon::parse($followup->complied_on)->format('d/m/Y') }} · {{ $followup->plan_reference }}</dd></div>
                @endif
                @if ($followup->committee_decision)
                    <div class="detail-span-2"><dt>Keputusan jawatankuasa</dt><dd>{{ \App\Services\Perancang\PkmAmendmentFollowupService::DECISIONS[$followup->committee_decision] ?? $followup->committee_decision }} · {{ \Illuminate\Support\Carbon::parse($followup->committee_decided_on)->format('d/m/Y') }}</dd></div>
                @endif
            </dl>
            @if ($amendmentRounds->isNotEmpty())
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Pusingan</th><th>Mesyuarat OSC</th><th>Tarikh</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($amendmentRounds as $round)
                                <tr>
                                    <td>{{ $round->round }}</td>
                                    <td>{{ $round->meeting_number }}</td>
                                    <td>{{ \Illuminate\Support\Carbon::parse($round->scheduled_at)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}</td>
                                    <td>{{ $round->is_final ? 'Mesyuarat akhir' : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($canAmend && $isOpen)
                <div class="km-forms">
                    <form method="POST" action="{{ route('perancang.amendment.comply', $application) }}" class="application-form inline-fields">
                        @csrf
                        <label class="field"><span>Pindaan dipatuhi pada</span><input type="date" name="complied_on" max="{{ now('Asia/Kuala_Lumpur')->toDateString() }}" required></label>
                        <label class="field"><span>Rujukan pelan pindaan</span><input name="plan_reference" maxlength="160" required></label>
                        <button type="submit" class="button button-primary">Rekod pindaan dipatuhi</button>
                    </form>
                    @if ($followup->state === 'disyorkan_tolak')
                        <form method="POST" action="{{ route('perancang.amendment.decide', $application) }}" class="application-form inline-fields">
                            @csrf
                            <label class="field"><span>Keputusan jawatankuasa</span>
                                <select name="decision" required>
                                    @foreach (\App\Services\Perancang\PkmAmendmentFollowupService::DECISIONS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                                </select>
                            </label>
                            <label class="field"><span>Tarikh mesyuarat</span><input type="date" name="decided_on" max="{{ now('Asia/Kuala_Lumpur')->toDateString() }}" required></label>
                            <button type="submit" class="button button-secondary">Rekod keputusan</button>
                        </form>
                    @endif
                </div>
            @endif
        @endif

        @if ($canRecordNew)
            <details class="referral-send" @if ($amendmentErrors->hasAny(['decided_on', 'amendments'])) open @endif>
                <summary>Rekod keputusan lulus dengan pindaan</summary>
                <form method="POST" action="{{ route('perancang.amendment.store', $application) }}" class="application-form">
                    @csrf
                    <div class="inline-fields">
                        <label class="field"><span>Tarikh mesyuarat diputuskan</span><input type="date" name="decided_on" max="{{ now('Asia/Kuala_Lumpur')->toDateString() }}" required></label>
                        <label class="field"><span>Bil. mesyuarat</span><input name="meeting_number" maxlength="60" placeholder="Contoh: 22/2026"></label>
                    </div>
                    <label class="field"><span>Pindaan yang diperlukan</span><textarea name="amendments" rows="4" maxlength="5000" required></textarea></label>
                    <p class="helper-text">iNDECS akan mencadangkan PKM ini ke mesyuarat OSC seterusnya. Jika pindaan belum dipatuhi, ia dibawa ke mesyuarat berikutnya sebagai mesyuarat akhir, dan penolakan disyorkan kepada jawatankuasa.</p>
                    <button type="submit" class="button button-secondary">Rekod keputusan</button>
                </form>
            </details>
        @endif
    </section>
@endif
