@if ($application->legacyBuilding)
    @php($legacy = $application->legacyBuilding)
    <section class="content-card detail-card" id="rekod-warisan">
        <div class="card-heading"><h2>Butiran rekod warisan digabung</h2><span class="status-badge status-information">No. siri {{ $legacy->serial }}</span></div>
        <p>Rekod ini berada dalam daftar utama. Status asal dan butiran sumber dikekalkan; penggabungan tidak mengeluarkan kelulusan, surat atau resit baharu.</p>
        @foreach ($legacy->review_notes as $note)<p class="muted">{{ $note }}</p>@endforeach
        <dl class="detail-grid">
            @foreach (app(\App\Services\ApplicationExportColumns::class)->groups('bangunan')['Rekod warisan Bangunan'] as $column)
                @if (isset($column['path']) && str_starts_with($column['path'], 'legacyBuilding.source_payload.'))
                    <div><dt>{{ $column['label'] }}</dt><dd>{{ data_get($application, $column['path']) ?? '—' }}</dd></div>
                @endif
            @endforeach
        </dl>
        <details><summary>Perunding asal ({{ count($legacy->consultants_payload) }})</summary>
            <div class="table-wrap"><table class="data-table"><thead><tr><th>Firma</th><th>Arkitek</th><th>No. pendaftaran</th><th>Telefon</th><th>Jenis pelan</th></tr></thead><tbody>
                @foreach ($legacy->consultants_payload as $consultant)<tr><td>{{ $consultant['prd_perunding'] ?? '—' }}</td><td>{{ $consultant['prd_arkitek'] ?? '—' }}</td><td>{{ $consultant['prd_no_daftar'] ?? '—' }}</td><td>{{ $consultant['prd_tel'] ?? '—' }}</td><td>{{ $consultant['prd_pelan'] ?? '—' }}</td></tr>@endforeach
            </tbody></table></div>
        </details>
        <details><summary>Kumpulan bangunan asal ({{ count($legacy->buildings_payload) }})</summary>
            <div class="table-wrap"><table class="data-table"><thead><tr><th>Jenis binaan</th><th>Unit</th><th>Tingkat</th><th>Luas asal</th><th>Jumlah fi asal</th><th>SPAH / OTTV / OKU (tanda asal)</th></tr></thead><tbody>
                @foreach ($legacy->buildings_payload as $block)<tr><td>{{ $block['sb_jenis_binaan'] ?? '—' }}</td><td>{{ $block['bgn_unit'] ?? '—' }}</td><td>{{ $block['bgn_tingkat'] ?? '—' }}</td><td>{{ $block['bgn_luas'] ?? '—' }}</td><td>{{ $block['bgn_jumlah'] ?? '—' }}</td><td>{{ ($block['bgn_chk_spah'] ?? false) ? 'Ya' : 'Tidak' }} / {{ ($block['bgn_chk_ottv'] ?? false) ? 'Ya' : 'Tidak' }} / {{ ($block['bgn_chk_oku'] ?? false) ? 'Ya' : 'Tidak' }}</td></tr>@endforeach
            </tbody></table></div>
        </details>
        <details><summary>CCC asal mengikut rujukan fail ({{ $legacy->ccc->count() }})</summary>
            <p class="muted">Pautan fail dikongsi memerlukan pengesahan pegawai sebelum boleh dianggap milik satu permohonan. Tanda asal tidak membuktikan pematuhan semasa.</p>
            <div class="table-wrap"><table class="data-table"><thead><tr><th>ID</th><th>Borang</th><th>Komponen</th><th>Status asal</th><th>Tarikh</th><th>Pautan</th></tr></thead><tbody>
                @foreach ($legacy->ccc as $ccc)<tr><td>{{ $ccc->legacy_ccc_id }}</td><td>{{ $ccc->source_payload['sccc_jenis'] ?? '—' }}</td><td>{{ $ccc->source_payload['sccc_komponen'] ?? '—' }}</td><td>{{ $ccc->source_payload['ccc_status'] ?? '—' }}</td><td>{{ $ccc->source_payload['ccc_tkh_ccc'] ?? '—' }}</td><td>{{ $ccc->link_status === 'shared_file_review' ? 'Fail dikongsi · perlu semakan' : 'Rujukan fail tunggal' }}</td></tr>@endforeach
            </tbody></table></div>
        </details>
    </section>
@endif
