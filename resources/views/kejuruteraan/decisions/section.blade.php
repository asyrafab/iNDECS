{{-- KEJ-001: approver decisions (ADR-392 increment 2), owner/lots and issued letters. --}}
@php
    $latest = $section['latest'];
    $latestDecision = $latest ? $section['decisions']->firstWhere('recommendation_id', $latest->id) : null;
    $particulars = $section['particulars'];
    $districts = config('seberang_perai.mukims');
    $decisionErrors = $errors->getBag('decision');
    $particularErrors = $errors->getBag('particulars');
@endphp
<section class="content-card panel-stack" id="keputusan-surat" aria-labelledby="keputusan-surat-title">
    <div class="card-heading"><h2 id="keputusan-surat-title">Keputusan dan surat</h2></div>
    <p>Pelulus yang berbeza daripada pegawai penyedia syor mengesahkan keputusan. Surat rasmi dikeluarkan selepas keputusan disahkan.</p>

    <h3>Pemilik dan lot tanah</h3>
    <dl class="detail-list">
        <div><dt>Pemilik / pemaju</dt><dd>{{ $particulars['owner'] ?? 'Belum direkodkan' }}</dd></div>
        <div><dt>Lot</dt><dd>
            @forelse ($particulars['lots'] as $lot)
                <span>Lot {{ $lot['lot_number'] }}, {{ $lot['mukim'] }}, {{ $lot['district'] }}</span>@if (! $loop->last)<br>@endif
            @empty
                Belum direkodkan
            @endforelse
        </dd></div>
    </dl>
    @foreach (['owner_name', 'lots'] as $field)
        @if ($decisionErrors->has($field))<p class="field-error" role="alert">{{ $decisionErrors->first($field) }}</p>@endif
    @endforeach
    @if ($section['canCorrect'] && ! ($latestDecision?->isConfirmed()))
        <details @if ($particularErrors->any()) open @endif>
            <summary>Betulkan butiran pemilik dan lot</summary>
            <form method="POST" action="{{ route('kejuruteraan.particulars.update', $application) }}" class="panel-stack">
                @csrf
                <label class="field"><span>Nama pemilik / pemaju</span><input name="owner_name" maxlength="255" required value="{{ old('owner_name', $particulars['owner']) }}"></label>
                @if ($particularErrors->has('owner_name'))<p class="field-error" role="alert">{{ $particularErrors->first('owner_name') }}</p>@endif
                @foreach (old('lots', $particulars['lots'] ?: [['lot_number' => '', 'district' => '', 'mukim' => '']]) as $i => $lot)
                    <fieldset class="form-grid"><legend>Lot {{ $i + 1 }}</legend>
                        <label class="field"><span>Nombor lot</span><input name="lots[{{ $i }}][lot_number]" maxlength="50" value="{{ $lot['lot_number'] ?? '' }}"></label>
                        <label class="field"><span>Daerah</span><select name="lots[{{ $i }}][district]"><option value="">Pilih daerah</option>
                            @foreach (array_keys($districts) as $district)<option value="{{ $district }}" @selected(($lot['district'] ?? '') === $district)>{{ $district }}</option>@endforeach
                        </select></label>
                        <label class="field"><span>Mukim</span><select name="lots[{{ $i }}][mukim]"><option value="">Pilih mukim</option>
                            @foreach ($districts as $district => $mukims)<optgroup label="{{ $district }}">
                                @foreach ($mukims as $mukim)<option value="{{ $mukim }}" @selected(($lot['mukim'] ?? '') === $mukim && ($lot['district'] ?? '') === $district)>{{ $mukim }}</option>@endforeach
                            </optgroup>@endforeach
                        </select></label>
                        @foreach (['lot_number', 'district', 'mukim'] as $part)
                            @if ($particularErrors->has("lots.$i.$part"))<p class="field-error" role="alert">{{ $particularErrors->first("lots.$i.$part") }}</p>@endif
                        @endforeach
                    </fieldset>
                @endforeach
                @if ($particularErrors->has('lots'))<p class="field-error" role="alert">{{ $particularErrors->first('lots') }}</p>@endif
                <div><button type="submit" class="button button-secondary">Simpan butiran</button></div>
            </form>
        </details>
    @endif

    <h3>Syor terkini</h3>
    @if ($latest)
        <p>Semakan {{ $latest->revision }} · {{ \App\Models\ApplicationDecision::OUTCOME_LABELS[$latest->outcome] ?? $latest->outcome }} · disediakan oleh {{ $latest->actor?->name }}</p>
        @if ($latestDecision)
            <p><span class="status-badge {{ $latestDecision->isConfirmed() ? 'status-approved' : 'status-pending' }}">{{ $latestDecision->isConfirmed() ? 'Keputusan disahkan' : 'Dikembalikan' }}</span></p>
        @elseif ($section['canDecide'])
            @if ((int) $latest->actor_id === (int) auth()->id())
                <p class="muted">Anda menyediakan syor ini. Pelulus lain perlu mengesahkannya.</p>
            @else
                <form method="POST" action="{{ route('kejuruteraan.decisions.confirm', $application) }}" class="panel-stack">
                    @csrf
                    <input type="hidden" name="recommendation_id" value="{{ $latest->id }}">
                    <input type="hidden" name="expected_revision" value="{{ $latest->revision }}">
                    <label class="field"><span>Catatan pelulus (pilihan)</span><textarea name="note" rows="2" maxlength="4000">{{ old('note') }}</textarea></label>
                    <div><button type="submit" class="button button-primary"><x-icon name="check" />Sahkan keputusan</button></div>
                </form>
                <form method="POST" action="{{ route('kejuruteraan.decisions.return', $application) }}" class="panel-stack">
                    @csrf
                    <input type="hidden" name="recommendation_id" value="{{ $latest->id }}">
                    <input type="hidden" name="expected_revision" value="{{ $latest->revision }}">
                    <label class="field"><span>Sebab dikembalikan</span><textarea name="note" rows="2" maxlength="4000"></textarea></label>
                    @if ($decisionErrors->has('note'))<p class="field-error" role="alert">{{ $decisionErrors->first('note') }}</p>@endif
                    <div><button type="submit" class="button button-secondary">Kembalikan kepada pegawai</button></div>
                </form>
            @endif
        @else
            <p class="muted">Menunggu pengesahan pelulus.</p>
        @endif
    @else
        <p class="muted">Belum ada syor.</p>
    @endif

    @php
        $issuedDecisionIds = $section['letters']->pluck('decision_id')->all();
        $issuable = $latestDecision && $latestDecision->isConfirmed() && in_array($latestDecision->outcome, ['approve', 'reject'], true)
            && ! in_array($latestDecision->id, $issuedDecisionIds, true);
        $templateKey = $latestDecision ? (\App\Services\Kejuruteraan\LjupLetterService::TEMPLATES[$latestDecision->outcome] ?? null) : null;
        $letterErrors = $errors->getBag('letter');
    @endphp
    @if ($latestDecision && $latestDecision->isConfirmed())
        <h3>Surat rasmi</h3>
        @if ($latestDecision->outcome === 'amend')
            <p class="muted">Keputusan Perlu pindaan belum boleh dikeluarkan sebagai surat rasmi (ADR-392).</p>
        @elseif ($issuable)
            <p><a class="button button-secondary" href="{{ route('kejuruteraan.letters.preview', [$application, $latestDecision]) }}" target="_blank" rel="noopener">Pratonton draf surat</a></p>
            @if ($section['canDecide'] && $templateKey && config("signing.templates.$templateKey.approved"))
                <form method="POST" action="{{ route('kejuruteraan.letters.issue', [$application, $latestDecision]) }}">
                    @csrf
                    <button type="submit" class="button button-primary"><x-icon name="check" />Keluarkan surat bertandatangan digital</button>
                </form>
            @elseif ($section['canDecide'])
                <p class="muted">Templat surat belum diluluskan oleh jabatan. Hanya pratonton draf tersedia.</p>
            @endif
        @endif
    @endif

    @if ($section['letters']->isNotEmpty())
        <h3>Surat dikeluarkan</h3>
        <ul class="plain-list">
            @foreach ($section['letters'] as $issued)
                <li class="panel-stack">
                    <div><strong>{{ $issued->reference_no }}</strong> ·
                        @if ($issued->state === 'issued')
                            <span class="status-badge {{ $issued->status === 'active' ? 'status-approved' : 'status-pending' }}">{{ $issued->statusLabel() }}</span>
                            · {{ $issued->issued_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }}
                            · kod {{ \App\Services\Signing\VerificationCode::format($issued->verification_code) }}
                            · <a href="{{ route('kejuruteraan.letters.download', [$application, $issued]) }}">Muat turun</a>
                        @else
                            <span class="status-badge status-pending">{{ $issued->state === 'failed' || $issued->last_error ? 'Gagal dikeluarkan' : 'Sedang disediakan' }}</span>
                            @if ($issued->last_error)<span class="muted">— {{ $issued->last_error }}</span>@endif
                        @endif
                    </div>
                    @if ($section['canDecide'] && ($issued->state === 'failed' || ($issued->state === 'pending' && $issued->last_error)))
                        <form method="POST" action="{{ route('kejuruteraan.letters.retry', [$application, $issued]) }}">@csrf<button type="submit" class="button button-secondary button-small">Cuba semula</button></form>
                    @endif
                    @if ($section['canDecide'] && $issued->state === 'issued' && $issued->status === 'active')
                        <details><summary>Batalkan surat</summary>
                            <form method="POST" action="{{ route('kejuruteraan.letters.revoke', [$application, $issued]) }}" class="panel-stack">
                                @csrf
                                <label class="field"><span>Sebab pembatalan</span><textarea name="reason" rows="2" maxlength="2000" required></textarea></label>
                                @if ($letterErrors->has('reason'))<p class="field-error" role="alert">{{ $letterErrors->first('reason') }}</p>@endif
                                <div><button type="submit" class="button button-secondary">Batalkan surat</button></div>
                            </form>
                        </details>
                    @endif
                    @if ($issued->status === 'revoked')<p class="muted">Dibatalkan: {{ $issued->revoke_reason }}</p>@endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($section['decisions']->isNotEmpty())
        <h3>Sejarah keputusan</h3>
        <ul class="plain-list">
            @foreach ($section['decisions'] as $decision)
                <li>{{ $decision->decided_at->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }} · {{ $decision->isConfirmed() ? 'Disahkan' : 'Dikembalikan' }} · {{ $decision->outcomeLabel() }} (syor semakan {{ $decision->recommendation_revision }}) · {{ $decision->actor?->name }}@if ($decision->note) — {{ $decision->note }}@endif</li>
            @endforeach
        </ul>
    @endif

</section>
