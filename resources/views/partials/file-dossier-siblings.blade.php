@php
    $variantLabels = \App\Services\Osc\FileDossierGroupingService::VARIANTS;
    $canonical = $application->canonicalApplication;
    $representations = $application->duplicateRepresentations;
@endphp
@if ($application->base_file_reference || $canonical || $representations->isNotEmpty())
<section class="content-card detail-card" id="fail-induk">
    <div class="card-heading"><h2>Rekod Fail Induk &amp; Permohonan Berkaitan</h2></div>
    @if ($canonical)
        <div class="note-panel">
            <p>Rekod ini ialah pendua teknikal. Butiran, dokumen dan sejarah asal dikekalkan pada rekod ini. Rekod utama:
                @include('partials.file-dossier-reference', ['related' => $canonical])
            </p>
        </div>
    @endif
    <dl class="detail-grid">
        <div><dt>No. Fail Induk</dt><dd>{{ $application->base_file_reference ?: '—' }}</dd></div>
        <div><dt>Jilid / Bahagian</dt><dd>{{ $application->file_volume_code ?: '—' }}</dd></div>
        <div><dt>No. Pelan / Lampiran</dt><dd>{{ $application->plan_enclosure_no ? '('.$application->plan_enclosure_no.')' : '—' }}</dd></div>
        <div><dt>Kategori Kemasukan</dt><dd>{{ $variantLabels[$application->submission_variant_kind] ?? '—' }}</dd></div>
    </dl>
    <p class="muted">Pengelompokan fail dan kategori berdasarkan rujukan serta tajuk; tidak menggabungkan identiti atau mengubah keputusan permohonan.</p>
    @if ($representations->isNotEmpty())
        <p>Dokumen dan minit asal bagi pendua teknikal kekal pada rekod sumber:</p>
        <ul>
            @foreach ($representations as $representation)
                <li>@include('partials.file-dossier-reference', ['related' => $representation])</li>
            @endforeach
        </ul>
    @endif
    @if ($dossierSiblings->isNotEmpty())
        <h3>Sejarah &amp; Permohonan Berkaitan Dalam Fail {{ $application->base_file_reference }} ({{ $dossierSiblings->count() }} rekod lain)</h3>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Rujukan iNDECS</th><th>Jilid &amp; No. Pelan</th><th>Jenis / Peranan</th><th>Tarikh</th><th>Tajuk Ringkas</th><th>Status</th></tr></thead>
            <tbody>
                @foreach ($dossierSiblings as $sib)
                    @php
                        $canOpenSibling = auth()->user()->canAccessApplication($sib);
                        $statusTone = match ($sib->current_status->value) {
                            'approved' => 'compliant', 'rejected' => 'critical',
                            'returned_for_amendment' => 'attention', 'in_review' => 'info', default => 'pending',
                        };
                    @endphp
                    <tr>
                        <td>@include('partials.file-dossier-reference', ['related' => $sib])</td>
                        @if ($canOpenSibling)
                            <td>{{ trim(($sib->file_volume_code ?? '').' '.($sib->plan_enclosure_no ? '('.$sib->plan_enclosure_no.')' : '')) ?: $sib->external_reference }}</td>
                            <td>{{ $sib->application_type_id }} · {{ $variantLabels[$sib->submission_variant_kind] ?? '—' }}</td>
                            <td>{{ $sib->submission_date?->format('d/m/Y') ?: '—' }}</td>
                            <td>{{ \Illuminate\Support\Str::limit($sib->title, 120) }}</td>
                            <td><span class="status-badge status-{{ $statusTone }}">{{ $sib->current_status->label() }}</span></td>
                        @else
                            <td colspan="5">Butiran terhad mengikut skop akses.</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table></div>
    @endif
</section>
@endif
