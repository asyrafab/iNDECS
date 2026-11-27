<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Osc\OscPhase1WorkingPapersService;
use Illuminate\Console\Command;

final class OscImportWorkingPapers extends Command
{
    protected $signature = 'osc:import-working-papers
        {--dir= : Direktori output/osc-papers yang mengandungi fail JSONL Fasa 1}
        {--enrich-only : Hanya perkayakan rekod sedia ada tanpa mendaftar kes baharu}';

    protected $description = 'Fasa 1: Perkayakan rekod Bangunan dan Perancang serta daftarkan Kertas Mesyuarat JKOSC 2024-2026 & PTJ';

    public function handle(OscPhase1WorkingPapersService $service): int
    {
        @ini_set('memory_limit', '2G');
        $dir = $this->option('dir') ? (string) $this->option('dir') : null;
        $registerNew = ! (bool) $this->option('enrich-only');

        $stats = $service->importAndEnrich($dir, $registerNew);

        $this->info('Import dan pengayaan Kertas Mesyuarat JKOSC (Fasa 1) selesai.');
        $rows = [];
        foreach ($stats as $metric => $value) {
            $rows[] = [$metric, number_format($value)];
        }
        $this->table(['Metrik', 'Jumlah'], $rows);

        return self::SUCCESS;
    }
}
