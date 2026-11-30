@extends('layouts.app')
@section('title', $application->fileReferenceLabel().' · '.$application->application_reference)
@section('content')
@php
    $oscDecisions = $oscDecisions ?? collect();
    $jklliNearby = $jklliNearby ?? collect();
    $audit = $audit ?? collect();
    $minuteDoc = $minuteDoc ?? null;
    $hasCaseSiblings = $application->relationLoaded('developmentCase') && $application->developmentCase && $application->developmentCase->applications->where('id', '!=', $application->id)->isNotEmpty();
    $partyLabels = [
        'applicant' => 'Pemohon',
        'developer' => 'Pemaju',
        'owner' => 'Pemilik tanah',
        'consultant' => 'Perunding',
    ];
@endphp
<div class="record-heading">
    <div>
        <a href="{{ route('kejuruteraan.index') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke senarai</a>
        <div class="record-reference-row">
            <span class="record-type">{{ $application->application_type_id }}</span>
            <x-application-reference :application="$application" heading />
            <span class="status-badge status-{{ $application->current_status->value }}">{{ $application->current_status->label() }}</span>
        </div>
        <h1>{{ $application->title }}</h1>
        <p>{{ $application->description ?: 'Tiada keterangan tambahan direkodkan.' }}</p>
    </div>
    @include('partials.osc-propose-button')
</div>

@include('partials.record-navigation', ['recordNavigation' => array_filter([
    'Ringkasan' => '#ringkasan',
    'Borang Jabatan' => '#borang-jabatan',
    'Keputusan JKOSC' => ($oscDecisions->isNotEmpty() || $hasCaseSiblings) ? '#rekod-jkosc' : null,
    'Lalu Lintas (JKLLI)' => $jklliNearby->isNotEmpty() ? '#konteks-jklli' : null,
    'Pemohon & Perunding' => '#pihak',
    'Tapak & Lot' => '#tapak',
    'Garis Masa' => '#garis-masa',
    'Sejarah Audit' => '#audit',
])])

<section class="workflow-banner">
    <div class="workflow-current">
        <div>
            <small>Peringkat semasa</small>
            <strong>{{ $application->current_stage->label() }}</strong>
        </div>
    </div>
    <div class="workflow-meta">
        <span>Versi rekod</span>
        <strong>{{ $application->row_version }}</strong>
    </div>
</section>

<div class="record-layout">
    <div class="record-main">
        @include('partials.file-dossier-siblings')
@include('partials.application-site-siblings')
@include('referrals.partials.record-panel', ['application' => $application])
<section class="content-card detail-card" id="ringkasan">
            <div class="card-heading"><h2>Ringkasan permohonan</h2></div>
            <dl class="detail-grid">
                <div><dt>Jenis permohonan</dt><dd>{{ $application->applicationType->name }} ({{ $application->application_type_id }})</dd></div>
                <div><dt>Rujukan OSC / Luar</dt><dd>{{ $application->external_reference ?: 'Tidak berkenaan' }}</dd></div>
                <div><dt>Tarikh penerimaan</dt><dd>{{ $application->submission_date->format('d/m/Y') }}</dd></div>
                <div><dt>Keutamaan</dt><dd>{{ ['normal' => 'Normal', 'high' => 'Tinggi', 'urgent' => 'Segera'][$application->priority] ?? $application->priority }}</dd></div>
                @if ($application->developmentCase)
                    <div class="detail-span-2"><dt>Kes Pembangunan Bersepadu</dt><dd><strong>{{ $application->developmentCase->reference }}</strong> — {{ $application->developmentCase->title }}</dd></div>
                @endif
            </dl>
        </section>

        <section class="content-card detail-card" id="borang-jabatan">
            <div class="card-heading"><h2>Borang Jabatan Kejuruteraan</h2></div>
            @if ($application->application_type_id === 'PKT')
                <dl class="detail-grid">
                    <div><dt>Aras sedia ada (m)</dt><dd>{{ $application->earthworks?->existing_level ?? '—' }}</dd></div>
                    <div><dt>Aras platform (m)</dt><dd>{{ $application->earthworks?->platform_level ?? '—' }}</dd></div>
                    <div><dt>Isipadu korekan (m³)</dt><dd>{{ $application->earthworks?->cut_volume ?? '—' }}</dd></div>
                    <div><dt>Isipadu tambakan (m³)</dt><dd>{{ $application->earthworks?->fill_volume ?? '—' }}</dd></div>
                    <div><dt>Kecerunan</dt><dd>{{ $application->earthworks?->slope_gradient ?? '—' }}</dd></div>
                    <div><dt>Struktur penahan</dt><dd>{{ $application->earthworks?->retaining_structures ?: '—' }}</dd></div>
                    <div class="detail-span-2"><dt>Kawalan hakisan dan kelodak (ESCP)</dt><dd>{{ $application->earthworks?->erosion_sediment_control ?: '—' }}</dd></div>
                    <div class="detail-span-2"><dt>Catatan teknikal</dt><dd>{!! nl2br(e($notes ?: '—')) !!}</dd></div>
                </dl>
            @else
                <dl class="detail-grid">
                    <div><dt>Kawasan tadahan (ha)</dt><dd>{{ $application->drainage?->catchment_area ?? '—' }}</dd></div>
                    <div><dt>Kadar aliran reka bentuk (m³/s)</dt><dd>{{ $application->drainage?->design_flow_rate ?? '—' }}</dd></div>
                    <div><dt>Lebar parit (m)</dt><dd>{{ $application->drainage?->drain_width ?? '—' }}</dd></div>
                    <div><dt>Kedalaman parit (m)</dt><dd>{{ $application->drainage?->drain_depth ?? '—' }}</dd></div>
                    <div><dt>Rizab parit (m)</dt><dd>{{ $application->drainage?->drain_reserve ?? '—' }}</dd></div>
                    <div><dt>Isipadu takungan (m³)</dt><dd>{{ $application->drainage?->detention_volume ?? '—' }}</dd></div>
                    <div class="detail-span-2"><dt>Titik lepasan / akses jalan</dt><dd>{{ $application->drainage?->outfall_location ?: '—' }}</dd></div>
                    <div class="detail-span-2"><dt>Catatan teknikal</dt><dd>{!! nl2br(e($notes ?: '—')) !!}</dd></div>
                </dl>
            @endif
        </section>

        @include('partials.osc-minute-record', ['downloadRoute' => 'kejuruteraan.documents.show'])

        @if ($jklliNearby->isNotEmpty())
            <section class="content-card detail-card" id="konteks-jklli">
                <div class="card-heading">
                    <div>
                        <span class="eyebrow">Rujukan Kejiranan &amp; Koridor Jalan</span>
                        <h2>Keputusan JK Lalu Lintas dan Infrastruktur (JKLLI) berkaitan</h2>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Kertas / Mesyuarat</th>
                                <th>Kategori &amp; Jalan</th>
                                <th>Tajuk &amp; Keputusan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($jklliNearby as $jklli)
                                <tr>
                                    <td>
                                        <strong>{{ $jklli->paper_number ?: ($jklli->meeting_number ? 'Bil. '.$jklli->meeting_number : 'JKLLI') }}</strong>
                                        @if ($jklli->decision_date)
                                            <small class="block muted">{{ \Illuminate\Support\Carbon::parse($jklli->decision_date)->format('d/m/Y') }}</small>
                                        @endif
                                        @if ($jklli->distance_m !== null)
                                            <small class="block muted">~{{ number_format((float) $jklli->distance_m, 0) }} m dari tapak</small>
                                        @endif
                                    </td>
                                    <td>
                                        <strong>{{ \App\Services\Osc\OscPhase4JklliService::CATEGORY_LABELS[$jklli->category] ?? $jklli->category }}</strong>
                                        @if ($jklli->road_name)
                                            <small class="block muted">{{ $jklli->road_name }}{{ $jklli->taman_or_precinct ? ' · '.$jklli->taman_or_precinct : '' }}</small>
                                        @endif
                                    </td>
                                    <td>
                                        <strong>{{ $jklli->decision_code }}</strong> — {{ \Illuminate\Support\Str::limit($jklli->title, 220) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if (isset($agencyDocs) && $agencyDocs->isNotEmpty())
            <section class="content-card detail-card" id="ulasan-agensi">
                <div class="card-heading">
                    <div>
                        <span class="eyebrow">Edaran Teknikal Luaran</span>
                        <h2>Surat Ulasan Agensi Teknikal ({{ $agencyDocs->count() }})</h2>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Fail &amp; Agensi</th>
                                <th>Catatan Pengesahan</th>
                                <th>Tindakan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($agencyDocs as $agDoc)
                                <tr>
                                    <td><strong>{{ $agDoc->original_name }}</strong></td>
                                    <td>{{ $agDoc->verification_remarks }}</td>
                                    <td>
                                        <a class="button button-secondary" href="{{ route('kejuruteraan.documents.show', [$application->id, $agDoc->id]) }}">Muat turun PDF</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <section class="content-card detail-card" id="pihak">
            <div class="card-heading"><h2>Pemohon &amp; Perunding</h2></div>
            <div class="party-list">
                @forelse ($application->applicationParties as $party)
                    <article>
                        <div>
                            <small>{{ $partyLabels[$party->role] ?? $party->role }}</small>
                            <strong>{{ $party->submitted_snapshot['name'] ?? '—' }}</strong>
                            <span>{{ $party->submitted_snapshot['registration_number'] ?? '' }}</span>
                            <span>{{ $party->submitted_snapshot['email'] ?? '' }}</span>
                            <span>{{ $party->submitted_snapshot['phone'] ?? '' }}</span>
                            <span>{{ $party->submitted_snapshot['address'] ?? '' }}</span>
                        </div>
                    </article>
                @empty
                    <p class="muted">Tiada maklumat pihak direkodkan.</p>
                @endforelse
            </div>
        </section>

        @include('partials.application-electoral-areas')

        <section class="content-card detail-card" id="tapak">
            <div class="card-heading"><h2>Tapak &amp; Lot</h2></div>
            @foreach ($application->sites as $site)
                <p><strong>{{ $site->development_address }}</strong></p>
                <p>{{ $site->mukim }} · {{ $site->district }}@if ($site->site_area) · {{ number_format((float) $site->site_area, 4) }} {{ $site->site_area_unit }}@endif</p>
            @endforeach
            <div class="lot-chips">
                @foreach ($application->lots as $lot)
                    <div class="lot-chip">
                        <span>No. lot</span>
                        <strong>{{ $lot->lot_number }}</strong>
                        <small>{{ $lot->mukim }}@if ($lot->land_area) · {{ number_format((float) $lot->land_area, 2) }} {{ $lot->land_area_unit }}@endif</small>
                    </div>
                @endforeach
            </div>
            <div class="form-divider"></div>
            @include('partials.gis-boundary-field', ['application' => $application])
        </section>

        <section class="content-card detail-card" id="audit">
            <div class="card-heading"><h2>Sejarah Audit</h2></div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Masa</th><th>Tindakan</th><th>Pelaku</th></tr></thead>
                    <tbody>
                        @foreach ($audit as $entry)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($entry->created_at)->format('d/m/Y H:i') }}</td>
                                <td>{{ $entry->event }}</td>
                                <td>{{ $entry->actor_name ?? 'Sistem / Arkib JKOSC' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <aside class="record-side">
        <section class="side-card">
            <h2>Tindakan pegawai</h2>
            @if (app(\App\Services\Tasks\OfficerTaskAccess::class)->canAssign(auth()->user(), $application))
                <a class="button button-secondary" href="{{ route('tasks.create', ['application' => $application->id]) }}">Cipta tugasan</a>
            @else
                <p>Tiada tindakan peralihan tersedia pada peringkat ini untuk peranan anda.</p>
            @endif
        </section>

        <section class="side-card" id="garis-masa">
            <h2>Garis Masa</h2>
            <ol class="timeline">
                @foreach ($application->stageHistory as $history)
                    <li>
                        <span class="timeline-marker"></span>
                        <div>
                            <strong>{{ $history->new_stage->label() }}</strong>
                            <span>{{ $history->new_status->label() }}</span>
                            <span>{{ $history->actor?->name }}</span>
                            <time datetime="{{ $history->created_at->toIso8601String() }}">{{ $history->created_at->format('d/m/Y H:i') }}</time>
                            <span>{{ $history->remarks }}</span>
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>
    </aside>
</div>
@endsection
