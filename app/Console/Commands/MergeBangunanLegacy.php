<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\BangunanLegacyMergeService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

final class MergeBangunanLegacy extends Command
{
    protected $signature = 'bangunan:merge-legacy {--dry-run : Semak sumber tanpa mengubah rekod}';

    protected $description = 'Gabung rekod warisan Bangunan ke daftar utama tanpa menimpa rekod sedia ada';

    public function handle(BangunanLegacyMergeService $merger): int
    {
        if ($this->option('dry-run')) {
            $report = $merger->report();
        } else {
            try {
                $report = $merger->merge(function (int $created, int $skipped): void {
                    $this->line("Disimpan: {$created} baharu, {$skipped} sedia ada.");
                });
            } catch (QueryException $exception) {
                // Do not print SQL bindings containing applicants' historical personal data.
                $this->error('Penggabungan dihentikan (SQLSTATE '.$exception->getCode().'). Kelompok semasa dibatalkan; kelompok terdahulu dikekalkan. Semak --dry-run dan jalankan semula untuk menyambung.');

                return self::FAILURE;
            }
        }
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $report['missing_dates'] || $report['unknown_categories'] ? self::FAILURE : self::SUCCESS;
    }
}
