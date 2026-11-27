<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Gis\PkmImagePlanVerificationService;
use Illuminate\Console\Command;

class PkmVerifyBoundariesFromPlans extends Command
{
    protected $signature = 'pkm:verify-boundaries-from-plans
        {--python= : Laluan binari Python yang mempunyai Pillow & NumPy}
        {--workers=6 : Bilangan pekerja selari untuk analisis imej}
        {--include-officer-verified : Termasuk tapak yang telah disahkan pegawai}';

    protected $description = 'Mengesahkan sempadan tapak PKM terhadap kandungan visual pelan susun atur tergeorujuk (.jgw).';

    public function handle(PkmImagePlanVerificationService $service): int
    {
        $python = $this->option('python');
        $workers = max(1, (int) $this->option('workers'));
        $includeOfficer = (bool) $this->option('include-officer-verified');

        $this->info('Menjalankan pengesahan visual sempadan terhadap pelan imej tergeorujuk (.jgw)...');

        $stats = $service->verifyAll(
            pythonBin: is_string($python) && $python !== '' ? $python : null,
            workers: $workers,
            includeOfficerVerified: $includeOfficer,
        );

        $this->table(
            ['Metrik Pengesahan Pelan Imej (.jgw)', 'Bilangan'],
            [
                ['Jumlah sempadan dinilai terhadap pelan .jgw', number_format($stats['evaluated'])],
                ['  • Disahkan pelan imej (plan_confirmed)', number_format($stats['plan_confirmed'])],
                ['  • Poligon melebihi / tidak sepadan liputan (plan_oversized_or_partial)', number_format($stats['plan_oversized_or_partial'])],
                ['  • Tidak sepadan kandungan pelan (plan_mismatch_no_content)', number_format($stats['plan_mismatch_no_content'])],
                ['  • Kurang jelas / perlu semakan visual (plan_inconclusive)', number_format($stats['plan_inconclusive'])],
                ['  • Gagal dibaca (plan_unreadable)', number_format($stats['plan_unreadable'])],
                ['Dinaik taraf kepada Disahkan automatik (auto_verified)', number_format($stats['upgraded_to_auto_verified'])],
                ['Diturun taraf kepada Perlu semakan (needs_review)', number_format($stats['downgraded_to_needs_review'])],
            ],
        );

        return self::SUCCESS;
    }
}
