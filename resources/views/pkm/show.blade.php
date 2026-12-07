@extends('layouts.app')

@section('title', $application->fileReferenceLabel().' · '.$application->application_reference)

@section('content')
    <div class="record-heading">
        <div>
            <a href="{{ route('perancang.index') }}" class="back-link"><x-icon name="arrow-left" /> Kembali ke senarai</a>
            <div class="record-reference-row">
                <span class="record-type">PKM</span>
                <x-application-reference :application="$application" heading />
                <span class="status-badge status-{{ $application->current_status->value }}">{{ $application->current_status->label() }}</span>
            </div>
            <h1>{{ $application->title }}</h1>
            <p>{{ $application->description ?: 'Tiada keterangan tambahan direkodkan.' }}</p>
        </div>
        @include('partials.osc-propose-button')
        @if ($application->current_stage === \App\Enums\ApplicationStage::Registration && $application->current_status === \App\Enums\ApplicationStatus::Submitted)
            <form method="POST" action="{{ route('perancang.start-review', $application) }}" data-confirm="Mulakan semakan kelengkapan untuk permohonan ini?">
                @csrf
                <button type="submit" class="button button-primary button-large">Mulakan semakan <span><x-icon name="arrow-right" /></span></button>
            </form>
        @elseif ($application->current_status === \App\Enums\ApplicationStatus::ReturnedForAmendment)
            <form method="POST" action="{{ route('perancang.resubmit', $application) }}" data-confirm="Buka kitaran semakan baharu untuk pindaan ini?">
                @csrf
                <button type="submit" class="button button-primary button-large">Hantar semula pindaan <span><x-icon name="arrow-right" /></span></button>
            </form>
        @endif
    </div>

    @php
        $canManageConditions = auth()->user()->canPerformPkm('perancang.pkm.review');
    @endphp
    @include('partials.record-navigation', ['recordNavigation' => array_filter([
        'Ringkasan' => '#ringkasan',
        'Fi Pelan' => '#fi-pelan',
        'Borang Jabatan' => '#borang-jabatan',
        'Perihal Tanah' => ($application->pkm->land_category || $application->pkm->structure_plan_zoning || $application->pkm->road_access || $application->pkm->developer_company_name) ? '#perihal-tanah' : null,
        'Ulasan Teknikal' => ($application->pkm->technicalReviews->isNotEmpty() || $application->pkm->neighbourNotices->isNotEmpty() || $application->pkm->issues->isNotEmpty()) ? '#ulasan-teknikal' : null,
        'Perakuan & Syarat' => ($application->pkm->conditions->isNotEmpty() || $application->pkm->director_opinion || $canManageConditions) ? '#perakuan-syarat' : null,
        'Keputusan' => '#keputusan',
        'Dokumen' => ($activeReview || $application->currentDocuments->isNotEmpty()) ? '#dokumen' : null,
        'Pemohon & Perunding' => '#pihak',
        'Tapak & Lot' => '#tapak',
        'Garis Masa' => '#garis-masa',
    ])])
    <section class="workflow-banner">
        <div class="workflow-current">
            <span class="workflow-symbol"><x-icon name="circle-dot" /></span>
            <div>
                <small>Peringkat semasa</small>
                <strong>{{ $application->current_stage->label() }}</strong>
            </div>
        </div>
        <div class="workflow-line"><span></span></div>
        <div class="workflow-next">
            <small>Tindakan seterusnya</small>
            <strong>
                @if ($application->current_stage === \App\Enums\ApplicationStage::Registration)
                    Semakan kelengkapan
                @elseif ($application->current_stage === \App\Enums\ApplicationStage::CompletenessCheck)
                    Lengkapkan senarai semak
                @else
                    Mengikut konfigurasi aliran kerja
                @endif
            </strong>
        </div>
        <div class="workflow-meta">
            <span>{{ $application->due_date ? 'Tarikh tindakan' : 'Versi rekod' }}</span>
            <strong>{{ $application->due_date?->format('d/m') ?? $application->row_version }}</strong>
        </div>
    </section>

    <div class="record-layout">
        <div class="record-main">
            @include('partials.file-dossier-siblings')
@include('partials.application-site-siblings')
@include('referrals.partials.record-panel', ['application' => $application])
@include('pkm.partials.osc-decisions')
@include('perancang.amendment.section')
@include('perancang.km.partials.pkm-section')
<section class="content-card detail-card" id="ringkasan">
                <div class="card-heading">
                    <div>
                        <span class="eyebrow">Ringkasan</span>
                        <h2>Maklumat permohonan</h2>
                    </div>
                </div>
                <dl class="detail-grid">
                    <div><dt>Rujukan iNDECS</dt><dd>{{ $application->application_reference }}</dd></div>
                    @if ($application->current_stage === \App\Enums\ApplicationStage::PreConsultation)
                        <div class="detail-span-2"><dt>Pengaktifan OSC</dt><dd>Pra-rundingan: menunggu Unit OSC mengaktifkan permohonan. Nombor fail, PIC dan pemasa ditetapkan semasa pengaktifan.</dd></div>
                    @elseif ($application->activated_at)
                        @php $progress = app(\App\Services\Perancang\PkmTimerService::class)->progress($application); @endphp
                        <div><dt>Diaktifkan OSC</dt><dd>{{ $application->activated_at->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }} · <a href="{{ route('osc.applications.docket', $application) }}" target="_blank">Cetak docket</a></dd></div>
                        <div><dt>Tarikh sasaran</dt><dd>{{ $application->due_date?->format('d/m/Y') ?? '—' }}@if ($progress) <small class="{{ $progress['overdue'] ? 'timer-overdue' : 'muted' }}">· {{ $progress['overdue'] ? 'lewat' : $progress['left'].' hari bekerja lagi' }}</small>@endif</dd></div>
                    @endif
                    <div><dt>Rujukan OSC</dt><dd>{{ $application->external_reference ?: '—' }}</dd></div>
                    <div><dt>Tarikh penerimaan</dt><dd>{{ $application->submission_date->format('d/m/Y') }}</dd></div>
                    <div><dt>Keutamaan</dt><dd class="capitalize">{{ $application->priority }}</dd></div>
                    <div><dt>Kategori KM</dt><dd>{{ $application->pkm->permission_category }}</dd></div>
                    <div><dt>Jenis KM</dt><dd>{{ $application->pkm->permission_type }}</dd></div>
                    @if ($application->pkm->additional_applications)
                        <div class="detail-span-2"><dt>Tambahan permohonan</dt><dd class="lot-chips addon-tags">@foreach ($application->pkm->additional_applications as $code)<span class="phase-tag">{{ \App\Services\Perancang\PkmDetailFields::ADDITIONAL_APPLICATIONS[$code] ?? $code }}</span>@endforeach</dd></div>
                    @endif
                    @if ($application->pkm->related_km_reference || $application->pkm->related_km_status)
                        <div><dt>KM berkaitan / asal</dt><dd>{{ $application->pkm->related_km_reference ?: '—' }}</dd></div>
                        <div><dt>Status KM berkaitan</dt><dd>{{ $application->pkm->related_km_status ?: '—' }}</dd></div>
                    @endif
                    @if ($application->pkm->permission_category === \App\Services\Perancang\PkmDetailFields::PENYERAHAN_CATEGORY)
                        <div><dt>Penyerahan hak: penyerah</dt><dd>{{ $application->pkm->assignor_name ?: '—' }}</dd></div>
                        <div><dt>Penyerahan hak: penerima</dt><dd>{{ $application->pkm->assignee_name ?: '—' }}</dd></div>
                    @endif
                    @if ($application->pkm->amendment_scope)
                        <div class="detail-span-2"><dt>Skop pindaan</dt><dd>{{ $application->pkm->amendment_scope->label() }}</dd></div>
                    @endif
                    <div><dt>Guna tanah sedia ada</dt><dd>{{ $application->pkm->existing_land_use }}</dd></div>
                    <div><dt>Guna tanah dicadangkan</dt><dd>{{ $application->pkm->proposed_land_use }}</dd></div>
                    @if ($application->pkm->legacy_mjkp_id)
                        <div><dt>ID MJKP</dt><dd>#{{ $application->pkm->legacy_mjkp_id }}</dd></div>
                        <div><dt>No. Fail / Kertas</dt><dd>{{ $application->pkm->legacy_no_fail ?: ($application->pkm->legacy_fail_m ?: '—') }}</dd></div>
                        @if ($application->pkm->legacy_keluasan)
                            <div><dt>Keluasan direkodkan</dt><dd>{{ $application->pkm->legacy_keluasan }}</dd></div>
                        @endif
                    @endif
                    @if ($application->pkm->brief_form_code || $application->pkm->meeting_paper_ref || $application->pkm->layout_plan_ref)
                        <div><dt>Borang Brif</dt><dd>{{ $application->pkm->brief_form_code ?: '—' }}{{ $application->pkm->is_appeal ? ' (Rayuan)' : '' }}</dd></div>
                        <div><dt>Kertas Mesyuarat Bil.</dt><dd>{{ $application->pkm->meeting_paper_ref ?: '—' }}</dd></div>
                        <div><dt>Pelan Susun Atur Bil.</dt><dd>{{ $application->pkm->layout_plan_ref ?: '—' }}</dd></div>
                        <div><dt>Mesyuarat Jawatankuasa</dt><dd>{{ $application->pkm->meeting_number ? 'Ke-'.$application->pkm->meeting_number : '—' }}{{ $application->pkm->meeting_date ? ' ('.$application->pkm->meeting_date->format('d/m/Y').')' : '' }}</dd></div>
                    @endif
                    @if ($application->pkm->initial_submitted_at || $application->pkm->resubmitted_at)
                        <div><dt>Tarikh dikemukakan</dt><dd>{{ $application->pkm->initial_submitted_at?->format('d/m/Y') ?? '—' }}</dd></div>
                        <div><dt>Tarikh dikemukakan semula</dt><dd>{{ $application->pkm->resubmitted_at?->format('d/m/Y') ?? '—' }}</dd></div>
                    @endif
                    @if ($application->pkm->plan_fee_amount !== null || $application->pkm->plan_fee_paid_at)
                        <div><dt>Bayaran pelan</dt><dd>{{ $application->pkm->plan_fee_amount !== null ? 'RM '.number_format((float) $application->pkm->plan_fee_amount, 2) : '—' }}{{ $application->pkm->plan_fee_paid_at ? ' ('.$application->pkm->plan_fee_paid_at->format('d/m/Y').')' : '' }}</dd></div>
                    @endif
                    @if ($application->pkm->gdv_amount !== null)
                        <div><dt>Anggaran GDV</dt><dd>RM {{ number_format((float) $application->pkm->gdv_amount, 2) }}</dd></div>
                    @endif
                </dl>
                @php
                    $missingDetails = app(\App\Services\Perancang\PkmDetailFields::class)->missingGroups($application->pkm);
                    $canEditDetails = auth()->user()->canPerformPkm('perancang.pkm.register');
                @endphp
                @if ($missingDetails !== [] || $canEditDetails)
                    <div class="note-panel detail-missing">
                        @if ($missingDetails !== [])
                            <span>Butiran belum diisi</span>
                            <p>{{ implode(' · ', $missingDetails) }}</p>
                        @endif
                        @if ($canEditDetails)
                            <a class="button button-small button-secondary" href="{{ route('perancang.details.edit', $application) }}"><x-icon name="pencil" /> Kemaskini butiran</a>
                        @endif
                    </div>
                @endif
            </section>

            @include('perancang.fee.section')

            @if ($activeReview)
                <section class="content-card detail-card completeness-card" id="dokumen">
                    <div class="card-heading completeness-heading">
                        <div>
                            <span class="eyebrow">Kitaran {{ $activeReview->cycle_number }}</span>
                            <h2>Dokumen & semakan kelengkapan</h2>
                            <p>{{ $activeReview->items->where('status', \App\Enums\CompletenessItemStatus::Complete)->count() }} daripada {{ $activeReview->items->count() }} item telah disahkan.</p>
                        </div>
                        <span class="review-status review-status-{{ $activeReview->status->value }}">{{ $activeReview->status->label() }}</span>
                    </div>

                    <div class="completeness-list">
                        @foreach ($activeReview->items as $item)
                            @php($document = $currentDocuments->get($item->document_type_id))
                            <article class="completeness-item item-status-{{ $item->status->value }}">
                                <div class="item-status-symbol">
                                    @if ($item->status === \App\Enums\CompletenessItemStatus::Complete) <x-icon name="check" />
                                    @elseif ($item->status === \App\Enums\CompletenessItemStatus::Missing) !
                                    @else {{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}
                                    @endif
                                </div>
                                <div class="item-body">
                                    <div class="item-title-row">
                                        <div>
                                            <strong>{{ $item->requirement_name }}</strong>
                                            <span class="requirement-tag {{ $item->is_required ? 'required' : '' }}">{{ $item->is_required ? 'Wajib' : 'Pilihan' }}</span>
                                        </div>
                                        <span class="item-status-label">{{ $item->status->label() }}</span>
                                    </div>

                                    @if ($document)
                                        <div class="document-current">
                                            <div>
                                                <strong>{{ $document->original_name }}</strong>
                                                <small>Versi {{ $document->revision_number }} · {{ number_format($document->size_bytes / 1024, 0) }} KB · {{ $document->verification_status->label() }}</small>
                                            </div>
                                            <a href="{{ route('perancang.documents.download', [$application, $document]) }}" class="button button-secondary button-small">Muat turun</a>
                                        </div>
                                    @else
                                        <p class="document-empty">Belum ada dokumen dimuat naik.</p>
                                    @endif

                                    @if (in_array($application->current_status, [\App\Enums\ApplicationStatus::InReview, \App\Enums\ApplicationStatus::ReturnedForAmendment], true))
                                        <form method="POST" enctype="multipart/form-data" action="{{ route('perancang.documents.store', [$application, $item->documentType]) }}" class="document-upload-form">
                                            @csrf
                                            <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png" required aria-label="Pilih {{ $item->requirement_name }}">
                                            <button type="submit" class="button button-secondary button-small">{{ $document ? 'Muat naik versi baharu' : 'Muat naik' }}</button>
                                        </form>
                                    @endif

                                    @if ($application->current_status === \App\Enums\ApplicationStatus::InReview)
                                        <form method="POST" action="{{ route('perancang.completeness.items.update', [$application, $item]) }}" class="item-review-form">
                                            @csrf
                                            <select name="status" aria-label="Status semakan {{ $item->requirement_name }}">
                                                @foreach (\App\Enums\CompletenessItemStatus::cases() as $status)
                                                    @if (! ($item->is_required && $status === \App\Enums\CompletenessItemStatus::NotApplicable))
                                                        <option value="{{ $status->value }}" @selected($item->status === $status)>{{ $status->label() }}</option>
                                                    @endif
                                                @endforeach
                                            </select>
                                            <input type="text" name="remarks" value="{{ $item->remarks }}" placeholder="Catatan pegawai (jika ada)">
                                            <button type="submit" class="button button-primary button-small">Simpan semakan</button>
                                        </form>
                                    @elseif ($item->remarks)
                                        <p class="item-remarks"><strong>Catatan:</strong> {{ $item->remarks }}</p>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>

                    @if ($application->current_status === \App\Enums\ApplicationStatus::InReview)
                        <div class="review-actions">
                            <form method="POST" action="{{ route('perancang.completeness.complete', $application) }}" data-confirm="Sahkan semua dokumen lengkap dan teruskan ke penilaian fi?">
                                @csrf
                                <label class="field">
                                    <span>Catatan keputusan <small>(pilihan)</small></span>
                                    <input type="text" name="remarks" placeholder="Ringkasan semakan kelengkapan">
                                </label>
                                <button type="submit" class="button button-primary">Sahkan lengkap <span><x-icon name="arrow-right" /></span></button>
                            </form>
                            <form method="POST" action="{{ route('perancang.completeness.return', $application) }}" data-confirm="Kembalikan permohonan ini untuk pindaan?">
                                @csrf
                                <label class="field">
                                    <span>Sebab pemulangan <b>*</b></span>
                                    <input type="text" name="remarks" required placeholder="Nyatakan dokumen atau pindaan yang diperlukan">
                                </label>
                                <button type="submit" class="button button-danger">Kembali untuk pindaan</button>
                            </form>
                        </div>
                    @elseif ($activeReview->status === \App\Enums\CompletenessReviewStatus::Returned)
                        <div class="return-summary">
                            <strong>Permohonan menunggu pindaan</strong>
                            <p>{{ $activeReview->decision_remarks }}</p>
                            <small>Dikembalikan oleh {{ $activeReview->decidedBy?->name ?? 'Pegawai' }} pada {{ $activeReview->decided_at?->format('d/m/Y H:i') }}.</small>
                        </div>
                    @endif
                </section>
            @elseif ($application->currentDocuments->isNotEmpty())
                <section class="content-card detail-card completeness-card" id="dokumen">
                    <div class="card-heading completeness-heading">
                        <div>
                            <span class="eyebrow">Lampiran rekod</span>
                            <h2>Dokumen &amp; pelan berkaitan</h2>
                            <p>{{ $application->currentDocuments->count() }} lampiran PDF atau imej dipautkan kepada permohonan ini.</p>
                        </div>
                    </div>

                    <div class="completeness-list">
                        @foreach ($application->currentDocuments->sortBy('document_type_id') as $document)
                            <article class="completeness-item item-status-complete">
                                <div class="item-status-symbol"><x-icon name="check" /></div>
                                <div class="item-body">
                                    <div class="item-title-row">
                                        <div>
                                            <strong>{{ $document->documentType?->name ?? 'Lampiran' }}</strong>
                                        </div>
                                        <span class="item-status-label">{{ $document->verification_status->label() }}</span>
                                    </div>
                                    <div class="document-current">
                                        <div>
                                            <strong>{{ $document->original_name }}</strong>
                                            <small>Versi {{ $document->revision_number }} · {{ number_format(max(1, $document->size_bytes / 1024), 0) }} KB · {{ $document->mime_type }}</small>
                                        </div>
                                        <div class="action-row">
                                            <a href="{{ route('perancang.documents.download', [$application, $document, 'inline' => 1]) }}" target="_blank" rel="noopener" class="button button-ghost button-small">Lihat</a>
                                            <a href="{{ route('perancang.documents.download', [$application, $document]) }}" class="button button-secondary button-small">Muat turun</a>
                                        </div>
                                    </div>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif

            <section class="content-card detail-card" id="borang-jabatan">
                <div class="card-heading">
                    <div>
                        <span class="eyebrow">Parameter teknikal</span>
                        <h2>Butiran perancangan</h2>
                    </div>
                </div>
                <div class="planning-metrics">
                    <div><span>Kepadatan</span><strong>{{ $application->pkm->density ?? '—' }}</strong><small>{{ $application->pkm->density_proposed_text ?: 'unit / ekar' }}</small></div>
                    <div><span>Nisbah plot</span><strong>{{ $application->pkm->plot_ratio_proposed_text ?: ($application->pkm->plot_ratio ?? '—') }}</strong><small>nisbah</small></div>
                    <div><span>Bilangan unit</span><strong>{{ $application->pkm->number_of_units !== null ? number_format($application->pkm->number_of_units) : '—' }}</strong><small>unit</small></div>
                    <div><span>Bil. tingkat</span><strong>{{ $application->pkm->number_of_storeys ?? '—' }}</strong><small>tingkat</small></div>
                    <div><span>Jumlah luas lantai</span><strong>{{ $application->pkm->total_floor_area_sqft !== null ? number_format((float) $application->pkm->total_floor_area_sqft, 0) : ($application->pkm->building_height ?? '—') }}</strong><small>{{ $application->pkm->total_floor_area_sqft !== null ? 'kaki persegi (kp)' : 'meter' }}</small></div>
                </div>

                @if ($application->pkm->density_allowed_without_charge || $application->pkm->plot_ratio_allowed_without_charge || $application->pkm->open_space_required_sqm !== null || $application->pkm->car_parking_provided !== null || $application->pkm->infra_charge_density_amount !== null || $application->pkm->infra_charge_floor_area_amount !== null || $application->pkm->development_charge_amount !== null)
                    <dl class="detail-grid">
                        @if ($application->pkm->density_allowed_without_charge)
                            <div><dt>Kepadatan tanpa caj</dt><dd>{{ $application->pkm->density_allowed_without_charge }}</dd></div>
                        @endif
                        @if ($application->pkm->density_max_with_charge)
                            <div><dt>Kepadatan maksima (caj)</dt><dd>{{ $application->pkm->density_max_with_charge }}</dd></div>
                        @endif
                        @if ($application->pkm->plot_ratio_allowed_without_charge)
                            <div><dt>Nisbah plot tanpa caj</dt><dd>{{ $application->pkm->plot_ratio_allowed_without_charge }}</dd></div>
                        @endif
                        @if ($application->pkm->plot_ratio_allowed_with_charge)
                            <div><dt>Nisbah plot dengan caj</dt><dd>{{ $application->pkm->plot_ratio_allowed_with_charge }}</dd></div>
                        @endif
                        @if ($application->pkm->open_space_required_sqm !== null || $application->pkm->open_space_provided_sqm !== null)
                            <div><dt>Kawasan lapang diperlukan</dt><dd>{{ $application->pkm->open_space_required_sqm !== null ? number_format((float) $application->pkm->open_space_required_sqm, 2).' m²' : '—' }}{{ $application->pkm->open_space_percentage ? ' ('.number_format((float) $application->pkm->open_space_percentage, 1).'%)' : '' }}</dd></div>
                            <div><dt>Kawasan lapang disediakan</dt><dd>{{ $application->pkm->open_space_provided_sqm !== null && (float) $application->pkm->open_space_provided_sqm > 0 ? number_format((float) $application->pkm->open_space_provided_sqm, 2).' m²' : ($application->pkm->open_space_notes ?: 'Tidak disediakan secara fizikal') }}</dd></div>
                        @endif
                        @if ($application->pkm->car_parking_required !== null || $application->pkm->car_parking_provided !== null)
                            <div><dt>TLK kereta (perlu / sedia)</dt><dd>{{ number_format((int) $application->pkm->car_parking_required) }} / {{ number_format((int) $application->pkm->car_parking_provided) }} petak{{ $application->pkm->oku_parking_provided ? ' ('.$application->pkm->oku_parking_provided.' OKU)' : '' }}{{ $application->pkm->evcb_parking_provided ? ' ('.$application->pkm->evcb_parking_provided.' EVCB)' : '' }}</dd></div>
                        @endif
                        @if ($application->pkm->motorcycle_parking_required !== null || $application->pkm->motorcycle_parking_provided !== null)
                            <div><dt>TLK motosikal (perlu / sedia)</dt><dd>{{ number_format((int) $application->pkm->motorcycle_parking_required) }} / {{ number_format((int) $application->pkm->motorcycle_parking_provided) }} petak</dd></div>
                        @endif
                        @if ($application->pkm->infra_charge_density_amount !== null)
                            <div><dt>Caj infrastruktur (kepadatan)</dt><dd>RM {{ number_format((float) $application->pkm->infra_charge_density_amount, 2) }}</dd></div>
                        @endif
                        @if ($application->pkm->development_charge_amount !== null)
                            <div><dt>Caj pemajuan</dt><dd>RM {{ number_format((float) $application->pkm->development_charge_amount, 2) }}{{ $application->pkm->development_charge_basis ? ' ('.$application->pkm->development_charge_basis.')' : '' }}</dd></div>
                        @endif
                        @if ($application->pkm->infra_charge_floor_area_amount !== null)
                            <div><dt>Caj infrastruktur (ruang lantai setara)</dt><dd>RM {{ number_format((float) $application->pkm->infra_charge_floor_area_amount, 2) }}</dd></div>
                        @endif
                    </dl>
                @endif

                @if ($application->pkm->planning_standards)
                    <div class="note-panel">
                        <span>Piawaian / catatan awal</span>
                        <p>{{ $application->pkm->planning_standards }}</p>
                    </div>
                @endif

                @if ($application->pkm->technical_conditions)
                    <div class="note-panel">
                        <span>Keputusan / syarat / ulasan</span>
                        <p>{{ $application->pkm->technical_conditions }}</p>
                    </div>
                @endif

                <div class="subsection-block">
                    <h3>Komponen pembangunan</h3>
                    @if ($application->pkm->components->isEmpty())
                        <p class="muted">Tiada pecahan komponen direkodkan.</p>
                    @else
                        <div class="component-list">
                            @foreach ($application->pkm->components as $component)
                                <article>
                                    <span class="component-index">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                    <div>
                                        <strong>{{ $component->name }}</strong>
                                        <small>{{ collect([$component->phase, $component->category ?: 'Kategori tidak dinyatakan', $component->unit_floor_area_sqft ? number_format((float) $component->unit_floor_area_sqft, 2).' kp/unit' : null])->filter()->implode(' · ') }}</small>
                                    </div>
                                    <div><span>Unit</span><strong>{{ $component->number_of_units !== null ? number_format($component->number_of_units) : '—' }}</strong></div>
                                    <div>
                                        <span>Luas lantai</span>
                                        <strong>
                                            @if ($component->total_floor_area_sqft !== null)
                                                {{ number_format((float) $component->total_floor_area_sqft, 2) }} kp
                                            @elseif ($component->floor_area !== null)
                                                {{ number_format((float) $component->floor_area, 2) }} m²
                                            @elseif ($component->percentage !== null)
                                                {{ number_format((float) $component->percentage, 2) }}%
                                            @else
                                                —
                                            @endif
                                        </strong>
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    @endif
                </div>

                @if ($application->pkm->facilities->isNotEmpty())
                    <div class="subsection-block">
                        <h3>Kemudahan awam &amp; tempat letak kenderaan</h3>
                        <div class="component-list">
                            @foreach ($application->pkm->facilities as $facility)
                                <article>
                                    <span class="component-index">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                    <div>
                                        <strong>{{ $facility->name }}</strong>
                                        <small>{{ collect([$facility->phase, str($facility->facility_type)->replace('_', ' ')->title()])->filter()->implode(' · ') }}</small>
                                    </div>
                                    <div>
                                        <span>Bil. unit / petak</span>
                                        <strong>
                                            @if ($facility->units_required !== null && $facility->units_provided !== null)
                                                {{ number_format($facility->units_provided) }} / {{ number_format($facility->units_required) }}
                                            @elseif ($facility->units_provided !== null)
                                                {{ number_format($facility->units_provided) }}
                                            @else
                                                —
                                            @endif
                                        </strong>
                                    </div>
                                    <div><span>Keluasan / butiran</span><strong>{{ $facility->area_text ?: ($facility->area_sqm ? number_format((float) $facility->area_sqm, 2).' m²' : '—') }}</strong></div>
                                </article>
                            @endforeach
                        </div>
                    </div>
                @endif
            </section>

            @if ($application->pkm->land_category || $application->pkm->structure_plan_zoning || $application->pkm->local_plan_zoning || $application->pkm->road_access || $application->pkm->developer_company_name || $application->pkm->developer_director_list || $application->pkm->land_owners_text || $application->pkm->land_owner_type || $application->pkm->declared_dun)
                <section class="content-card detail-card" id="perihal-tanah">
                    <div class="card-heading">
                        <div>
                            <span class="eyebrow">Perihal tanah &amp; pemaju</span>
                            <h2>Maklumat tanah, perlingkungan &amp; SSM</h2>
                        </div>
                    </div>
                    <dl class="detail-grid">
                        @if ($application->pkm->developer_company_name)
                            <div><dt>Nama syarikat pemaju (SSM)</dt><dd>{{ $application->pkm->developer_company_name }}</dd></div>
                            <div><dt>No. pendaftaran SSM</dt><dd>{{ $application->pkm->developer_ssm_number ?: '—' }}</dd></div>
                        @endif
                        @if ($application->pkm->developer_registered_address)
                            <div class="detail-span-2"><dt>Alamat pendaftaran syarikat</dt><dd>{{ $application->pkm->developer_registered_address }}</dd></div>
                        @endif
                        @if ($application->pkm->developer_operating_address)
                            <div class="detail-span-2"><dt>Alamat operasi syarikat</dt><dd>{{ $application->pkm->developer_operating_address }}</dd></div>
                        @endif
                        @if ($application->pkm->developer_form49_ref)
                            <div><dt>Rujukan Borang 49</dt><dd>{{ $application->pkm->developer_form49_ref }}</dd></div>
                        @endif
                        @if ($application->pkm->developer_director_list)
                            <div class="detail-span-2"><dt>Pengarah syarikat (Borang 49)</dt><dd>@foreach ($application->pkm->developer_director_list as $director){{ $director['name'] ?: '—' }}{{ $director['address'] ? ' — '.$director['address'] : '' }}@unless ($loop->last)<br>@endunless @endforeach</dd></div>
                        @endif
                        @if ($application->pkm->developer_directors)
                            <div class="detail-span-2"><dt>Pengarah syarikat (brif)</dt><dd>{{ $application->pkm->developer_directors }}</dd></div>
                        @endif
                        @if ($application->pkm->land_owner_type)
                            <div><dt>Jenis pemilik tanah</dt><dd>{{ \App\Services\Perancang\PkmDetailFields::LAND_OWNER_TYPES[$application->pkm->land_owner_type] ?? $application->pkm->land_owner_type }}</dd></div>
                        @endif
                        @if ($application->pkm->land_owners_text)
                            <div class="detail-span-2"><dt>Pemilik tanah &amp; surat kuasa (P.A.)</dt><dd>{{ $application->pkm->land_owners_text }}</dd></div>
                        @endif
                        @if ($application->pkm->land_category)
                            <div class="detail-span-2"><dt>Kategori tanah</dt><dd>{{ $application->pkm->land_category }}</dd></div>
                        @endif
                        @if ($application->pkm->declared_land_area_text)
                            <div><dt>Keluasan tanah (brif)</dt><dd>{{ $application->pkm->declared_land_area_text }}</dd></div>
                        @endif
                        @if ($application->pkm->site_placement)
                            <div><dt>Perletakan tapak</dt><dd>{{ $application->pkm->site_placement }}</dd></div>
                        @endif
                        @if ($application->pkm->site_condition)
                            <div><dt>Keadaan semasa tapak</dt><dd>{{ $application->pkm->site_condition }}</dd></div>
                        @endif
                        @if ($application->pkm->declared_coordinates_text)
                            <div><dt>Koordinat dinyatakan (brif)</dt><dd>{{ $application->pkm->declared_coordinates_text }}</dd></div>
                        @endif
                        @if ($application->pkm->declared_parliament || $application->pkm->declared_dun)
                            <div><dt>Parlimen (brif)</dt><dd>{{ $application->pkm->declared_parliament ?: '—' }}</dd></div>
                            <div><dt>KADUN (brif)</dt><dd>{{ $application->pkm->declared_dun ?: '—' }}</dd></div>
                        @endif
                        @if ($application->pkm->assessment_tax_note)
                            <div class="detail-span-2"><dt>Cukai taksiran MBSP</dt><dd>{{ $application->pkm->assessment_tax_note }}</dd></div>
                        @endif
                        @if ($application->pkm->structure_plan_zoning)
                            <div class="detail-span-2"><dt>Rancangan Struktur Negeri</dt><dd>{{ $application->pkm->structure_plan_zoning }}</dd></div>
                        @endif
                        @if ($application->pkm->local_plan_zoning)
                            <div class="detail-span-2"><dt>Rancangan Tempatan</dt><dd>{{ $application->pkm->local_plan_zoning }}</dd></div>
                        @endif
                        @if ($application->pkm->rezoning_notes)
                            <div class="detail-span-2"><dt>Perlingkungan semula &amp; sumbangan</dt><dd>{{ $application->pkm->rezoning_notes }}</dd></div>
                        @endif
                        @if ($application->pkm->road_access)
                            <div class="detail-span-2"><dt>Jalan / laluan keluar masuk</dt><dd>{{ $application->pkm->road_access }}</dd></div>
                        @endif
                        @if ($application->pkm->drainage_outfall)
                            <div class="detail-span-2"><dt>Sistem pengaliran</dt><dd>{{ $application->pkm->drainage_outfall }}</dd></div>
                        @endif
                    </dl>
                </section>
            @endif

            @if ($application->pkm->technicalReviews->isNotEmpty() || $application->pkm->neighbourNotices->isNotEmpty() || $application->pkm->issues->isNotEmpty())
                <section class="content-card detail-card" id="ulasan-teknikal">
                    <div class="card-heading">
                        <div>
                            <span class="eyebrow">Edaran &amp; semakan</span>
                            <h2>Ulasan jabatan teknikal, Sek. 21(6) &amp; isu</h2>
                        </div>
                    </div>

                    @if ($application->pkm->technicalReviews->isNotEmpty())
                        <div class="subsection-block">
                            <h3>Ulasan jabatan-jabatan teknikal ({{ $application->pkm->technicalReviews->count() }})</h3>
                            <div class="table-wrap">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Jabatan / Agensi</th>
                                            <th>Keputusan</th>
                                            <th>Rujukan &amp; Tarikh</th>
                                            <th>Ulasan</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($application->pkm->technicalReviews as $review)
                                            <tr>
                                                <td>
                                                    <strong>{{ $review->agency_name }}</strong>
                                                    @if ($review->item_number)<small class="block muted">Para {{ $review->item_number }}</small>@endif
                                                </td>
                                                <td><span class="status-badge {{ $review->stanceBadgeClass() }}">{{ $review->stanceLabel() }}</span></td>
                                                <td>
                                                    {{ $review->reference_no ?: ($review->is_osc_online ? 'OSC Online' : '—') }}
                                                    @if ($review->review_date)<small class="block muted">{{ $review->review_date->format('d/m/Y') }}</small>@endif
                                                </td>
                                                <td>{{ $review->comments }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                    @if ($application->pkm->neighbourNotices->isNotEmpty())
                        <div class="subsection-block">
                            <h3>Notis lot berjiran — Seksyen 21(6) Akta 172 ({{ $application->pkm->neighbourNotices->count() }} lot)</h3>
                            <div class="lot-chips">
                                @foreach ($application->pkm->neighbourNotices as $notice)
                                    <div class="lot-chip">
                                        <span>Lot Berjiran</span>
                                        <strong>{{ $notice->lot_number }}</strong>
                                        <small>{{ $notice->has_objection ? 'Ada Bantahan'.($notice->objector_name ? ' ('.$notice->objector_name.')' : '') : 'Tiada Bantahan' }}{{ $notice->notice_date ? ' · '.$notice->notice_date->format('d/m/Y') : '' }}</small>
                                    </div>
                                @endforeach
                            </div>
                            @if ($application->pkm->objection_summary)
                                <div class="note-panel">
                                    <span>Keputusan Jawatankuasa Mendengar Bantahan{{ $application->pkm->objection_hearing_date ? ' ('.$application->pkm->objection_hearing_date->format('d/m/Y').')' : '' }}</span>
                                    <p class="internal-draft-text">{{ $application->pkm->objection_summary }}</p>
                                </div>
                            @endif
                        </div>
                    @endif

                    @if ($application->pkm->issues->isNotEmpty())
                        <div class="subsection-block">
                            <h3>Isu teknikal, ketidakpatuhan &amp; rayuan</h3>
                            @foreach ($application->pkm->issues as $issue)
                                <div class="note-panel">
                                    <span>{{ $issue->categoryLabel() }} · {{ $issue->subject_or_agency }}{{ $issue->charge_amount !== null ? ' (RM '.number_format((float) $issue->charge_amount, 2).')' : '' }}</span>
                                    <p class="internal-draft-text">{{ $issue->description }}</p>
                                    @if ($issue->developer_response)
                                        <p class="internal-draft-text"><strong>Maklum balas pemaju / perunding:</strong> {{ $issue->developer_response }}</p>
                                    @endif
                                    @if ($issue->department_remarks)
                                        <p class="internal-draft-text"><strong>Keputusan / ulasan jawatankuasa:</strong> {{ $issue->department_remarks }}</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif

            @if ($application->pkm->conditions->isNotEmpty() || $application->pkm->director_opinion || $application->pkm->committee_decision_request || $canManageConditions)
                <section class="content-card detail-card" id="perakuan-syarat">
                    <div class="card-heading">
                        <div>
                            <span class="eyebrow">Perakuan &amp; keputusan</span>
                            <h2>Pandangan &amp; syarat perakuan Pengarah Perancang Bandar</h2>
                        </div>
                    </div>

                    @if ($application->pkm->director_opinion)
                        <div class="note-panel">
                            <span>Pandangan Pengarah Perancang Bandar</span>
                            <p class="internal-draft-text">{{ $application->pkm->director_opinion }}</p>
                        </div>
                    @endif

                    @if ($application->pkm->conditions->isNotEmpty())
                        <div class="subsection-block">
                            <h3>Syarat-syarat perakuan kelulusan ({{ $application->pkm->conditions->count() }} syarat)</h3>
                            <div class="component-list">
                                @foreach ($application->pkm->conditions as $cond)
                                    <article>
                                        <span class="component-index">{{ str_pad((string) $cond->condition_number, 2, '0', STR_PAD_LEFT) }}</span>
                                        <div class="detail-span-2">
                                            <p>{{ $cond->condition_text }}</p>
                                            @if ($canManageConditions && in_array($cond->source, \App\Services\Perancang\PkmConditionService::REMOVABLE_SOURCES, true))
                                                <form method="POST" action="{{ route('perancang.conditions.destroy', [$application, $cond]) }}" class="inline-form">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="button button-ghost button-small" data-confirm="Keluarkan syarat kelulusan ini?">Keluarkan</button>
                                                </form>
                                            @endif
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                        </div>
                    @else
                        <p class="muted">Belum ada syarat perakuan direkodkan.</p>
                    @endif

                    @include('perancang.conditions.picker', ['canManageConditions' => $canManageConditions])

                    @if ($application->pkm->committee_decision_request)
                        <div class="note-panel">
                            <span>Syor keputusan jawatankuasa</span>
                            <p>{{ $application->pkm->committee_decision_request }}</p>
                        </div>
                    @endif

                    @if ($application->pkm->signatory_name || $application->pkm->prepared_by || $application->pkm->reviewed_by_1)
                        <dl class="detail-grid">
                            @if ($application->pkm->signatory_name)
                                <div><dt>Diperakukan oleh</dt><dd>{{ $application->pkm->signatory_name }}{{ $application->pkm->signatory_title ? ' ('.$application->pkm->signatory_title.')' : '' }}</dd></div>
                            @endif
                            @if ($application->pkm->prepared_by)
                                <div><dt>Disediakan oleh</dt><dd>{{ $application->pkm->prepared_by }}</dd></div>
                            @endif
                            @if ($application->pkm->reviewed_by_1)
                                <div><dt>Disemak (1) oleh</dt><dd>{{ $application->pkm->reviewed_by_1 }}</dd></div>
                            @endif
                            @if ($application->pkm->reviewed_by_2)
                                <div><dt>Disemak (2) oleh</dt><dd>{{ $application->pkm->reviewed_by_2 }}</dd></div>
                            @endif
                        </dl>
                    @endif
                </section>
            @endif

@include('partials.application-electoral-areas')
            <section class="content-card detail-card" id="tapak">
                @php($site = $application->sites->first())
                <div class="card-heading">
                    <div>
                        <span class="eyebrow">Lokasi</span>
                        <h2>Tapak dan lot</h2>
                    </div>
                    <span class="phase-tag">{{ ($site?->longitude !== null && $site?->latitude !== null) ? 'Titik Lokasi GIS (WGS84)' : 'GIS akan dipautkan' }}</span>
                </div>
                <dl class="detail-grid">
                    <div class="detail-span-2"><dt>Alamat tapak</dt><dd>{{ $site?->development_address ?? '—' }}</dd></div>
                    <div><dt>Daerah</dt><dd>{{ $site?->district ?? '—' }}</dd></div>
                    <div><dt>Mukim</dt><dd>{{ $site?->mukim ?? '—' }}</dd></div>
                    <div><dt>Titik lokasi (Long, Lat)</dt><dd>{{ ($site?->longitude !== null && $site?->latitude !== null) ? number_format((float) $site->longitude, 7).', '.number_format((float) $site->latitude, 7) : '—' }}</dd></div>
                    <div><dt>Luas tapak</dt><dd>{{ $site?->site_area ? number_format((float) $site->site_area, 4).' '.($site->site_area_unit === 'hectare' ? 'ha' : 'm²') : '—' }}</dd></div>
                    <div><dt>Negeri</dt><dd>{{ $site?->state ?? '—' }}</dd></div>
                </dl>

                <div class="lot-chips">
                    @foreach ($application->lots as $lot)
                        <div class="lot-chip">
                            <span>{{ $lot->lot_type ?: 'Lot' }}</span>
                            <strong>{{ $lot->lot_number }}</strong>
                            <small>{{ $lot->land_area ? number_format((float) $lot->land_area, 4).' '.($lot->land_area_unit === 'hectare' ? 'ha' : 'm²') : $lot->section }}</small>
                        </div>
                    @endforeach
                </div>
                <div class="form-divider"></div>
                @include('partials.gis-boundary-field', ['application' => $application])
            </section>
        </div>

        <aside class="record-side">
            <section class="content-card side-card" id="pihak">
                <div class="card-heading"><div><span class="eyebrow">Pihak</span><h2>Pemohon & perunding</h2></div></div>
                <div class="party-list">
                    @foreach ($application->applicationParties as $applicationParty)
                        @php($snapshot = $applicationParty->submitted_snapshot)
                        <article>
                            <span class="party-avatar">{{ mb_strtoupper(mb_substr($snapshot['name'] ?? '?', 0, 1)) }}</span>
                            <div>
                                <small>{{ str($applicationParty->role)->replace('_', ' ')->title() }}</small>
                                <strong>{{ $snapshot['name'] ?? '—' }}</strong>
                                @if (!empty($snapshot['registration_number']))<span>{{ $snapshot['registration_number'] }}</span>@endif
                                @if (!empty($snapshot['phone']))<span>{{ $snapshot['phone'] }}</span>@endif
                                @if (!empty($snapshot['email']))<span>{{ $snapshot['email'] }}</span>@endif
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>

            @if ($application->assignee)
                <section class="content-card side-card">
                    <div class="card-heading"><div><span class="eyebrow">Tugasan</span><h2>Pegawai bertanggungjawab</h2></div></div>
                    <div class="assignment-panel">
                        <span class="party-avatar">{{ mb_strtoupper(mb_substr($application->assignee->name, 0, 1)) }}</span>
                        <div>
                            <strong>{{ $application->assignee->name }}</strong>
                            <span>{{ str($application->assignee->role)->replace('_', ' ')->title() }}</span>
                            <small>Tarikh tindakan: {{ $application->due_date?->format('d/m/Y') ?? '—' }}</small>
                        </div>
                    </div>
                </section>
            @endif

            <section class="content-card side-card" id="garis-masa">
                <div class="card-heading"><div><span class="eyebrow">Jejak audit</span><h2>Garis masa</h2></div></div>
                <ol class="timeline">
                    @foreach ($application->stageHistory as $history)
                        <li>
                            <span class="timeline-marker"></span>
                            <div>
                                <strong>{{ $history->new_stage->label() }}</strong>
                                <span>{{ $history->new_status->label() }}</span>
                                <p>{{ $history->remarks }}</p>
                                <time>{{ $history->created_at->format('d/m/Y · H:i') }}</time>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </section>
        </aside>
    </div>
@endsection
