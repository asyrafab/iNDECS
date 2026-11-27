<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Gis\BangunanCadastralBoundaryService;
use App\Services\Gis\PkmCadastralBoundaryService;
use App\Services\Osc\OscApplicationEnrichmentService;
use Illuminate\Console\Command;

final class OscPrepareDepartmentApplications extends Command
{
    protected $signature = 'osc:prepare-department-applications
        {--gdb= : Laluan fail FileGDB Complete_Cadastral}
        {--overwrite-boundaries : Jana semula sempadan walaupun tapak sudah mempunyai sempadan}';

    protected $description = 'Perkaya maklumat permohonan Kejuruteraan (PKT, PKP) dan Landskap (PL) dengan rujukan silang PKM/Bangunan/JKOSC, kes pembangunan, dokumen minit, serta sempadan kadaster PostGIS.';

    public function handle(
        OscApplicationEnrichmentService $enrichment,
        BangunanCadastralBoundaryService $boundaries,
    ): int {
        $this->info('1/3 Memperkaya tajuk cadangan, alamat, pihak berkepentingan, borang jabatan, kes pembangunan & lampiran minit...');
        $enrichStats = $enrichment->enrichAll();

        $this->table(
            ['Metrik Pemerolehan Maklumat', 'Bilangan'],
            [
                ['Jumlah permohonan PKT / PKP / PL diproses', number_format($enrichStats['total_kej_land_applications'])],
                ['Padanan rujukan induk kes OSC (15/X-YYMM/NNNN)', number_format($enrichStats['matched_by_osc_stem'])],
                ['Padanan lot + mukim + daerah (PKM / Bangunan / Kertas JKOSC)', number_format($enrichStats['matched_by_lot_mukim'])],
                ['Tajuk cadangan penuh diperkaya', number_format($enrichStats['titles_enriched'])],
                ['Alamat pembangunan diperkaya', number_format($enrichStats['addresses_enriched'])],
                ['Pihak berkepentingan (perunding / pemilik tanah / pemaju) ditambah', number_format($enrichStats['parties_added'])],
                ['Borang teknikal jabatan (PKT / PKP / PL) diperkaya', number_format($enrichStats['extensions_enriched'])],
                ['Permohonan dipautkan ke Kes Pembangunan bersepadu', number_format($enrichStats['development_cases_linked'])],
                ['Lampiran rasmi Minit Mesyuarat JKOSC dilampirkan', number_format($enrichStats['minute_documents_attached'])],
            ],
        );

        $gdb = $this->option('gdb') ?: PkmCadastralBoundaryService::DEFAULT_GDB_PATH;
        $overwrite = (bool) $this->option('overwrite-boundaries');

        $this->info('2/3 Menjana sempadan kadaster PostGIS & koordinat bagi Jabatan Kejuruteraan (PKT, PKP)...');
        $kejBounds = $boundaries->generateForDepartment(
            departmentId: 'JKEJ',
            types: ['PKT', 'PKP'],
            gdbPath: is_string($gdb) ? $gdb : null,
            overwriteExisting: $overwrite,
        );

        $this->info('3/3 Menjana sempadan kadaster PostGIS & koordinat bagi Jabatan Landskap (PL)...');
        $landBounds = $boundaries->generateForDepartment(
            departmentId: 'JLAND',
            types: ['PL'],
            gdbPath: is_string($gdb) ? $gdb : null,
            overwriteExisting: $overwrite,
        );

        $this->table(
            ['Metrik Sempadan & Georujukan PostGIS', 'Kejuruteraan (PKT/PKP)', 'Landskap (PL)'],
            [
                ['Permohonan diproses', number_format($kejBounds['total_applications']), number_format($landBounds['total_applications'])],
                ['Sempadan poligon tapak dijana', number_format($kejBounds['boundaries_generated']), number_format($landBounds['boundaries_generated'])],
                ['  • Disahkan automatik (auto_verified)', number_format($kejBounds['auto_verified']), number_format($landBounds['auto_verified'])],
                ['  • Perlu semakan pegawai (needs_review)', number_format($kejBounds['needs_review']), number_format($landBounds['needs_review'])],
                ['  • Diwarisi daripada Kes Pembangunan / PKM', number_format($kejBounds['tier0_linked_pkm']), number_format($landBounds['tier0_linked_pkm'])],
                ['  • Padanan lot kadaster (Tahap 1–4)', number_format($kejBounds['tier1_exact_dms'] + $kejBounds['tier2_dm_match'] + $kejBounds['tier3_daerah_only'] + $kejBounds['tier4_fallback_lot']), number_format($landBounds['tier1_exact_dms'] + $landBounds['tier2_dm_match'] + $landBounds['tier3_daerah_only'] + $landBounds['tier4_fallback_lot'])],
                ['Titik lokasi anggaran (jalan / taman / mukim)', number_format($kejBounds['fallback_points_generated']), number_format($landBounds['fallback_points_generated'])],
                ['Jumlah lot kadaster disegerakkan (keluasan m²)', number_format($kejBounds['lots_synced']), number_format($landBounds['lots_synced'])],
            ],
        );

        return self::SUCCESS;
    }
}
