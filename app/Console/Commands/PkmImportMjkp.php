<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PkmMjkpImportService;
use Illuminate\Console\Command;
use Throwable;

final class PkmImportMjkp extends Command
{
    protected $signature = 'pkm:import-mjkp
        {--mdb=O:\Projects\mjkp\DB\mpsp_mjkp.mdb : Path to the legacy Access mpsp_mjkp.mdb file}
        {--web-dir= : Base folder holding doc, plan and gambar subdirectories (defaults to filesystems.disks.mjkp_legacy.root)}
        {--json= : Optional path to a JSON array/JSONL snapshot of Kertas_kerja rows}
        {--include-empty : Include blank placeholder Kertas_kerja rows}';

    protected $description = 'Import all Kertas_kerja records and PDF/image attachments from mpsp_mjkp.mdb into iNDECS Planning (PKM)';

    public function handle(PkmMjkpImportService $service): int
    {
        $jsonPath = (string) ($this->option('json') ?? '');
        $mdbPath = (string) $this->option('mdb');
        $webDir = $this->option('web-dir') ? (string) $this->option('web-dir') : null;
        $includeEmpty = (bool) $this->option('include-empty');

        try {
            if ($jsonPath !== '') {
                if (! is_file($jsonPath)) {
                    $this->error("Fail JSON tidak ditemui: {$jsonPath}");

                    return self::FAILURE;
                }
                $decoded = json_decode((string) file_get_contents($jsonPath), true);
                if (! is_array($decoded)) {
                    $this->error('Format fail JSON tidak sah.');

                    return self::FAILURE;
                }
                $stats = $service->importRows($decoded, $webDir, $includeEmpty);
            } else {
                $stats = $service->importFromMdb($mdbPath, $webDir, $includeEmpty);
            }
        } catch (Throwable $e) {
            $this->error('Import Kertas_kerja MJKP gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Import Kertas_kerja MJKP ke iNDECS Planning (PKM) selesai.');
        $this->table(
            ['Metrik', 'Bilangan'],
            [
                ['Jumlah baris dalam Kertas_kerja (MDB)', number_format($stats['total_mdb_rows'])],
                ['Permohonan PKM diimport / dikemas kini', number_format($stats['imported_applications'])],
                ['  - Baharu dicipta', number_format($stats['created_applications'])],
                ['  - Sedia ada dikemas kini', number_format($stats['updated_applications'])],
                ['Baris kosong dilangkau', number_format($stats['skipped_empty_rows'])],
                ['Lampiran PDF & imej dipautkan (lokasi asal)', number_format($stats['linked_attachments'])],
                ['Lampiran Word / bukan PDF-imej dilangkau', number_format($stats['skipped_word_or_other_files'])],
                ['Rujukan fail tiada pada cakera', number_format($stats['missing_attachment_files'])],
            ],
        );

        return self::SUCCESS;
    }
}
