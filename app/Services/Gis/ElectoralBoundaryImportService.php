<?php

declare(strict_types=1);

namespace App\Services\Gis;

use App\Models\AuditLog;
use App\Models\Gis\GisLayer;
use App\Models\Gis\GisLayerSnapshot;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Import the two owner-supplied boundary collections as one atomic snapshot promotion. */
final class ElectoralBoundaryImportService
{
    public const SOURCES = ['dun' => 'DUN', 'parlimen' => 'PARLIMEN'];

    public function import(array $collections, string $sourceName): array
    {
        foreach (self::SOURCES as $id => $source) {
            $collection = $collections[$id] ?? null;
            if (($collection['type'] ?? '') !== 'FeatureCollection' || ! is_array($collection['features'] ?? null) || $collection['features'] === []) {
                throw new InvalidArgumentException('Lapisan '.$source.' mesti mengandungi koleksi poligon yang tidak kosong.');
            }
        }

        return DB::transaction(function () use ($collections, $sourceName): array {
            $result = [];
            foreach (self::SOURCES as $id => $source) {
                $definition = config('gis.layers.'.$id);
                $layer = GisLayer::query()->firstOrCreate(['id' => $id], array_intersect_key($definition, array_flip(['label', 'kind', 'source_url', 'where_clause', 'is_active', 'sort_order'])));
                $layer = GisLayer::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $previous = $layer->active_snapshot_id;
                $snapshot = GisLayerSnapshot::query()->create(['layer_id' => $id, 'status' => 'importing', 'feature_count' => 0, 'started_at' => now()]);
                foreach ($collections[$id]['features'] as $feature) {
                    if (($feature['type'] ?? '') !== 'Feature' || ! in_array($feature['geometry']['type'] ?? '', ['Polygon', 'MultiPolygon'], true)) {
                        throw new InvalidArgumentException('Geometri '.$source.' mesti Polygon atau MultiPolygon.');
                    }
                    $properties = array_change_key_case((array) ($feature['properties'] ?? []), CASE_LOWER);
                    $name = $properties['name'] ?? null;
                    if (! is_string($name) || trim($name) === '') {
                        throw new InvalidArgumentException('Nama kawasan '.$source.' tidak direkodkan.');
                    }
                    $attributes = ['name' => $name, 'area_sqkm' => $properties['area_measure_sqkm'] ?? null, 'globalid' => $properties['globalid'] ?? null];
                    $inserted = DB::selectOne(
                        'INSERT INTO core.gis_features (snapshot_id, geom, geom_web, attributes)
                         SELECT ?, g, ST_Transform(g, 3857), ?::jsonb
                         FROM (SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Force2D(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326))), 3)) AS g) repaired
                         WHERE NOT ST_IsEmpty(g) AND ST_IsValid(g)
                           AND ST_CoveredBy(g, ST_MakeEnvelope(?, ?, ?, ?, 4326))
                         RETURNING id',
                        [$snapshot->id, json_encode($attributes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), json_encode($feature['geometry'], JSON_THROW_ON_ERROR), ...config('gis.region_bbox')],
                    );
                    if ($inserted === null) {
                        throw new InvalidArgumentException('Poligon '.$source.' kosong, tidak sah atau di luar kawasan MBSP. Import dibatalkan.');
                    }
                }
                $count = count($collections[$id]['features']);
                $snapshot->forceFill(['status' => 'ready', 'feature_count' => $count, 'finished_at' => now()])->save();
                $layer->forceFill(['source_url' => 'local://'.$sourceName.'/'.$source, 'active_snapshot_id' => $snapshot->id])->save();
                if ($previous !== null) {
                    GisLayerSnapshot::query()->whereKey($previous)->where('status', 'ready')->update(['status' => 'superseded']);
                }
                AuditLog::query()->create(['auditable_type' => GisLayer::class, 'auditable_id' => $id, 'event' => 'gis_local_boundaries_imported',
                    'before_values' => ['active_snapshot_id' => $previous],
                    'after_values' => ['active_snapshot_id' => $snapshot->id, 'feature_count' => $count, 'source' => $layer->source_url]]);
                $result[$id] = ['snapshot_id' => $snapshot->id, 'features' => $count];
            }

            return $result;
        });
    }
}
