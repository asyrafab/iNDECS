<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Gis\PkmCadastralBoundaryService;
use Illuminate\Console\Command;

class PkmGenerateCadastralBoundaries extends Command
{
    protected $signature = 'pkm:generate-cadastral-boundaries
        {--gdb= : Laluan fail FileGDB Complete_Cadastral (lalai: C:\Users\Asyra\Documents\ArcGIS\Projects\MyProject\MyProject.gdb)}
        {--reload-cadastral : Muat semula lapisan Complete_Cadastral daripada FileGDB ke dalam PostGIS}
        {--overwrite : Jana dan nilai semula sempadan walaupun tapak sudah mempunyai sempadan (kecuali yang disahkan pegawai)}
        {--include-officer-verified : Termasuk tapak yang telah disahkan pegawai}';

    protected $description = 'Menjana dan mengesahkan sempadan tapak (core.sites.boundary) serta menyegerakkan lot kadaster bagi permohonan PKM berdasarkan tajuk permohonan dan lapisan Complete_Cadastral.';

    public function handle(PkmCadastralBoundaryService $service): int
    {
        $gdb = $this->option('gdb') ?: PkmCadastralBoundaryService::DEFAULT_GDB_PATH;
        $reload = (bool) $this->option('reload-cadastral');
        $overwrite = (bool) $this->option('overwrite');
        $includeOfficerVerified = (bool) $this->option('include-officer-verified');

        $this->info('Menjana dan mengesahkan sempadan tapak PKM daripada lapisan Complete_Cadastral...');

        $stats = $service->generateForAllPkm(
            gdbPath: is_string($gdb) ? $gdb : PkmCadastralBoundaryService::DEFAULT_GDB_PATH,
            reloadCadastral: $reload,
            overwriteExisting: $overwrite,
            includeOfficerVerified: $includeOfficerVerified,
        );

        $this->table(
            ['Metrik', 'Bilangan'],
            [
                ['Jumlah poligon Complete_Cadastral', number_format($stats['cadastral_features'])],
                ['Permohonan PKM diproses', number_format($stats['total_applications'])],
                ['Sempadan tapak berjaya dijana', number_format($stats['boundaries_generated'])],
                ['Sempadan tidak sah / PT dikosongkan untuk semakan', number_format($stats['boundaries_cleared'])],
                ['Jumlah lot kadaster disegerakkan', number_format($stats['lots_synced'])],
                ['— Status: Disahkan automatik (auto_verified)', number_format($stats['auto_verified'])],
                ['— Status: Perlu semakan pegawai (needs_review)', number_format($stats['needs_review'])],
                ['— Status: Tiada sempadan (missing)', number_format($stats['missing'])],
                ['  • Rekod bertanda Lot PT / Plot / Lot Sementara', number_format($stats['temporary_lot_flagged'])],
                ['  • Padanan lot ditolak (> 250 m daripada titik tapak)', number_format($stats['rejected_too_far'])],
                ['  • Tahap 1 (Padanan tepat Daerah + Mukim + Seksyen + Lot)', number_format($stats['tier1_exact_dms'])],
                ['  • Tahap 2 (Padanan Daerah + Mukim + Lot)', number_format($stats['tier2_dm_match'])],
                ['  • Tahap 3 (Padanan Lot + jarak spatial / .jgw)', number_format($stats['tier3_daerah_or_near_lot'])],
                ['  • Tahap 4 (Padanan Lot Lama / Baru daripada tajuk)', number_format($stats['tier4_fallback_lot'])],
                ['  • Tahap 5 (Padanan titik koordinat dalam poligon lot)', number_format($stats['tier5_spatial_point_in_poly'])],
                ['  • Tidak dipadankan / dikosongkan', number_format($stats['unmatched'])],
            ],
        );

        return self::SUCCESS;
    }
}
