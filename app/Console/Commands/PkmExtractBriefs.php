<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Perancang\PkmBriefExtractionService;
use Illuminate\Console\Command;
use Throwable;

final class PkmExtractBriefs extends Command
{
    protected $signature = 'pkm:extract-briefs
        {--web-dir= : Base folder holding doc subdirectory (defaults to filesystems.disks.mjkp_legacy.root)}
        {--python= : Optional path to Python executable}
        {--workers=6 : Number of parallel Python extraction workers}
        {--application= : Extract only a specific application_id or application_reference}
        {--mjkp-id= : Extract only a specific legacy_mjkp_id}
        {--limit= : Maximum number of applications to process}
        {--force : Re-extract applications that already have brief_extracted_at}';

    protected $description = 'Extract structured information from PKM OSC Brief files (.docx, .pdf, .doc) into iNDECS Planning database tables';

    public function handle(PkmBriefExtractionService $service): int
    {
        $webDir = $this->option('web-dir') ? (string) $this->option('web-dir') : null;
        $python = $this->option('python') ? (string) $this->option('python') : null;
        $workers = max(1, (int) ($this->option('workers') ?? 6));
        $application = $this->option('application') ? (string) $this->option('application') : null;
        $mjkpId = $this->option('mjkp-id') !== null ? (int) $this->option('mjkp-id') : null;
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $force = (bool) $this->option('force');

        $this->info('Memulakan pengekstrakan maklumat Brif Mesyuarat PKM ke pangkalan data...');

        try {
            $stats = $service->extractAll(
                webDir: $webDir,
                pythonBin: $python,
                workers: $workers,
                force: $force,
                onlyApplication: $application,
                onlyMjkpId: $mjkpId,
                limit: $limit,
            );
        } catch (Throwable $e) {
            $this->error('Pengekstrakan brif PKM gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Pengekstrakan brif PKM selesai.');
        $this->table(
            ['Metrik', 'Bilangan'],
            [
                ['Permohonan dalam giliran', number_format($stats['total_queued'])],
                ['Berjaya diekstrak', number_format($stats['extracted'])],
                ['  - Daripada fail .docx (XML jadual)', number_format($stats['from_docx'])],
                ['  - Daripada fail .pdf', number_format($stats['from_pdf'])],
                ['  - Daripada fail .doc (warisan)', number_format($stats['from_doc'])],
                ['Tiada teks / imbasan sahaja', number_format($stats['unreadable_or_empty'])],
                ['Tiada fail brif pada cakera', number_format($stats['no_file_on_disk'])],
                ['Ralat bacaan fail', number_format($stats['errors'])],
                ['Komponen pembangunan disimpan', number_format($stats['components_saved'])],
                ['Kemudahan awam & TLK disimpan', number_format($stats['facilities_saved'])],
                ['Ulasan jabatan teknikal disimpan', number_format($stats['technical_reviews_saved'])],
                ['Notis lot berjiran Sek. 21(6) disimpan', number_format($stats['neighbour_notices_saved'])],
                ['Isu & rayuan disimpan', number_format($stats['issues_saved'])],
                ['Syarat perakuan pengarah disimpan', number_format($stats['conditions_saved'])],
                ['Rekod pihak (pemohon/arkitek/pemaju/pemilik) dikemas kini', number_format($stats['parties_enriched'])],
            ],
        );

        return self::SUCCESS;
    }
}
