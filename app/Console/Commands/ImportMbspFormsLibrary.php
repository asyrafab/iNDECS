<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Library\MbspFormsLibraryImportService;
use Illuminate\Console\Command;

final class ImportMbspFormsLibrary extends Command
{
    protected $signature = 'library:import-mbsp-forms
        {--dir= : Direktori sumber yang mengandungi manifest.json (lalai: docs/mbsp-forms)}
        {--index : Indeks teks PDF serta-merta untuk carian AMIRA}';

    protected $description = 'Import borang, senarai semak, garis panduan, piawaian, carta alir dan jadual fi rasmi MBSP ke Perpustakaan Jabatan';

    public function handle(MbspFormsLibraryImportService $importer): int
    {
        $dir = is_string($this->option('dir')) && trim($this->option('dir')) !== ''
            ? trim((string) $this->option('dir'))
            : null;

        $stats = $importer->import($dir, (bool) $this->option('index'));

        $this->info(sprintf(
            'Selesai import borang MBSP: %d baharu, %d sedia ada, %d bukan PDF dilangkau (JPBD=%d, JBANG=%d, JKEJ=%d, JLAND=%d, diindeks=%d).',
            $stats['documents_created'],
            $stats['skipped_existing'],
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
