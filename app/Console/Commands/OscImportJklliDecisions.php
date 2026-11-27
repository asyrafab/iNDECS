<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Osc\OscPhase4JklliService;
use Illuminate\Console\Command;

final class OscImportJklliDecisions extends Command
{
    protected $signature = 'osc:import-jklli-decisions
        {--dir= : Direktori output/jklli-kejuruteraan yang mengandungi phase4_decisions.jsonl}';

    protected $description = 'Fasa 4: Import dan georujuk keputusan JK Lalu Lintas dan Infrastruktur (JKLLI) ke dalam kejuruteraan.traffic_infrastructure_decisions';

    public function handle(OscPhase4JklliService $service): int
    {
        @ini_set('memory_limit', '2G');
        $dir = $this->option('dir') ? (string) $this->option('dir') : null;

        $stats = $service->importAndGeolocate($dir);

        $this->info('Import dan georujukan keputusan JKLLI Kejuruteraan (Fasa 4) selesai.');
        $rows = [];
        foreach ($stats as $metric => $value) {
            $rows[] = [$metric, number_format($value)];
        }
        $this->table(['Metrik', 'Jumlah'], $rows);

        return self::SUCCESS;
    }
}
