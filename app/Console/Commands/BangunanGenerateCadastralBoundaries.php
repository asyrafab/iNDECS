<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Gis\BangunanCadastralBoundaryService;
use App\Services\Gis\PkmCadastralBoundaryService;
use Illuminate\Console\Command;

final class BangunanGenerateCadastralBoundaries extends Command
{
    protected $signature = 'bangunan:generate-cadastral-boundaries
        {--gdb= : Laluan fail FileGDB Complete_Cadastral (lalai: C:\Users\Asyra\Documents\ArcGIS\Projects\MyProject\MyProject.gdb)}
        {--reload-cadastral : Muat semula lapisan Complete_Cadastral daripada FileGDB ke dalam PostGIS}
        {--overwrite : Jana dan nilai semula sempadan walaupun tapak sudah mempunyai sempadan (kecuali yang disahkan pegawai)}
        {--include-officer-verified : Termasuk tapak yang telah disahkan pegawai}';

    protected $description = 'Menjana dan mengesahkan sempadan tapak (core.sites.boundary) serta menyegerakkan lot kadaster bagi permohonan iNDECS Bangunan (PB, PBK, PBS, PMT, TEL) berdasarkan rujukan PKM, lot dan Complete_Cadastral.';

    public function handle(BangunanCadastralBoundaryService $service): int
    {
        $gdb = $this->option('gdb') ?: PkmCadastralBoundaryService::DEFAULT_GDB_PATH;
        $reload = (bool) $this->option('reload-cadastral');
        $overwrite = (bool) $this->option('overwrite');
        $includeOfficerVerified = (bool) $this->option('include-officer-verified');

        $this->info('Menjana dan mengesahkan sempadan tapak iNDECS Bangunan daripada pautan PKM dan lapisan Complete_Cadastral...');

        $stats = $service->generateForAllBangunan(
            gdbPath: is_string($gdb) ? $gdb : PkmCadastralBoundaryService::DEFAULT_GDB_PATH,
            reloadCadastral: $reload,
            overwriteExisting: $overwrite,
            includeOfficerVerified: $includeOfficerVerified,
        );

        $this->table(
            ['Metrik', 'Bilangan'],
            [
                ['Jumlah poligon Complete_Cadastral', number_format($stats['cadastral_features'])],
                ['Permohonan Bangunan diproses', number_format($stats['total_applications'])],
                ['Sempadan tapak berjaya dijana', number_format($stats['boundaries_generated'])],
                ['Sempadan tidak sah / PT dikosongkan untuk semakan', number_format($stats['boundaries_cleared'])],
                ['Jumlah lot kadaster disegerakkan', number_format($stats['lots_synced'])],
                ['— Status: Disahkan automatik (auto_verified)', number_format($stats['auto_verified'])],
                ['— Status: Perlu semakan pegawai (needs_review)', number_format($stats['needs_review'])],
                ['— Status: Tiada sempadan (missing)', number_format($stats['missing'])],
                ['  • Rekod bertanda Lot PT / Plot / Lot Sementara', number_format($stats['temporary_lot_flagged'])],
                ['  • Tahap 0 (Dipaut daripada sempadan PKM berkaitan)', number_format($stats['tier0_linked_pkm'])],
                ['  • Tahap 1 (Padanan tepat Daerah + Mukim + Seksyen + Lot)', number_format($stats['tier1_exact_dms'])],
                ['  • Tahap 2 (Padanan Daerah + Mukim + Lot)', number_format($stats['tier2_dm_match'])],
                ['  • Tahap 3 (Padanan Daerah + Lot sahaja)', number_format($stats['tier3_daerah_only'])],
                ['  • Tahap 4 (Padanan Lot Lama / Baru daripada tajuk)', number_format($stats['tier4_fallback_lot'])],
                ['  • Tahap 5 (Diwarisi daripada rujukan fail Bangunan dikongsi)', number_format($stats['tier5_shared_file_sibling'])],
                ['  • Tiada sempadan poligon (dipapar sebagai titik lokasi)', number_format($stats['unmatched'])],
                ['    ◦ Titik lokasi dijana (keseluruhan tiada sempadan)', number_format($stats['fallback_points_generated'])],
                ['    ◦ Titik melalui padanan nama Jalan GIS', number_format($stats['point_via_road'])],
                ['    ◦ Titik melalui centroid Taman / Tempat', number_format($stats['point_via_tempat'])],
                ['    ◦ Titik melalui centroid Mukim / Seksyen', number_format($stats['point_via_mukim_centroid'])],
            ],
        );

        return self::SUCCESS;
    }
}
