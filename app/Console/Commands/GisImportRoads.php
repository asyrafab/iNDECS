<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Gis\GisLayer;
use App\Models\Gis\GisLayerSnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class GisImportRoads extends Command
{
    protected $signature = 'gis:import-roads {gdb : Path to FileGDB directory} {--layer=JALAN : Feature class name inside the FileGDB}';

    protected $description = 'Import a local FileGDB road layer into the GIS vector-tile store (layer id: roads).';

    public function handle(): int
    {
        $gdb = (string) $this->argument('gdb');
        $sourceLayer = (string) $this->option('layer');

        if (! is_dir($gdb) && ! is_file($gdb)) {
            $this->error("Fail/folder FileGDB tidak ditemui: {$gdb}");

            return self::FAILURE;
        }

        $layer = GisLayer::query()->updateOrCreate(
            ['id' => 'roads'],
            [
                'label' => 'Jalan',
                'kind' => 'reference',
                'source_url' => 'local://'.basename($gdb).'/'.$sourceLayer,
                'where_clause' => '1=1',
                'is_active' => true,
                'sort_order' => 15,
            ],
        );

        $snapshot = GisLayerSnapshot::query()->create([
            'layer_id' => $layer->id,
            'status' => 'importing',
            'feature_count' => 0,
            'started_at' => now(),
        ]);

        $staging = 'core.gis_import_roads_'.$snapshot->id;
        $script = tempnam(sys_get_temp_dir(), 'gis_roads_');
        if ($script === false) {
            $snapshot->forceFill(['status' => 'failed', 'error' => 'Fail sementara tidak dapat dicipta.', 'finished_at' => now()])->save();
            $this->error('Fail sementara tidak dapat dicipta.');

            return self::FAILURE;
        }

        try {
            $this->info("Mengeksport {$sourceLayer} daripada {$gdb}...");
            $this->runProcess([
                (string) config('gis.ogr2ogr'),
                '-f', 'PGDUMP',
                $script,
                $gdb,
                $sourceLayer,
                '-nln', $staging,
                '-nlt', 'PROMOTE_TO_MULTI',
                '-lco', 'GEOMETRY_NAME=geom',
                '-lco', 'SCHEMA=core',
                '-lco', 'CREATE_SCHEMA=OFF',
                '-lco', 'DROP_TABLE=IF_EXISTS',
                '-lco', 'SPATIAL_INDEX=NONE',
                '-t_srs', 'EPSG:4326',
                '-overwrite',
            ], [], 'ogr2ogr');

            $conn = config('database.connections.pgsql');
            $this->info('Memuatkan ke jadual sementara PostgreSQL...');
            $this->runProcess([
                $this->psql(),
                '-X', '-q',
                '-v', 'ON_ERROR_STOP=1',
                '-h', (string) $conn['host'],
                '-p', (string) $conn['port'],
                '-U', (string) $conn['username'],
                '-d', (string) $conn['database'],
                '-f', $script,
            ], ['PGPASSWORD' => (string) $conn['password']], 'psql');

            $this->info('Memindahkan ke core.gis_features & mengaktifkan snapshot...');
            $count = DB::transaction(function () use ($layer, $snapshot, $staging): int {
                $locked = GisLayer::query()->whereKey($layer->id)->lockForUpdate()->firstOrFail();

                DB::insert(
                    "INSERT INTO core.gis_features (snapshot_id, geom, geom_web, attributes)
                     SELECT ?, g, ST_Transform(g, 3857), attrs
                     FROM (
                         SELECT ST_Force2D(ST_MakeValid(s.geom)) AS g, to_jsonb(s) - 'geom' - 'ogc_fid' AS attrs
                         FROM {$staging} s
                         WHERE s.geom IS NOT NULL
                     ) t
                     WHERE g IS NOT NULL AND NOT ST_IsEmpty(g)",
                    [$snapshot->id],
                );
                DB::statement("DROP TABLE IF EXISTS {$staging}");

                $inserted = (int) DB::table('core.gis_features')->where('snapshot_id', $snapshot->id)->count();
                if ($inserted === 0) {
                    throw new RuntimeException('Tiada rekod geometri jalan yang sah ditemui.');
                }

                $previousId = $locked->active_snapshot_id;
                $snapshot->forceFill(['status' => 'ready', 'feature_count' => $inserted, 'finished_at' => now()])->save();
                $locked->forceFill(['active_snapshot_id' => $snapshot->id])->save();
                if ($previousId !== null && $previousId !== $snapshot->id) {
                    GisLayerSnapshot::query()->whereKey($previousId)->where('status', 'ready')->update(['status' => 'superseded']);
                }

                return $inserted;
            });

            $this->info("Siap! {$count} segmen jalan diimport (snapshot #{$snapshot->id}).");

            return self::SUCCESS;
        } catch (Throwable $e) {
            DB::statement("DROP TABLE IF EXISTS {$staging}");
            $snapshot->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()])->save();
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            @unlink($script);
        }
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function runProcess(array $command, array $env, string $name): void
    {
        $process = new Process($command, base_path(), $env, null, 1800);
        $process->run();

        if (! $process->isSuccessful()) {
            $output = trim($process->getErrorOutput() ?: $process->getOutput());

            throw new RuntimeException($name.' gagal: '.mb_substr($output, 0, 2000));
        }
    }

    private function psql(): string
    {
        $ogr = (string) config('gis.ogr2ogr');
        foreach (['psql.exe', 'psql'] as $name) {
            $candidate = dirname($ogr).DIRECTORY_SEPARATOR.$name;
            if (dirname($ogr) !== '.' && is_file($candidate)) {
                return $candidate;
            }
        }

        return 'psql';
    }
}
