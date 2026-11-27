@php
    $oscDecisions = $oscDecisions ?? collect();
    $minuteDoc = $minuteDoc ?? null;
    $siblingApplications = isset($application) && $application->relationLoaded('developmentCase') && $application->developmentCase
        ? $application->developmentCase->applications->where('id', '!=', $application->id)->values()
        : collect();
    $decisionBadgeMap = [
        'LULUS' => ['compliant', 'Lulus'],
        'LULUS_BERSYARAT' => ['compliant', 'Lulus Bersyarat'],
        'TOLAK' => ['critical', 'Ditolak'],
        'TANGGUH' => ['attention', 'Ditangguhkan'],
        'BATAL' => ['pending', 'Batal'],
        'TARIK_BALIK' => ['pending', 'Ditarik Balik'],
        'MAKLUMAN' => ['information', 'Makluman'],
    ];
@endphp

@if ($oscDecisions->isNotEmpty() || $siblingApplications->isNotEmpty())
<section class="content-card detail-card" id="rekod-jkosc">
    <div class="card-heading">
        <div>
            <span class="eyebrow">Rekod Jawatankuasa Pusat Setempat</span>
            <h2>Keputusan Mesyuarat JKOSC &amp; Rujukan Bersepadu</h2>
        </div>
        @if ($minuteDoc && isset($downloadRoute))
            <a class="button button-secondary button-small" href="{{ route($downloadRoute, [$application, $minuteDoc]) }}">
                <x-icon name="download" /> Muat turun minit ({{ strtoupper(pathinfo($minuteDoc->original_name, PATHINFO_EXTENSION) ?: 'PDF') }})
            </a>
        @endif
    </div>

    @if ($oscDecisions->isNotEmpty())
        <p class="muted">Butiran keputusan rasmi yang diekstrak daripada Minit Mesyuarat Jawatankuasa Pusat Setempat (JKOSC) MBSP. Rekod sejarah dikekalkan tanpa mengubah kelulusan asal.</p>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Mesyuarat JKOSC</th>
                        <th>Tarikh</th>
                        <th>No. Fail Jabatan</th>
                        <th>No. Rujukan OSC</th>
                        <th>Keputusan</th>
                        <th>Catatan / Syarat</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($oscDecisions as $dec)
                        @php
                            $badge = $decisionBadgeMap[$dec->decision_code] ?? ['information', $dec->decision_code];
                            $tone = $badge[0];
                            $label = $badge[1];
                        @endphp
                        <tr>
                            <td><strong>Bil. {{ $dec->meeting_number }}</strong>@if ($dec->paper_code)<br><small>{{ $dec->paper_code }}</small>@endif</td>
                            <td>{{ $dec->decision_date ? \Illuminate\Support\Carbon::parse($dec->decision_date)->format('d/m/Y') : '—' }}</td>
                            <td>{{ $dec->department_file_ref ?: '—' }}</td>
                            <td>{{ $dec->osc_file_ref ?: '—' }}</td>
                            <td><span class="status-badge status-{{ $tone }}">{{ $label }}</span></td>
                            <td>{{ \Illuminate\Support\Str::limit($dec->conditions_text ?: ($dec->decision_text ?: '—'), 220) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($siblingApplications->isNotEmpty())
        <details open>
            <summary>Permohonan berkaitan dalam Kes Pembangunan {{ $application->developmentCase->reference }} ({{ $siblingApplications->count() }})</summary>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Rujukan iNDECS</th>
                            <th>Jenis</th>
                            <th>Jabatan</th>
                            <th>Tajuk Cadangan</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($siblingApplications as $sib)
                            @php
                                $canOpenSib = auth()->check() && auth()->user()->canAccessApplication($sib);
                                $sibRoute = match (true) {
                                    $sib->application_type_id === 'PKM' => 'perancang.show',
                                    in_array($sib->application_type_id, ['PB', 'PBK', 'PBS', 'PMT', 'TEL'], true) => 'bangunan.show',
                                    in_array($sib->application_type_id, ['PKT', 'PKP', 'LJUP'], true) => 'kejuruteraan.show',
                                    $sib->application_type_id === 'PL' => 'landskap.show',
                                    default => null,
                                };
                            @endphp
                            <tr>
                                <td>
                                    @if ($canOpenSib && $sibRoute)
                                        <x-application-reference :application="$sib" :url="route($sibRoute, $sib)" />
                                    @else
                                        <x-application-reference :application="$sib" />
                                    @endif
                                    @if ($sib->external_reference)<br><small>{{ $sib->external_reference }}</small>@endif
                                </td>
                                <td>{{ $sib->application_type_id }}</td>
                                <td>{{ $sib->responsible_department_id }}</td>
                                <td>{{ \Illuminate\Support\Str::limit($sib->title, 120) }}</td>
                                <td><span class="status-badge status-{{ $sib->current_status->value }}">{{ $sib->current_status->label() }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</section>
@endif
