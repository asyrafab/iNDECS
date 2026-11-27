<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Osc\OscPhase6AgencyClearancesService;
use Illuminate\Console\Command;

final class OscImportAgencyClearances extends Command
{
    protected $signature = 'osc:import-agency-clearances
        {--dir= : Direktori output/agency-clearances yang mengandungi phase6_clearances.jsonl}
        {--export-index= : Eksport indeks rujukan permohonan iNDECS ke laluan JSON dan keluar}';

    protected $description = 'Fasa 6: Import surat ulasan & kelulusan agensi teknikal luaran (JKR, JPS, JBPM, TNB, IWK, PBAPP, PTG, PTD, JAS, PLANMalaysia, SKMM, LPNPP, PDC, MAINPP) daripada E-Surat';

    public function handle(OscPhase6AgencyClearancesService $service): int
    {
        @ini_set('memory_limit', '2G');

        if ($this->option('export-index')) {
            $outPath = (string) $this->option('export-index');
            $count = $service->exportApplicationLookupIndex($outPath);
            $this->info("Indeks rujukan {$count} permohonan iNDECS berjaya dieksport ke {$outPath}.");

            return self::SUCCESS;
        }

        $dir = $this->option('dir') ? (string) $this->option('dir') : null;
        $stats = $service->importAndLink($dir);

        $this->info('Import surat ulasan agensi teknikal luaran (Fasa 6) selesai.');
        $rows = [];
        foreach ($stats as $metric => $value) {
            $rows[] = [$metric, number_format($value)];
        }
        $this->table(['Metrik', 'Jumlah'], $rows);

        return self::SUCCESS;
    }
}
