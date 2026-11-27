<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Osc\OscMinutesImportService;
use Illuminate\Console\Command;
use Throwable;

final class OscImportMinutes extends Command
{
    protected $signature = 'osc:import-minutes
        {--dir=output/osc-minutes : Directory containing extracted JKOSC JSONL manifests}';

    protected $description = 'Import JKOSC meeting minutes, all extracted final decisions, and formal Kejuruteraan (PKT/PKP) & Landskap (PL) applications';

    public function handle(OscMinutesImportService $service): int
    {
        $dir = (string) $this->option('dir');
        if (! str_starts_with($dir, '/') && ! preg_match('/^[A-Za-z]:[\\\\\/]/', $dir)) {
            $dir = base_path($dir);
        }

        try {
            $stats = $service->import($dir);
        } catch (Throwable $e) {
            $this->error('Import Minit Mesyuarat JKOSC gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Import Minit Mesyuarat JKOSC & Permohonan Kejuruteraan/Landskap selesai.');
        $this->table(
            ['Metrik', 'Bilangan'],
            [
                ['Mesyuarat JKOSC diimport (core.osc_minute_meetings)', number_format($stats['meetings_imported'])],
                ['Permohonan Rasmi Pelan Kerja Tanah (PKT) dicipta', number_format($stats['formal_pkt_created'])],
                ['Permohonan Rasmi Pelan Jalan & Parit (PKP) dicipta', number_format($stats['formal_pkp_created'])],
                ['Permohonan Rasmi Pelan Landskap (PL) dicipta', number_format($stats['formal_pl_created'])],
                ['Permohonan Rasmi sedia ada dilangkau (idempoten)', number_format($stats['formal_existing_skipped'])],
                ['Rekod LJUP disimpan sebagai keputusan arkib sahaja (ADR-413)', number_format($stats['ljup_archived_decisions_only'])],
                ['Jumlah Keputusan JKOSC disimpan (core.osc_minute_decisions)', number_format($stats['decisions_imported'])],
                ['  - Dipautkan ke permohonan rasmi PKT / PKP / PL', number_format($stats['decisions_linked_formal_kej_land'])],
                ['  - Dipautkan ke permohonan PKM sedia ada (1:1 unik)', number_format($stats['decisions_crosswalked_pkm'])],
                ['  - Dipautkan ke permohonan Bangunan sedia ada (1:1 unik)', number_format($stats['decisions_crosswalked_bangunan'])],
            ],
        );

        return self::SUCCESS;
    }
}
