<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Osc\OscPhase5PolicyLibraryService;
use Illuminate\Console\Command;

final class OscImportPolicyLibrary extends Command
{
    protected $signature = 'osc:import-policy-library
        {--dir= : Direktori output/policy-library yang mengandungi phase5_policies.jsonl}';

    protected $description = 'Fasa 5: Import dasar MMK / Majlis Penuh dan garis panduan kawalan pemajuan ke dalam Perpustakaan Jabatan (dalaman) berserta indeks carian penuh';

    public function handle(OscPhase5PolicyLibraryService $service): int
    {
        @ini_set('memory_limit', '2G');
        $dir = $this->option('dir') ? (string) $this->option('dir') : null;

        $stats = $service->importPolicies($dir);

        $this->info('Import Perpustakaan Dasar & Garis Panduan Kawalan Pemajuan (Fasa 5) selesai.');
        $rows = [];
        foreach ($stats as $metric => $value) {
            $rows[] = [$metric, number_format($value)];
        }
        $this->table(['Metrik', 'Jumlah'], $rows);

        return self::SUCCESS;
    }
}
