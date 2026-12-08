{{-- Borang J: follow-up of conditional PKM decisions (replaces the PRC-008 "Lulus dengan pindaan" section). --}}
@php
    $borangJ = app(\App\Services\Perancang\BorangJ\FollowupService::class);
    $bjFollowup = $borangJ->current($application);
    $bjCanManage = auth()->user()->canPerformPkm('perancang.km.amendment');
    $bjOpen = $bjFollowup && $bjFollowup->state !== 'selesai';
    $bjStatus = $application->current_status?->value;
    $bjCanStart = $bjCanManage && ! $bjOpen && in_array($bjStatus, \App\Services\Perancang\BorangJ\FollowupService::RECORDABLE, true);
    $bjErrors = $errors->getBag('borangj');
    $bjLegacy = app(\App\Services\Perancang\PkmAmendmentFollowupService::class)->history($application);
    $bjToday = now('Asia/Kuala_Lumpur')->startOfDay();
    $bjIssueTypes = $borangJ->issueTypes();
    $bjAgencies = \App\Services\Osc\OscPhase6AgencyClearancesService::AGENCIES;
    $bjDepartments = \Illuminate\Support\Facades\DB::table('core.departments')->orderBy('name')->pluck('name', 'id');
    $bjPartyName = fn ($party) => match ($party->party_type) {
        'agency' => $party->party_code,
        'department' => $bjDepartments[$party->party_code] ?? $party->party_code,
        default => 'Pemaju',
    };
    $bjStateTone = ['menunggu_maklumbalas' => 'status-info', 'sedia_diperaku' => 'status-compliant', 'disyorkan_tarik_balik' => 'status-critical',
        'menunggu_keputusan' => 'status-attention', 'selesai' => 'status-pending'];
    $bjItemTone = ['belum' => 'status-pending', 'dipatuhi' => 'status-compliant', 'tidak_berkaitan' => 'status-info'];
    if ($bjFollowup) {
        $bjItems = $borangJ->items($bjFollowup);
        $bjDecisions = $borangJ->decisions($bjFollowup);
        $bjDeadline = \Illuminate\Support\Carbon::parse($bjFollowup->deadline_on, 'Asia/Kuala_Lumpur')->startOfDay();
        $bjDaysLeft = (int) $bjToday->diffInDays($bjDeadline, false);
        // Paused after Tangguh / Rujuk SPC / Rujuk JPN until the first OSC meeting after that decision, scheduled or not.
        $bjPaused = $bjOpen && \App\Services\Perancang\BorangJ\FollowupState::paused($bjFollowup, $bjToday->toDateString());
        $bjPausedMeeting = $bjPaused ? \App\Services\Perancang\BorangJ\FollowupState::pauseMeeting($bjFollowup) : null;
        $bjSuggester = app(\App\Services\Perancang\BorangJ\PartySuggester::class);
        // Edit rows: current items (an item with no party gets the suggested ones), then two blank rows for new items.
        $bjEditRows = $bjItems->map(fn ($item) => ['label' => $item->label, 'text' => $item->text, 'suggested' => $item->parties->isEmpty(),
            'parties' => $item->parties->isEmpty()
                ? collect($bjSuggester->suggest($item->text))->map(fn ($p) => $p['party_type'].'|'.$p['party_code'])->all()
                : $item->parties->map(fn ($p) => $p->party_type.'|'.$p->party_code)->all()])
            ->concat([['label' => null, 'text' => '', 'suggested' => false, 'parties' => []], ['label' => null, 'text' => '', 'suggested' => false, 'parties' => []]])
            ->values();
        $bjEditRows = collect(old('items', $bjEditRows->all()))->map(fn ($row) => [
            'label' => $row['label'] ?? null, 'text' => $row['text'] ?? '', 'suggested' => $row['suggested'] ?? false, 'parties' => (array) ($row['parties'] ?? [])]);
    }
@endphp
@if ($bjFollowup || $bjCanStart || $bjLegacy->isNotEmpty())
    <section class="content-card detail-card" id="borang-j">
        <div class="card-heading">
            <div><span class="eyebrow">Tindakan susulan syarat</span><h2>Borang J</h2></div>
            @if ($bjFollowup)<span class="status-badge {{ $bjStateTone[$bjFollowup->state] ?? 'status-pending' }}">{{ \App\Services\Perancang\BorangJ\FollowupService::STATE_LABELS[$bjFollowup->state] ?? $bjFollowup->state }}</span>@endif
        </div>
        @if ($bjErrors->any())
            <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>@foreach ($bjErrors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>
        @endif

        @if ($bjFollowup)
            @if ($bjFollowup->state === 'disyorkan_tarik_balik')
                <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>Tarikh akhir telah lepas dan syarat belum dipatuhi sepenuhnya. Tarik balik disyorkan untuk keputusan Jawatankuasa OSC; rekod keputusan selepas mesyuarat.</div></div>
            @elseif ($bjFollowup->state === 'sedia_diperaku')
                <div class="alert alert-info" role="status"><x-icon name="circle-check" /><div>Semua syarat telah dipatuhi atau tidak berkaitan. Borang J sedia diperaku kepada Jawatankuasa OSC.</div></div>
            @endif
            <dl class="detail-grid">
                <div><dt>Mesyuarat sumber</dt><dd>{{ \Illuminate\Support\Carbon::parse($bjFollowup->source_meeting_on)->format('d/m/Y') }}{{ $bjFollowup->source_meeting_number ? ' · Bil. '.$bjFollowup->source_meeting_number : '' }}{{ $bjFollowup->agenda_number ? ' · Agenda '.$bjFollowup->agenda_number : '' }}<small class="muted block">{{ $bjFollowup->source === 'nadi' ? 'Keputusan NADI' : 'Direkod secara manual' }}</small></dd></div>
                <div><dt>Tarikh akhir</dt><dd>{{ $bjDeadline->format('d/m/Y') }}
                    @if ($bjOpen)
                        <small class="{{ $bjDaysLeft < 0 ? 'timer-overdue' : 'muted' }}">· {{ $bjDaysLeft > 0 ? $bjDaysLeft.' hari lagi' : ($bjDaysLeft === 0 ? 'hari ini' : 'lewat '.abs($bjDaysLeft).' hari') }}</small>
                    @endif
                    @if ($bjPaused)
                        <small class="muted block">@if ($bjPausedMeeting)Syor tarik balik ditangguhkan sehingga mesyuarat {{ $bjPausedMeeting->number }} ({{ \Illuminate\Support\Carbon::parse($bjPausedMeeting->scheduled_at)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}).@else Syor tarik balik ditangguhkan sehingga mesyuarat JK OSC seterusnya (belum dijadualkan).@endif</small>
                    @endif
                </dd></div>
                <div class="detail-span-2"><dt>Keputusan jawatankuasa</dt><dd class="referral-comments">{{ $bjFollowup->decision_text }}</dd></div>
                @if ($bjFollowup->state === 'selesai')
                    <div class="detail-span-2"><dt>Ditutup</dt><dd>{{ \App\Services\Perancang\BorangJ\FollowupService::CLOSED_REASON_LABELS[$bjFollowup->closed_reason] ?? $bjFollowup->closed_reason }}{{ $bjFollowup->closed_at ? ' · '.\Illuminate\Support\Carbon::parse($bjFollowup->closed_at)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') : '' }}</dd></div>
                @endif
            </dl>

            <div class="subsection-block">
                <h3>Syarat</h3>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Syarat</th><th>Teks</th><th>Pihak bertanggungjawab</th><th>Status</th>@if ($bjCanManage && $bjOpen)<th></th>@endif</tr></thead>
                        <tbody>
                            @forelse ($bjItems as $item)
                                <tr>
                                    <td>{{ $item->label ?: $item->position }}</td>
                                    <td class="referral-comments">{{ $item->text }}</td>
                                    <td>{{ $item->parties->isEmpty() ? '—' : $item->parties->map($bjPartyName)->implode(', ') }}</td>
                                    <td><span class="status-badge {{ $bjItemTone[$item->status] ?? 'status-pending' }}">{{ \App\Services\Perancang\BorangJ\FollowupService::ITEM_STATUS_LABELS[$item->status] ?? $item->status }}</span></td>
                                    @if ($bjCanManage && $bjOpen)
                                        <td>
                                            <form method="POST" action="{{ route('perancang.borang-j.mark', [$application, $item->id]) }}" class="inline-form">
                                                @csrf
                                                @foreach (\App\Services\Perancang\BorangJ\FollowupService::ITEM_STATUS_LABELS as $status => $label)
                                                    @continue($status === $item->status)
                                                    <button type="submit" name="status" value="{{ $status }}" class="button button-ghost button-small">{{ $label }}</button>
                                                @endforeach
                                            </form>
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="{{ $bjCanManage && $bjOpen ? 5 : 4 }}" class="muted">Tiada syarat direkodkan.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="subsection-block">
                <h3>Penilaian Perancang</h3>
                <dl class="detail-grid">
                    <div><dt>Syor</dt><dd>{{ \App\Services\Perancang\BorangJ\FollowupService::RECOMMENDATION_LABELS[$bjFollowup->recommendation] ?? $bjFollowup->recommendation }}</dd></div>
                    <div><dt>Kategori isu</dt><dd>{{ $bjFollowup->issue_type ? $bjFollowup->issue_type.' · '.($bjIssueTypes[$bjFollowup->issue_type]['label'] ?? '') : '—' }}</dd></div>
                    @if ($bjFollowup->issue_type && filled($bjIssueTypes[$bjFollowup->issue_type]['guidance'] ?? null))
                        <div class="detail-span-2"><dt>Panduan tindakan</dt><dd class="referral-comments">{{ $bjIssueTypes[$bjFollowup->issue_type]['guidance'] }}</dd></div>
                    @endif
                    <div class="detail-span-2"><dt>Catatan Perancang</dt><dd class="referral-comments">{{ $bjFollowup->perancang_note ?: '—' }}</dd></div>
                </dl>
            </div>

            @if ($bjDecisions->isNotEmpty())
                <div class="subsection-block">
                    <h3>Keputusan Jawatankuasa OSC</h3>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead><tr><th>Tarikh</th><th>Bil. mesyuarat</th><th>Keputusan</th><th>Tarikh akhir baharu</th><th>Catatan</th></tr></thead>
                            <tbody>
                                @foreach ($bjDecisions as $decision)
                                    <tr>
                                        <td>{{ \Illuminate\Support\Carbon::parse($decision->decided_on)->format('d/m/Y') }}</td>
                                        <td>{{ $decision->meeting_number ?: '—' }}</td>
                                        <td>{{ \App\Services\Perancang\BorangJ\FollowupService::DECISION_LABELS[$decision->decision] ?? $decision->decision }}</td>
                                        <td>{{ $decision->new_deadline_on ? \Illuminate\Support\Carbon::parse($decision->new_deadline_on)->format('d/m/Y') : '—' }}</td>
                                        <td class="referral-comments">{{ $decision->note ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            @if ($bjCanManage && $bjOpen)
                <div class="km-forms">
                    <details class="referral-send" @if ($bjErrors->has('items') || collect($bjErrors->keys())->contains(fn ($key) => str_starts_with($key, 'items.'))) open @endif>
                        <summary>Kemas kini syarat dan pihak bertanggungjawab</summary>
                        <form method="POST" action="{{ route('perancang.borang-j.items', $application) }}" class="application-form">
                            @csrf
                            <p class="helper-text">Kosongkan teks syarat untuk membuangnya. Status syarat dikekalkan selagi teksnya tidak berubah.</p>
                            @foreach ($bjEditRows as $i => $row)
                                <div class="subsection-block">
                                    <h3>Syarat {{ $i + 1 }}</h3>
                                    <div class="inline-fields">
                                        <label class="field"><span>Label</span><input name="items[{{ $i }}][label]" value="{{ $row['label'] }}" maxlength="30" placeholder="Contoh: (a)"></label>
                                    </div>
                                    <label class="field"><span>Teks syarat</span><textarea name="items[{{ $i }}][text]" rows="3" maxlength="5000">{{ $row['text'] }}</textarea></label>
                                    <details>
                                        <summary>Pihak bertanggungjawab ({{ count($row['parties']) }} dipilih{{ $row['suggested'] && count($row['parties']) ? ', dicadangkan' : '' }})</summary>
                                        <div class="inline-fields">
                                            <label class="checkbox-field"><input type="checkbox" name="items[{{ $i }}][parties][]" value="pemaju|PEMAJU" @checked(in_array('pemaju|PEMAJU', $row['parties'], true))>Pemaju</label>
                                            @foreach ($bjDepartments as $code => $name)
                                                <label class="checkbox-field"><input type="checkbox" name="items[{{ $i }}][parties][]" value="department|{{ $code }}" @checked(in_array('department|'.$code, $row['parties'], true))>{{ $name }}</label>
                                            @endforeach
                                            @foreach ($bjAgencies as $code => $name)
                                                <label class="checkbox-field" title="{{ $name }}"><input type="checkbox" name="items[{{ $i }}][parties][]" value="agency|{{ $code }}" @checked(in_array('agency|'.$code, $row['parties'], true))>{{ $code }}</label>
                                            @endforeach
                                        </div>
                                    </details>
                                </div>
                            @endforeach
                            <button type="submit" class="button button-secondary">Simpan syarat</button>
                        </form>
                    </details>

                    <details class="referral-send" @if ($bjErrors->hasAny(['recommendation', 'issue_type', 'perancang_note'])) open @endif>
                        <summary>Penilaian Perancang</summary>
                        <form method="POST" action="{{ route('perancang.borang-j.assess', $application) }}" class="application-form">
                            @csrf
                            <div class="inline-fields">
                                <label class="field"><span>Syor</span>
                                    <select name="recommendation" required>
                                        @foreach (\App\Services\Perancang\BorangJ\FollowupService::RECOMMENDATION_LABELS as $key => $label)<option value="{{ $key }}" @selected(old('recommendation', $bjFollowup->recommendation) === $key)>{{ $label }}</option>@endforeach
                                    </select>
                                </label>
                                <label class="field"><span>Kategori isu</span>
                                    <select name="issue_type">
                                        <option value="">Tiada</option>
                                        @foreach ($bjIssueTypes as $key => $type)<option value="{{ $key }}" title="{{ $type['guidance'] }}" @selected(old('issue_type', $bjFollowup->issue_type) === $key)>{{ $key }} · {{ \Illuminate\Support\Str::limit($type['label'], 90) }}</option>@endforeach
                                    </select>
                                </label>
                            </div>
                            <label class="field"><span>Catatan Perancang</span><textarea name="perancang_note" rows="3" maxlength="10000">{{ old('perancang_note', $bjFollowup->perancang_note) }}</textarea></label>
                            <p class="helper-text">Panduan tindakan bagi kategori isu dipaparkan selepas penilaian disimpan.</p>
                            <button type="submit" class="button button-secondary">Simpan penilaian</button>
                        </form>
                    </details>

                    <details class="referral-send" @if ($bjErrors->hasAny(['decision', 'decided_on', 'meeting_number', 'new_deadline_on', 'note'])) open @endif>
                        <summary>Rekod keputusan Jawatankuasa OSC</summary>
                        <form method="POST" action="{{ route('perancang.borang-j.decide', $application) }}" class="application-form">
                            @csrf
                            <div class="inline-fields">
                                <label class="field"><span>Keputusan</span>
                                    <select name="decision" required>
                                        @foreach (\App\Services\Perancang\BorangJ\FollowupService::DECISION_LABELS as $key => $label)<option value="{{ $key }}" @selected(old('decision') === $key)>{{ $label }}</option>@endforeach
                                    </select>
                                </label>
                                <label class="field"><span>Tarikh keputusan</span><input type="date" name="decided_on" value="{{ old('decided_on') }}" max="{{ $bjToday->toDateString() }}" required></label>
                                <label class="field"><span>Bil. mesyuarat</span><input name="meeting_number" value="{{ old('meeting_number') }}" maxlength="60" placeholder="Contoh: 23/2026"></label>
                                <label class="field"><span>Tarikh akhir baharu (tambah masa)</span><input type="date" name="new_deadline_on" value="{{ old('new_deadline_on') }}"></label>
                            </div>
                            <label class="field"><span>Catatan</span><textarea name="note" rows="2" maxlength="10000">{{ old('note') }}</textarea></label>
                            <p class="helper-text">Lulus, tolak dan tarik balik menutup tindakan susulan dan mengemas kini status permohonan. Tambah masa memerlukan tarikh akhir baharu. Tangguh, Rujuk SPC dan Rujuk JPN menangguhkan syor tarik balik sehingga mesyuarat JK OSC pertama selepas tarikh keputusan, walaupun mesyuarat itu belum dijadualkan.</p>
                            <button type="submit" class="button button-primary">Rekod keputusan</button>
                        </form>
                    </details>

                    <details class="referral-send" @if ($bjErrors->hasAny(['letter_on', 'letter_reference'])) open @endif>
                        <summary>Rekod tarik balik oleh pemaju</summary>
                        <form method="POST" action="{{ route('perancang.borang-j.withdraw', $application) }}" class="application-form inline-fields">
                            @csrf
                            <label class="field"><span>Tarikh surat pemaju</span><input type="date" name="letter_on" value="{{ old('letter_on') }}" max="{{ $bjToday->toDateString() }}" required></label>
                            <label class="field"><span>Rujukan surat pemaju</span><input name="letter_reference" value="{{ old('letter_reference') }}" maxlength="160" required></label>
                            <button type="submit" class="button button-danger">Rekod tarik balik</button>
                        </form>
                    </details>
                </div>
            @endif
        @endif

        @if ($bjCanStart)
            <details class="referral-send" @if ($bjErrors->hasAny(['source_meeting_on', 'source_meeting_number', 'agenda_number', 'decision_text'])) open @endif>
                <summary>Mulakan tindakan susulan Borang J</summary>
                <form method="POST" action="{{ route('perancang.borang-j.start', $application) }}" class="application-form">
                    @csrf
                    <div class="inline-fields">
                        <label class="field"><span>Tarikh mesyuarat diputuskan</span><input type="date" name="source_meeting_on" value="{{ old('source_meeting_on') }}" max="{{ $bjToday->toDateString() }}" required></label>
                        <label class="field"><span>Bil. mesyuarat</span><input name="source_meeting_number" value="{{ old('source_meeting_number') }}" maxlength="60" placeholder="Contoh: 22/2026"></label>
                        <label class="field"><span>No. agenda</span><input name="agenda_number" value="{{ old('agenda_number') }}" maxlength="20"></label>
                    </div>
                    <label class="field"><span>Keputusan jawatankuasa (syarat)</span><textarea name="decision_text" rows="4" maxlength="20000" required>{{ old('decision_text') }}</textarea></label>
                    <p class="helper-text">Pemohon diberi {{ \App\Services\Perancang\BorangJ\FollowupDeadline::DAYS }} hari dari tarikh mesyuarat untuk mematuhi syarat. Keputusan NADI memulakan tindakan susulan secara automatik.</p>
                    <button type="submit" class="button button-secondary">Mulakan tindakan susulan</button>
                </form>
            </details>
        @endif
        @if ($bjLegacy->isNotEmpty())
            <div class="subsection-block">
                <h3>Sejarah PRC-008</h3>
                <p class="helper-text">Tindakan susulan "Lulus dengan pindaan" sebelum Borang J. Untuk rujukan sahaja.</p>
                @foreach ($bjLegacy as $legacy)
                    <dl class="detail-grid">
                        <div><dt>Status</dt><dd>{{ \App\Services\Perancang\PkmAmendmentFollowupService::STATES[$legacy->state] ?? $legacy->state }}</dd></div>
                        <div><dt>Diputuskan</dt><dd>{{ \Illuminate\Support\Carbon::parse($legacy->decided_on)->format('d/m/Y') }}{{ $legacy->meeting_number ? ' · Bil. '.$legacy->meeting_number : '' }}</dd></div>
                        <div class="detail-span-2"><dt>Pindaan yang diperlukan</dt><dd class="referral-comments">{{ $legacy->amendments }}</dd></div>
                        <div><dt>Ditutup</dt><dd>{{ $legacy->closed_at ? \Illuminate\Support\Carbon::parse($legacy->closed_at)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') : '—' }}</dd></div>
                    </dl>
                    @if ($legacy->rounds->isNotEmpty())
                        <div class="table-wrap">
                            <table class="data-table">
                                <thead><tr><th>Pusingan</th><th>Mesyuarat OSC</th><th>Tarikh</th><th></th></tr></thead>
                                <tbody>
                                    @foreach ($legacy->rounds as $round)
                                        <tr>
                                            <td>{{ $round->round }}</td>
                                            <td>{{ $round->meeting_number ?: '—' }}</td>
                                            <td>{{ $round->scheduled_at ? \Illuminate\Support\Carbon::parse($round->scheduled_at)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') : '—' }}</td>
                                            <td>{{ $round->is_final ? 'Mesyuarat akhir' : '' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @endforeach
            </div>
        @endif
    </section>
@endif
