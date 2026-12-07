{{-- Workshop PRC-003 Part 1: KM validity on the PKM page. --}}
@php
    $kmService = app(\App\Services\Perancang\KmValidityService::class);
    $kmPkm = $application->pkm;
    $kmState = $kmService->state($kmPkm);
    $kmExtensions = $kmService->extensions($application);
    $kmPlans = $kmService->linkedPlans($application);
    $kmLate = $kmPlans->filter(fn ($plan) => $kmService->borangBAfterExpiry($plan->bangunan, $kmPkm))->values();
    $kmCanRecord = auth()->user()->canPerformPkm('perancang.km.validity');
    $kmCanRemove = auth()->user()->canPerformPkm('perancang.km.extension.remove');
    $kmErrors = $errors->getBag('km');
    $kmPortal = app(\App\Services\Perancang\KmPortalService::class);
    $kmAccess = $kmPortal->accessFor($application);
    $kmRequests = $kmPortal->requests($application);
    $kmPending = $kmRequests->firstWhere('status', 'menunggu');
    $kmPermanentPlan = $kmPkm?->km_permanent_by_application_id ? $kmPlans->firstWhere('id', $kmPkm->km_permanent_by_application_id) : null;
    $kmNextExtensionQuote = ($kmPkm?->km_issued_on && ! $kmPkm?->km_permanent_at && $kmExtensions->count() < \App\Services\Perancang\KmValidityService::MAX_EXTENSIONS)
        ? app(\App\Services\Perancang\PkmFeeSchedule::class)->extensionQuoteForPkm($kmPkm, $kmExtensions->count() + 1)
        : null;
@endphp
<section class="content-card detail-card km-validity" id="tempoh-km">
    <div class="card-heading">
        <div><span class="eyebrow">Kebenaran Merancang</span><h2>Tempoh sah KM</h2></div>
        <span @class(['km-state', 'km-state-'.$kmState])>{{ $kmService->stateLabel($kmState) }}</span>
    </div>

    @if ($kmErrors->any())
        <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>@foreach ($kmErrors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>
    @endif
    @foreach ($kmLate as $plan)
        <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>KM telah tamat tempoh sebelum tarikh Borang B pelan {{ $plan->application_reference }} ({{ $plan->bangunan->borang_b_date->format('d/m/Y') }}). KM tidak dijadikan kekal; semak dengan Jabatan Bangunan.</div></div>
    @endforeach

    <dl class="detail-grid">
        <div><dt>KM dikeluarkan</dt><dd>{{ $kmPkm?->km_issued_on?->format('d/m/Y') ?? 'Belum direkodkan' }}</dd></div>
        <div><dt>Sah sehingga</dt><dd>{{ $kmState === 'kekal' ? 'Kekal' : ($kmPkm?->approval_valid_until?->format('d/m/Y') ?? '—') }}</dd></div>
        <div><dt>Perlanjutan</dt><dd>{{ $kmExtensions->count() }} daripada {{ \App\Services\Perancang\KmValidityService::MAX_EXTENSIONS }}</dd></div>
        <div><dt>Kelulusan kekal</dt><dd>
            @if ($kmPkm?->km_permanent_at)
                {{ $kmPkm->km_permanent_at->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }} · Borang B pelan {{ $kmPermanentPlan?->application_reference ?? '—' }}
            @else
                Selepas Borang B dan kerja bermula direkodkan oleh Jabatan Bangunan
            @endif
        </dd></div>
        @if ($kmNextExtensionQuote)
            <div class="detail-span-2">
                <dt>Fi perlanjutan seterusnya (JPN Bil. 1/2025)</dt>
                <dd>
                    {{ $kmNextExtensionQuote['summary'] }}
                    @if ($kmNextExtensionQuote['technical_referral_note'])
                        <small class="block muted">{{ $kmNextExtensionQuote['technical_referral_note'] }}</small>
                    @endif
                </dd>
            </div>
        @endif
    </dl>

    @if ($kmExtensions->isNotEmpty())
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Bil.</th><th>Diluluskan</th><th>Rujukan surat</th><th>Sah sehingga</th><th>Direkod oleh</th><th></th></tr></thead>
                <tbody>
                    @foreach ($kmExtensions as $extension)
                        <tr>
                            <td>{{ $extension->sequence }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($extension->approved_on)->format('d/m/Y') }}</td>
                            <td>{{ $extension->letter_reference }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($extension->previous_valid_until)->format('d/m/Y') }} → {{ \Illuminate\Support\Carbon::parse($extension->new_valid_until)->format('d/m/Y') }}</td>
                            <td>{{ $extension->recorded_by_name }}{{ $extension->source === 'portal' ? ' (permohonan portal)' : '' }}</td>
                            <td>
                                @if ($kmCanRemove && $loop->last && ! $kmPkm?->km_permanent_at)
                                    <form method="POST" action="{{ route('perancang.km.extension.destroy', [$application, $extension->id]) }}" class="inline-form">
                                        @csrf
                                        @method('DELETE')
                                        <input name="reason" maxlength="500" placeholder="Sebab dibuang" aria-label="Sebab perlanjutan dibuang" required>
                                        <button type="submit" class="button button-ghost button-small" data-confirm="Buang perlanjutan terakhir ini?">Buang</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($kmPlans->isNotEmpty())
        <p class="helper-text">Pelan bangunan berkaitan: {{ $kmPlans->map(fn ($plan) => $plan->application_reference.($plan->bangunan?->borang_b_date ? ' (Borang B '.$plan->bangunan->borang_b_date->format('d/m/Y').')' : ''))->implode(', ') }}</p>
    @endif

    @if ($kmPending)
        <div class="km-request">
            <h3 class="subsection-title">Permohonan perlanjutan dari portal</h3>
            <p>{{ $kmPending->requester_name }} ({{ $kmPending->requester_email }}) · {{ \Illuminate\Support\Carbon::parse($kmPending->created_at)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }} ·
                <a href="{{ route('perancang.km.requests.letter', $kmPending->id) }}">{{ $kmPending->letter_name }}</a></p>
            @if ($kmPending->notes)<p class="muted">{{ $kmPending->notes }}</p>@endif
            @if ($kmCanRecord)
                <form method="POST" action="{{ route('perancang.km.requests.approve', $kmPending->id) }}" class="application-form inline-fields">
                    @csrf
                    <label class="field"><span>Diluluskan pada</span><input type="date" name="approved_on" value="{{ now('Asia/Kuala_Lumpur')->toDateString() }}" max="{{ now('Asia/Kuala_Lumpur')->toDateString() }}" required></label>
                    <label class="field"><span>Rujukan surat kelulusan</span><input name="letter_reference" maxlength="160" required></label>
                    <button type="submit" class="button button-primary">Luluskan (+1 tahun)</button>
                </form>
                <form method="POST" action="{{ route('perancang.km.requests.reject', $kmPending->id) }}" class="application-form inline-fields">
                    @csrf
                    <label class="field"><span>Sebab ditolak</span><input name="decision_note" maxlength="2000" required></label>
                    <button type="submit" class="button button-ghost">Tolak</button>
                </form>
            @endif
        </div>
    @endif

    <div class="km-portal">
        <h3 class="subsection-title">Akses portal pemaju / PSP</h3>
        @forelse ($kmAccess as $access)
            <div class="km-portal-row">
                <span>{{ $access->name }} · {{ $access->email }}</span>
                @if ($kmCanRecord)
                    <form method="POST" action="{{ route('perancang.km.portal.revoke', [$application, $access->id]) }}">@csrf @method('DELETE')<button type="submit" class="button button-ghost button-small" data-confirm="Tamatkan akses portal akaun ini?">Tamatkan</button></form>
                @endif
            </div>
        @empty
            <p class="muted">Belum ada akaun portal dipautkan. Pemaju boleh memohon perlanjutan dalam talian selepas dipautkan.</p>
        @endforelse
        @if ($kmCanRecord)
            <form method="POST" action="{{ route('perancang.km.portal.grant', $application) }}" class="application-form inline-fields">
                @csrf
                <label class="field"><span>E-mel akaun portal</span><input type="email" name="email" maxlength="255" required></label>
                <button type="submit" class="button button-secondary">Pautkan akaun</button>
            </form>
        @endif
    </div>

    @if ($kmCanRecord && ! $kmPkm?->km_permanent_at)
        <div class="km-forms">
            @if ($kmExtensions->isEmpty())
                <form method="POST" action="{{ route('perancang.km.issue', $application) }}" class="application-form inline-fields">
                    @csrf
                    <label class="field"><span>Tarikh KM dikeluarkan</span><input type="date" name="km_issued_on" value="{{ old('km_issued_on', $kmPkm?->km_issued_on?->toDateString()) }}" max="{{ now('Asia/Kuala_Lumpur')->toDateString() }}" required></label>
                    <button type="submit" class="button button-secondary">{{ $kmPkm?->km_issued_on ? 'Betulkan tarikh' : 'Rekod tarikh' }}</button>
                </form>
            @endif
            @if ($kmPkm?->km_issued_on && $kmExtensions->count() < \App\Services\Perancang\KmValidityService::MAX_EXTENSIONS)
                <form method="POST" action="{{ route('perancang.km.extend', $application) }}" class="application-form inline-fields">
                    @csrf
                    <label class="field"><span>Perlanjutan diluluskan pada</span><input type="date" name="approved_on" value="{{ old('approved_on') }}" max="{{ now('Asia/Kuala_Lumpur')->toDateString() }}" required></label>
                    <label class="field"><span>Rujukan surat</span><input name="letter_reference" value="{{ old('letter_reference') }}" maxlength="160" required></label>
                    <label class="field"><span>Catatan</span><input name="notes" value="{{ old('notes') }}" maxlength="2000"></label>
                    <button type="submit" class="button button-secondary">Rekod perlanjutan (+1 tahun)</button>
                </form>
            @endif
        </div>
    @endif
</section>
