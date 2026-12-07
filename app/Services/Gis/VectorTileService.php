<?php

declare(strict_types=1);

namespace App\Services\Gis;

use App\Models\Gis\GisLayer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class VectorTileService
{
    public const MIN_ZOOM = 12;

    public const MIN_ELECTORAL_ZOOM = 9;

    public const MAX_ZOOM = 22;

    private const EXTENT = 4096;

    private const BUFFER = 64;

    public static function supportsCoordinates(string $layerId, int $z, int $x, int $y): bool
    {
        $minimumZoom = in_array($layerId, ['dun', 'parlimen'], true) ? self::MIN_ELECTORAL_ZOOM : self::MIN_ZOOM;

        return $z >= $minimumZoom && $z <= self::MAX_ZOOM && $x >= 0 && $y >= 0 && $x < 2 ** $z && $y < 2 ** $z;
    }

    /** Returns the Mapbox Vector Tile (possibly empty) for the layer's active snapshot. */
    public function tile(GisLayer $layer, int $z, int $x, int $y): string
    {
        if ($layer->active_snapshot_id === null) {
            return '';
        }

        return $this->snapshotTile($layer->id, $layer->active_snapshot_id, config('gis.layers.'.$layer->id.'.properties', []), $z, $x, $y);
    }

    /** @param list<string> $properties */
    public function snapshotTile(string $layerId, int $snapshotId, array $properties, int $z, int $x, int $y): string
    {
        $bindings = [];
        $columns = '';
        foreach ($properties as $key) {
            if (! is_string($key) || ! preg_match('/^[a-z0-9_]+$/D', $key)) {
                throw new InvalidArgumentException('Kunci sifat lapisan GIS tidak sah.');
            }
            $columns .= ', f.attributes ->> ?::text AS "'.$key.'"';
            $bindings[] = $key;
        }

        if ($layerId === 'lots') {
            $sql = 'WITH env AS (
                        SELECT ST_TileEnvelope(?::int, ?::int, ?::int) AS b
                    ),
                    polys AS (
                        SELECT ST_AsMVTGeom(f.geom_web, env.b, '.self::EXTENT.', '.self::BUFFER.', true) AS geom'.$columns.'
                        FROM core.gis_features f, env
                        WHERE f.snapshot_id = ?::bigint
                          AND f.geom_web && env.b
                    ),
                    labels AS (
                        SELECT ST_AsMVTGeom(s.pt, env.b, '.self::EXTENT.", 0, false) AS geom, s.lot_text AS lot
                        FROM (
                            SELECT ST_PointOnSurface(f.geom_web) AS pt, NULLIF(BTRIM(f.attributes ->> 'lot'), '') AS lot_text
                            FROM core.gis_features f, env
                            WHERE f.snapshot_id = ?::bigint
                              AND f.geom_web && env.b
                        ) s, env
                        WHERE s.lot_text IS NOT NULL
                          AND ST_Covers(env.b, s.pt)
                    )
                    SELECT COALESCE((SELECT ST_AsMVT(q, ?::text, ".self::EXTENT.", 'geom') FROM polys q WHERE q.geom IS NOT NULL), ''::bytea)
                        || COALESCE((SELECT ST_AsMVT(l, 'lots_labels', ".self::EXTENT.", 'geom') FROM labels l WHERE l.geom IS NOT NULL), ''::bytea) AS tile";

            $params = [$z, $x, $y, ...$bindings, $snapshotId, $snapshotId, $layerId];
        } else {
            // Tile boundary linework rather than clipped polygon outlines, avoiding artificial lines at tile edges.
            $geometry = in_array($layerId, ['dun', 'parlimen'], true) ? 'ST_Boundary(f.geom_web)' : 'f.geom_web';
            $sql = 'SELECT ST_AsMVT(q, ?::text, '.self::EXTENT.", 'geom') AS tile FROM (
                SELECT ST_AsMVTGeom(".$geometry.', ST_TileEnvelope(?::int, ?::int, ?::int), '.self::EXTENT.', '.self::BUFFER.', true) AS geom'.$columns.'
                FROM core.gis_features f
                WHERE f.snapshot_id = ?::bigint
                  AND f.geom_web && ST_TileEnvelope(?::int, ?::int, ?::int)
            ) q WHERE q.geom IS NOT NULL';

            // Placeholder order in the text: MVT layer name, envelope z/x/y, property keys, snapshot, envelope z/x/y.
            $params = [$layerId, $z, $x, $y, ...$bindings, $snapshotId, $z, $x, $y];
        }

        $row = DB::selectOne($sql, $params);
        $tile = $row->tile ?? '';
        if (is_resource($tile)) {
            $tile = stream_get_contents($tile);
        }

        return $tile === false || $tile === null ? '' : $tile;
    }
}
