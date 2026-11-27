<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Osc\OscPhase3BantahanService;
use Illuminate\Console\Command;

final class OscImportBantahanHearings extends Command
{
    protected $signature = 'osc:import-bantahan-hearings
        {--dir= : Direktori output/bantahan-hearings yang mengandungi phase3_hearings.jsonl}
        {--link-only : Hanya pautkan kepada PKM sedia ada tanpa mendaftar kes PKM 2 moden baharu}';

    protected $description = 'Fasa 3: Pautkan dan import rekod Pendengaran Bantahan Seksyen 21(6) (JK Mendengar Bantahan) ke dalam PKM';

    public function handle(OscPhase3BantahanService $service): int
    {
        @ini_set('memory_limit', '2G');
        $dir = $this->option('dir') ? (string) $this->option('dir') : null;
        $registerModern = ! (bool) $this->option('link-only');

        $stats = $service->importAndLink($dir, $registerModern);

        $this->info('Import dan pautan rekod JK Mendengar Bantahan Seksyen 21(6) (Fasa 3) selesai.');
        $rows = [];
        foreach ($stats as $metric => $value) {
            $rows[] = [$metric, number_format($value)];
        }
        $this->table(['Metrik', 'Jumlah'], $rows);

        return self::SUCCESS;
    }
}
