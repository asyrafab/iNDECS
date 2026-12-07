<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Library\BengkelUrsLibraryImportService;
use Illuminate\Console\Command;

final class ImportBengkelUrsLibrary extends Command
{
    protected $signature = 'library:import-bengkel-urs
        {--dir= : Direktori sumber muat turun Google Drive Bengkel URS (lalai: tools/bengkel-urs/data/drive)}
        {--index : Indeks teks PDF serta-merta untuk carian AMIRA}';

    protected $description = 'Import dokumen rujukan rasmi jabatan daripada Google Drive Bengkel URS ke Perpustakaan Jabatan';

    public function handle(BengkelUrsLibraryImportService $importer): int
    {
        $dir = is_string($this->option('dir')) && trim($this->option('dir')) !== ''
            ? trim((string) $this->option('dir'))
            : null;

        $stats = $importer->import($dir, (bool) $this->option('index'));

        $this->info(sprintf(
            'Selesai import rujukan Bengkel URS: %d baharu, %d sedia ada, %d pendua SHA dilangkau, %d sampel pemohon dikecualikan, %d bukan PDF dilangkau (JPBD=%d, JBANG=%d, JKEJ=%d, JLAND=%d, diindeks=%d).',
            $stats['documents_created'],
            $stats['skipped_existing'],
            $stats['skipped_duplicate_sha'],
            $stats['skipped_excluded_samples'],
            $stats['skipped_non_pdf'],
            $stats['dept_jpbd'],
            $stats['dept_jbang'],
            $stats['dept_jkej'],
            $stats['dept_jland'],
            $stats['versions_indexed'],
        ));

        return self::SUCCESS;
    }
}
