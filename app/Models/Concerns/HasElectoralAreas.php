<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/** Read-only point-in-polygon projection, evaluated in the eager-loaded site query. */
trait HasElectoralAreas
{
    public function scopeWithElectoralAreas(Builder $query): Builder
    {
        $query->addSelect('core.sites.*');
        foreach (['dun', 'parlimen'] as $layer) {
            // Only the fixed layer id is bound; no coordinate or geometry is interpolated into SQL.
            $query->selectRaw("(
                SELECT jsonb_build_object(
                    'snapshot_id', l.active_snapshot_id,
                    'matches', COALESCE((
                        SELECT jsonb_agg(jsonb_build_object('feature_id', f.id, 'name', f.attributes ->> 'name') ORDER BY f.id)
                        FROM core.gis_features f
                        WHERE f.snapshot_id = l.active_snapshot_id
                          AND f.geom && point.geom
                          AND ST_Covers(f.geom, point.geom)
                    ), '[]'::jsonb)
                )
                FROM core.gis_layers l
                JOIN core.gis_layer_snapshots snapshot ON snapshot.id = l.active_snapshot_id AND snapshot.layer_id = l.id AND snapshot.status = 'ready'
                CROSS JOIN LATERAL (
                    SELECT CASE WHEN core.sites.longitude BETWEEN -180 AND 180 AND core.sites.latitude BETWEEN -90 AND 90
                        THEN ST_SetSRID(ST_MakePoint(core.sites.longitude, core.sites.latitude), 4326)
                        ELSE NULL END AS geom
                ) point
                WHERE l.id = ? AND l.kind = 'reference' AND l.is_active = true
            ) AS electoral_{$layer}", [$layer]);
        }

        return $query;
    }

    /** @return array{status: string, name: ?string, candidates: array, snapshot_id: ?int} */
    public function electoralArea(string $layer): array
    {
        if (! in_array($layer, ['dun', 'parlimen'], true)) {
            throw new InvalidArgumentException('Lapisan kawasan pilihan raya tidak sah.');
        }
        $raw = $this->getAttribute('electoral_'.$layer);
        $source = is_string($raw) ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : $raw;
        $matches = $source['matches'] ?? [];
        $status = match (true) {
            $this->latitude === null || $this->longitude === null => 'missing_coordinates',
            (float) $this->latitude < -90 || (float) $this->latitude > 90 || (float) $this->longitude < -180 || (float) $this->longitude > 180 => 'invalid_coordinates',
            ! isset($source['snapshot_id']) => 'layer_unavailable',
            count($matches) > 1 => 'ambiguous',
            count($matches) === 0 => 'no_match',
            blank($matches[0]['name'] ?? null) => 'name_unavailable',
            default => 'matched',
        };

        return ['status' => $status, 'name' => $status === 'matched' ? $matches[0]['name'] : null,
            'candidates' => $matches, 'snapshot_id' => isset($source['snapshot_id']) ? (int) $source['snapshot_id'] : null];
    }

    public function electoralAreaLabel(string $layer): string
    {
        $area = $this->electoralArea($layer);

        return match ($area['status']) {
            'matched' => $area['name'],
            'missing_coordinates' => 'Tiada koordinat tapak',
            'invalid_coordinates' => 'Koordinat tapak tidak sah',
            'layer_unavailable' => 'Lapisan sempadan belum tersedia',
            'no_match' => 'Tiada padanan sempadan',
            'ambiguous' => 'Perlu semakan sempadan: '.implode(' / ', array_map(fn ($candidate) => $candidate['name'] ?: 'Nama tidak direkodkan', $area['candidates'])),
            default => 'Nama kawasan tidak direkodkan',
        };
    }
}
