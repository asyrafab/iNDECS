<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Gis\ElectoralBoundaryImportService;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class GisImportElectoralBoundaries extends Command
{
    protected $signature = 'gis:import-electoral-boundaries {gdb : Path to the FileGDB directory containing DUN and PARLIMEN}';

    protected $description = 'Import sempadan DUN dan Parlimen tempatan ke snapshot GIS PostGIS';

    public function handle(ElectoralBoundaryImportService $importer): int
    {
        $gdb = realpath((string) $this->argument('gdb'));
        if ($gdb === false || ! is_dir($gdb)) {
            $this->error('Folder FileGDB tidak ditemui. Nyatakan folder .gdb yang mengandungi DUN dan PARLIMEN.');

            return self::FAILURE;
        }
        try {
            $collections = [];
            foreach (ElectoralBoundaryImportService::SOURCES as $id => $source) {
                $process = new Process([(string) config('gis.ogr2ogr'), '-f', 'GeoJSON', '/vsistdout/', $gdb, $source,
                    '-select', 'Name,Area_Measure_SQKM,GlobalID', '-dim', 'XY', '-t_srs', 'EPSG:4326', '-nlt', 'MULTIPOLYGON'], base_path(), null, null, 300);
                $process->run();
                if (! $process->isSuccessful()) {
                    throw new RuntimeException('Eksport '.$source.' gagal: '.mb_substr(trim($process->getErrorOutput()), 0, 1000));
                }
                $collections[$id] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            $result = $importer->import($collections, basename($gdb));
            foreach ($result as $id => $layer) {
                $this->info(strtoupper($id).': '.$layer['features'].' kawasan diimport (snapshot #'.$layer['snapshot_id'].').');
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
