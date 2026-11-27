<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Osc\OscPhase2JkpppLandskapService;
use Illuminate\Console\Command;

final class OscImportJkpppLandskap extends Command
{
    protected $signature = 'osc:import-jkppp-landskap
        {--dir= : Direktori output/jkppp-landskap yang mengandungi phase2_landskap_cases.jsonl}';

    protected $description = 'Fasa 2: Import dan perkayakan rekod Jabatan Landskap (PL) daripada Kertas & Minit Mesyuarat JKPPP';

    public function handle(OscPhase2JkpppLandskapService $service): int
    {
        @ini_set('memory_limit', '2G');
        $dir = $this->option('dir') ? (string) $this->option('dir') : null;

        $stats = $service->importAndEnrich($dir);

        $this->info('Import dan pengayaan rekod JKPPP Landskap (Fasa 2) selesai.');
        $rows = [];
        foreach ($stats as $metric => $value) {
            $rows[] = [$metric, number_format($value)];
        }
        $this->table(['Metrik', 'Jumlah'], $rows);

        return self::SUCCESS;
    }
}
