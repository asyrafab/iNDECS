<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Gis\DrtspZoningImportService;
use Illuminate\Console\Command;
use Throwable;

final class GisImportDrtspZoning extends Command
{
    protected $signature = 'gis:import-drtsp-zoning
        {gdb : Path to the DRTSP2030.gdb directory}
        {--layer='.DrtspZoningImportService::DEFAULT_SOURCE.' : Feature class name inside the FileGDB}';

    protected $description = 'Import lapisan zon Rancangan Tempatan DRTSP 2030 tempatan ke snapshot GIS PostGIS';

    public function handle(DrtspZoningImportService $importer): int
    {
        $gdb = (string) $this->argument('gdb');
        $sourceLayer = (string) $this->option('layer');

        try {
            $result = $importer->importFromFileGdb($gdb, $sourceLayer, fn (string $msg) => $this->info($msg));
            $this->info('DRTSP 2030: '.number_format($result['features']).' poligon zon diimport (snapshot #'.$result['snapshot_id'].').');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
