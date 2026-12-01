{{-- PRC-001 Part 2: the registering company and the other party it assigned (PSP <-> Pemaju). --}}
@if ($draft->company_id !== null)
    @php
        $partyAccess = app(\App\Services\Portal\DraftAccess::class);
        $registering = $draft->company;
        $party = $draft->parties()->whereIn('status', \App\Models\DraftParty::LIVE)->with('company')->first();
        $canManageParties = $partyAccess->can(auth()->user(), $draft, 'manage_parties')
            && ! \App\Services\Portal\DraftPartyService::paymentStarted($draft);
        $wantedType = $registering?->type === 'psp' ? 'developer' : 'psp';
        $partyBag = $errors->getBag('parties');
    @endphp
    <section class="form-card" id="pihak" aria-labelledby="pihak-title">
        <div class="form-section-heading"><div><h2 id="pihak-title">Pihak terlibat</h2>
            <p>Syarikat pendaftar mengisi butiran, membayar dan menghantar. Pihak yang ditugaskan melihat dokumen yang dikongsi dan memuat naik dokumennya sendiri.</p></div></div>
        <dl class="public-details">
            <div><dt>Syarikat pendaftar</dt><dd>{{ $registering?->name }} · {{ $registering?->typeLabel() }}</dd></div>
            <div><dt>Pihak yang ditugaskan</dt>
                <dd>@if ($party){{ $party->company->name }} · {{ $party->company->typeLabel() }} · <span class="status-badge {{ $party->status === 'active' ? 'status-compliant' : 'status-pending' }}">{{ \App\Models\DraftParty::STATUS_LABELS[$party->status] }}</span>@else Tiada @endif</dd></div>
        </dl>
        @if ($canManageParties)
            @if ($party)
                <form method="POST" action="{{ route('portal.drafts.parties.withdraw', $draft) }}" class="inline-form">@csrf @method('DELETE')
                    <button class="button button-ghost button-small" type="submit">Tarik balik {{ $party->company->name }}</button></form>
            @else
                <form method="POST" action="{{ route('portal.drafts.parties.invite', $draft) }}" class="public-form">@csrf
                    <label class="field"><span>Nombor SSM {{ \App\Models\Company::TYPE_LABELS[$wantedType] }}</span>
                        <input name="ssm_number" required maxlength="20" autocomplete="off" value="{{ old('ssm_number') }}"></label>
                    @if ($partyBag->has('ssm_number'))<p class="field-error" role="alert">{{ $partyBag->first('ssm_number') }}</p>@endif
                    <button class="button button-secondary button-small" type="submit">Jemput</button>
                </form>
            @endif
        @endif
    </section>
@endif
