<?php

declare(strict_types=1);

namespace App\Services\Gis;

use App\Models\AuditLog;
use App\Models\Gis\GisLayer;
use App\Models\Gis\GisLayerSnapshot;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Import the local DRTSP 2030 FileGDB zoning feature class into core.gis_features
 * as an atomic snapshot promotion for reference layer 'drtsp2030' (ADR-423).
 */
final class DrtspZoningImportService
{
    public const LAYER_ID = 'drtsp2030';

    public const DEFAULT_SOURCE = 'DD3210_Zoning_Local_Plan_Draft_Jun2026EDITED_ExportFeatures';

    public const SELECT_FIELDS = 'UPI,gtn1,gtn2,gtn3,kod_gtn,status,nama,no_lot,luas_h,daerah_id,mukim_id,seksyen_id,parlim_id,dun_id,nama_rt,nama_bp,bp_id,nama_bpk,bpk_id,kaw_plinth,had_tinggi,kwln_khas,kod_densit,mak_densit,densiti,mak_nisb_p,nisb_plot,legend';

    private const TEXT_KEYS = [
        'legend', 'kod_gtn', 'gtn1', 'gtn2', 'gtn3', 'status', 'nama', 'no_lot', 'upi',
        'nama_rt', 'nama_bp', 'bp_id', 'nama_bpk',
        'kaw_plinth', 'had_tinggi', 'kwln_khas',
        'daerah_id', 'mukim_id', 'seksyen_id', 'parlim_id', 'dun_id',
    ];

    private const POSITIVE_INT_KEYS = ['bpk_id', 'densiti', 'mak_densit', 'nisb_plot', 'mak_nisb_p'];

    /**
     * @param  callable(string): void|null  $progress
     * @return array{snapshot_id: int, features: int}
     */
    public function importFromFileGdb(string $gdb, string $sourceLayer = self::DEFAULT_SOURCE, ?callable $progress = null): array
    {
        $resolved = realpath($gdb);
        if ($resolved === false || ! is_dir($resolved)) {
            throw new InvalidArgumentException("Folder FileGDB tidak ditemui: {$gdb}");
        }
        if (! preg_match('/^[A-Za-z0-9_]+$/', $sourceLayer)) {
            throw new InvalidArgumentException('Nama feature class FileGDB tidak sah.');
        }

        $sourceName = basename($resolved);
        $layer = $this->ensureLayer($sourceName, $sourceLayer);
        $snapshot = GisLayerSnapshot::query()->create([
            'layer_id' => $layer->id,
            'status' => 'importing',
            'feature_count' => 0,
            'started_at' => now(),
        ]);

        $staging = 'core.gis_import_drtsp_'.$snapshot->id;
        $script = tempnam(sys_get_temp_dir(), 'gis_drtsp_');
        if ($script === false) {
            $snapshot->forceFill(['status' => 'failed', 'error' => 'Fail sementara tidak dapat dicipta.', 'finished_at' => now()])->save();

            throw new RuntimeException('Fail sementara tidak dapat dicipta.');
        }

        try {
            if ($progress !== null) {
                $progress("Mengeksport {$sourceLayer} daripada {$sourceName} melalui ogr2ogr...");
            }
            $this->runProcess([
                (string) config('gis.ogr2ogr'),
                '--config', 'OGR_ORGANIZE_POLYGONS', 'SKIP',
                '-f', 'PGDUMP',
                $script,
                $resolved,
                $sourceLayer,
                '-nln', $staging,
                '-dim', 'XY',
                '-nlt', 'PROMOTE_TO_MULTI',
                '-select', self::SELECT_FIELDS,
                '-lco', 'GEOMETRY_NAME=geom',
                '-lco', 'SCHEMA=core',
                '-lco', 'CREATE_SCHEMA=OFF',
                '-lco', 'DROP_TABLE=IF_EXISTS',
                '-lco', 'SPATIAL_INDEX=NONE',
                '-t_srs', 'EPSG:4326',
                '-overwrite',
            ], [], 'ogr2ogr');

            $conn = config('database.connections.pgsql');
            if ($progress !== null) {
                $progress('Memuatkan ke jadual sementara PostgreSQL...');
            }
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

            if ($progress !== null) {
                $progress('Membaik pulih geometri, memindahkan ke core.gis_features & mengaktifkan snapshot...');
            }

            $count = $this->promoteStaging($layer, $snapshot, $staging, $sourceName, $sourceLayer);
            $this->pruneOldSnapshots($layer->id);

            return ['snapshot_id' => $snapshot->id, 'features' => $count];
        } catch (Throwable $e) {
            DB::statement("DROP TABLE IF EXISTS {$staging}");
            $snapshot->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()])->save();

            throw $e;
        } finally {
            @unlink($script);
        }
    }

    /**
     * Deterministic GeoJSON FeatureCollection import for automated verification and small fixtures.
     *
     * @param  array<string, mixed>  $collection
     * @return array{snapshot_id: int, features: int}
     */
    public function importFeatureCollection(array $collection, string $sourceName = 'DRTSP2030.gdb', string $sourceLayer = self::DEFAULT_SOURCE): array
    {
        if (($collection['type'] ?? '') !== 'FeatureCollection' || ! is_array($collection['features'] ?? null) || $collection['features'] === []) {
            throw new InvalidArgumentException('Lapisan DRTSP 2030 mesti mengandungi koleksi poligon yang tidak kosong.');
        }

        $result = DB::transaction(function () use ($collection, $sourceName, $sourceLayer): array {
            $this->ensureLayer($sourceName, $sourceLayer);
            $layer = GisLayer::query()->whereKey(self::LAYER_ID)->lockForUpdate()->firstOrFail();
            $previous = $layer->active_snapshot_id;
            $snapshot = GisLayerSnapshot::query()->create([
                'layer_id' => self::LAYER_ID,
                'status' => 'importing',
                'feature_count' => 0,
                'started_at' => now(),
            ]);

            $bbox = array_map('floatval', (array) config('gis.region_bbox'));

            foreach ($collection['features'] as $feature) {
                if (($feature['type'] ?? '') !== 'Feature' || ! in_array($feature['geometry']['type'] ?? '', ['Polygon', 'MultiPolygon'], true)) {
                    throw new InvalidArgumentException('Geometri DRTSP 2030 mesti Polygon atau MultiPolygon.');
                }

                $attributes = $this->sanitiseAttributes((array) ($feature['properties'] ?? []));
                $inserted = DB::selectOne(
                    'INSERT INTO core.gis_features (snapshot_id, geom, geom_web, attributes)
                     SELECT ?, g, ST_Transform(g, 3857), ?::jsonb
                     FROM (SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Force2D(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326))), 3)) AS g) repaired
                     WHERE g IS NOT NULL AND NOT ST_IsEmpty(g) AND ST_IsValid(g)
                       AND ST_CoveredBy(g, ST_MakeEnvelope(?, ?, ?, ?, 4326))
                     RETURNING id',
                    [
                        $snapshot->id,
                        json_encode($attributes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        json_encode($feature['geometry'], JSON_THROW_ON_ERROR),
                        ...$bbox,
                    ],
                );
                if ($inserted === null) {
                    throw new InvalidArgumentException('Poligon DRTSP 2030 kosong, tidak sah atau di luar kawasan MBSP. Import dibatalkan.');
                }
            }

            $count = count($collection['features']);
            $sourceUrl = 'local://'.$sourceName.'/'.$sourceLayer;
            $snapshot->forceFill(['status' => 'ready', 'feature_count' => $count, 'finished_at' => now()])->save();
            $layer->forceFill(['source_url' => $sourceUrl, 'active_snapshot_id' => $snapshot->id])->save();
            if ($previous !== null && $previous !== $snapshot->id) {
                GisLayerSnapshot::query()->whereKey($previous)->where('status', 'ready')->update(['status' => 'superseded']);
            }

            AuditLog::query()->create([
                'auditable_type' => GisLayer::class,
                'auditable_id' => self::LAYER_ID,
                'event' => 'gis_local_zoning_imported',
                'before_values' => ['active_snapshot_id' => $previous],
                'after_values' => ['active_snapshot_id' => $snapshot->id, 'feature_count' => $count, 'source' => $sourceUrl],
            ]);

            return ['snapshot_id' => $snapshot->id, 'features' => $count];
        });

        $this->pruneOldSnapshots(self::LAYER_ID);

        return $result;
    }

    private function ensureLayer(string $sourceName, string $sourceLayer): GisLayer
    {
        $definition = (array) config('gis.layers.'.self::LAYER_ID, []);

        return GisLayer::query()->firstOrCreate(
            ['id' => self::LAYER_ID],
            [
                'label' => $definition['label'] ?? 'Zon DRTSP 2030',
                'kind' => $definition['kind'] ?? 'reference',
                'source_url' => 'local://'.$sourceName.'/'.$sourceLayer,
                'where_clause' => $definition['where_clause'] ?? '1=1',
                'is_active' => $definition['is_active'] ?? true,
                'sort_order' => $definition['sort_order'] ?? 22,
            ],
        );
    }

    private function promoteStaging(GisLayer $layer, GisLayerSnapshot $snapshot, string $staging, string $sourceName, string $sourceLayer): int
    {
        return DB::transaction(function () use ($layer, $snapshot, $staging, $sourceName, $sourceLayer): int {
            $locked = GisLayer::query()->whereKey($layer->id)->lockForUpdate()->firstOrFail();
            $bbox = array_map('floatval', (array) config('gis.region_bbox'));

            DB::insert(
                "INSERT INTO core.gis_features (snapshot_id, geom, geom_web, attributes)
                 SELECT ?, g, ST_Transform(g, 3857), attrs
                 FROM (
                     SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Force2D(s.geom)), 3)) AS g,
                            jsonb_strip_nulls(jsonb_build_object(
                                'legend', NULLIF(BTRIM(s.legend::text), ''),
                                'kod_gtn', NULLIF(BTRIM(s.kod_gtn::text), ''),
                                'gtn1', NULLIF(BTRIM(s.gtn1::text), ''),
                                'gtn2', NULLIF(BTRIM(s.gtn2::text), ''),
                                'gtn3', NULLIF(BTRIM(s.gtn3::text), ''),
                                'status', NULLIF(BTRIM(s.status::text), ''),
                                'nama', NULLIF(BTRIM(s.nama::text), ''),
                                'no_lot', NULLIF(BTRIM(s.no_lot::text), ''),
                                'upi', NULLIF(BTRIM(s.upi::text), ''),
                                'luas_h', CASE WHEN s.luas_h IS NOT NULL AND s.luas_h > 0 THEN ROUND(s.luas_h::numeric, 6) ELSE NULL END,
                                'nama_rt', NULLIF(BTRIM(s.nama_rt::text), ''),
                                'nama_bp', NULLIF(BTRIM(s.nama_bp::text), ''),
                                'bp_id', NULLIF(BTRIM(s.bp_id::text), ''),
                                'nama_bpk', NULLIF(BTRIM(s.nama_bpk::text), ''),
                                'bpk_id', CASE WHEN s.bpk_id IS NOT NULL AND s.bpk_id > 0 THEN s.bpk_id::int ELSE NULL END,
                                'kod_densit', NULLIF(NULLIF(BTRIM(s.kod_densit::text), ''), '0'),
                                'densiti', CASE WHEN s.densiti IS NOT NULL AND s.densiti > 0 THEN s.densiti::int ELSE NULL END,
                                'mak_densit', CASE WHEN s.mak_densit IS NOT NULL AND s.mak_densit > 0 THEN s.mak_densit::int ELSE NULL END,
                                'nisb_plot', CASE WHEN s.nisb_plot IS NOT NULL AND s.nisb_plot > 0 THEN s.nisb_plot::int ELSE NULL END,
                                'mak_nisb_p', CASE WHEN s.mak_nisb_p IS NOT NULL AND s.mak_nisb_p > 0 THEN s.mak_nisb_p::int ELSE NULL END,
                                'kaw_plinth', NULLIF(BTRIM(s.kaw_plinth::text), ''),
                                'had_tinggi', NULLIF(BTRIM(s.had_tinggi::text), ''),
                                'kwln_khas', NULLIF(BTRIM(s.kwln_khas::text), ''),
                                'daerah_id', NULLIF(BTRIM(s.daerah_id::text), ''),
                                'mukim_id', NULLIF(BTRIM(s.mukim_id::text), ''),
                                'seksyen_id', NULLIF(BTRIM(s.seksyen_id::text), ''),
                                'parlim_id', NULLIF(BTRIM(s.parlim_id::text), ''),
                                'dun_id', NULLIF(BTRIM(s.dun_id::text), '')
                            )) AS attrs
                     FROM {$staging} s
                     WHERE s.geom IS NOT NULL
                 ) t
                 WHERE g IS NOT NULL AND NOT ST_IsEmpty(g)
                   AND g && ST_MakeEnvelope(?, ?, ?, ?, 4326)
                   AND ST_Intersects(g, ST_MakeEnvelope(?, ?, ?, ?, 4326))",
                [$snapshot->id, ...$bbox, ...$bbox],
            );
            DB::statement("DROP TABLE IF EXISTS {$staging}");

            $inserted = (int) DB::table('core.gis_features')->where('snapshot_id', $snapshot->id)->count();
            if ($inserted === 0) {
                throw new RuntimeException('Tiada rekod geometri zon DRTSP 2030 yang sah ditemui.');
            }

            $previousId = $locked->active_snapshot_id;
            $sourceUrl = 'local://'.$sourceName.'/'.$sourceLayer;
            $snapshot->forceFill(['status' => 'ready', 'feature_count' => $inserted, 'finished_at' => now()])->save();
            $locked->forceFill(['source_url' => $sourceUrl, 'active_snapshot_id' => $snapshot->id])->save();
            if ($previousId !== null && $previousId !== $snapshot->id) {
                GisLayerSnapshot::query()->whereKey($previousId)->where('status', 'ready')->update(['status' => 'superseded']);
            }

            AuditLog::query()->create([
                'auditable_type' => GisLayer::class,
                'auditable_id' => $locked->id,
                'event' => 'gis_local_zoning_imported',
                'before_values' => ['active_snapshot_id' => $previousId],
                'after_values' => ['active_snapshot_id' => $snapshot->id, 'feature_count' => $inserted, 'source' => $sourceUrl],
            ]);

            return $inserted;
        });
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, int|float|string>
     */
    private function sanitiseAttributes(array $raw): array
    {
        $props = array_change_key_case($raw, CASE_LOWER);
        $clean = [];

        foreach (self::TEXT_KEYS as $key) {
            $val = $props[$key] ?? null;
            if (is_string($val) || is_numeric($val)) {
                $trimmed = trim((string) $val);
                if ($trimmed !== '') {
                    $clean[$key] = $trimmed;
                }
            }
        }

        $kodDensit = isset($props['kod_densit']) ? trim((string) $props['kod_densit']) : '';
        if ($kodDensit !== '' && $kodDensit !== '0') {
            $clean['kod_densit'] = $kodDensit;
        }

        if (isset($props['luas_h']) && is_numeric($props['luas_h']) && (float) $props['luas_h'] > 0) {
            $clean['luas_h'] = round((float) $props['luas_h'], 6);
        }

        foreach (self::POSITIVE_INT_KEYS as $key) {
            if (isset($props[$key]) && is_numeric($props[$key]) && (int) $props[$key] > 0) {
                $clean[$key] = (int) $props[$key];
            }
        }

        return $clean;
    }

    private function pruneOldSnapshots(string $layerId): void
    {
        $keepIds = GisLayerSnapshot::query()
            ->where('layer_id', $layerId)
            ->where('status', 'superseded')
            ->orderByDesc('id')
            ->limit(2)
            ->pluck('id')
            ->all();

        $staleIds = GisLayerSnapshot::query()
            ->where('layer_id', $layerId)
            ->where('status', 'superseded')
            ->when($keepIds !== [], fn ($q) => $q->whereNotIn('id', $keepIds))
            ->pluck('id')
            ->all();

        if ($staleIds !== []) {
            DB::table('core.gis_features')->whereIn('snapshot_id', $staleIds)
                ->whereNotIn('snapshot_id', DB::table('core.osc_agenda_gis_snapshots')->select('snapshot_id'))->delete();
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
