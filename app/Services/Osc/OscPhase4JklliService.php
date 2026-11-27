<?php

declare(strict_types=1);

namespace App\Services\Osc;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

final class OscPhase4JklliService
{
    public const CATEGORY_LABELS = [
        'aliran_lalulintas' => 'Aliran Lalu Lintas & Persimpangan',
        'had_berat_kenderaan' => 'Had Berat & Laluan Kenderaan Berat',
        'naiktaraf_jalan_parit' => 'Naik Taraf Jalan, Jambatan & Parit Monsun',
        'tlk_berkupon_petak' => 'Petak Letak Kereta Berkupon & Hentian',
        'penutupan_jalan_utiliti' => 'Penutupan Jalan & Korekan Utiliti (TMP)',
        'lain_lain_infrastruktur' => 'Infrastruktur Kejuruteraan Awam',
    ];

    /**
     * Import JKLLI traffic & infrastructure decisions idempotently and geolocate them
     * against core.gis_features (layer 'roads') and site centroids.
     *
     * @return array<string, int>
     */
    public function importAndGeolocate(?string $jklliDir = null): array
    {
        $dir = rtrim($jklliDir ?? base_path('output/jklli-kejuruteraan'), '\\/');
        $decisionsPath = $dir.DIRECTORY_SEPARATOR.'phase4_decisions.jsonl';

        if (! is_file($decisionsPath)) {
            throw new RuntimeException("Fail ekstraksi JKLLI tidak ditemui: {$decisionsPath}");
        }

        $now = now();
        $rows = $this->readJsonl($decisionsPath);
        $roadIndex = $this->buildRoadCentroidIndex();
        $tamanIndex = $this->buildTamanCentroidIndex();
        $districtCentroids = [
            'Seberang Perai Utara' => [5.5050000, 100.4350000],
            'Seberang Perai Tengah' => [5.3650000, 100.4450000],
            'Seberang Perai Selatan' => [5.2150000, 100.4750000],
        ];

        $existingByKey = DB::table('kejuruteraan.traffic_infrastructure_decisions')
            ->pluck('id', 'canonical_key')
            ->all();

        $stats = [
            'decisions_processed' => count($rows),
            'created' => 0,
            'updated' => 0,
            'geolocated_by_paper_coords' => 0,
            'geolocated_by_gis_road' => 0,
            'geolocated_by_taman' => 0,
            'geolocated_by_district' => 0,
        ];

        foreach (array_chunk($rows, 150) as $chunk) {
            DB::transaction(function () use (
                $chunk,
                &$existingByKey,
                $roadIndex,
                $tamanIndex,
                $districtCentroids,
                $now,
                &$stats,
            ): void {
                foreach ($chunk as $r) {
                    $cKey = Str::limit(trim((string) ($r['canonical_key'] ?? '')), 160, '');
                    $title = trim((string) ($r['title'] ?? ''));
                    if ($cKey === '' || $title === '') {
                        continue;
                    }

                    [$lat, $lon, $geoMethod] = $this->resolveCoordinates($r, $roadIndex, $tamanIndex, $districtCentroids);
                    if ($geoMethod === 'paper_coords') {
                        $stats['geolocated_by_paper_coords']++;
                    } elseif ($geoMethod === 'gis_road') {
                        $stats['geolocated_by_gis_road']++;
                    } elseif ($geoMethod === 'taman_centroid') {
                        $stats['geolocated_by_taman']++;
                    } elseif ($geoMethod === 'district_centroid') {
                        $stats['geolocated_by_district']++;
                    }

                    $payload = [
                        'paper_number' => $this->limitStr($r['paper_number'] ?? null, 80),
                        'file_reference' => $this->limitStr($r['file_reference'] ?? null, 140),
                        'meeting_number' => $this->limitStr($r['meeting_number'] ?? null, 40),
                        'decision_date' => ! empty($r['decision_date']) ? $r['decision_date'] : null,
                        'category' => $this->limitStr($r['category'] ?? 'lain_lain_infrastruktur', 60) ?? 'lain_lain_infrastruktur',
                        'title' => $title,
                        'road_name' => $this->limitStr($r['road_name'] ?? null, 160),
                        'road_names' => json_encode(is_array($r['road_names'] ?? null) ? $r['road_names'] : [], JSON_UNESCAPED_UNICODE),
                        'taman_or_precinct' => $this->limitStr($r['taman_or_precinct'] ?? null, 160),
                        'mukim' => $this->limitStr($r['mukim'] ?? null, 80),
                        'district' => $this->limitStr($r['district'] ?? null, 60),
                        'applicant_or_agency' => $this->limitStr($r['applicant_or_agency'] ?? null, 255),
                        'decision_code' => $this->limitStr($r['decision_code'] ?? 'MAKLUMAN', 40) ?? 'MAKLUMAN',
                        'summary_text' => ! empty($r['summary_text']) ? (string) $r['summary_text'] : null,
                        'decision_text' => ! empty($r['decision_text']) ? (string) $r['decision_text'] : null,
                        'latitude' => $lat,
                        'longitude' => $lon,
                        'geocode_method' => $geoMethod,
                        'local_attachment_path' => $this->limitStr($r['local_attachment_path'] ?? null, 255),
                        'attachment_sha256' => $this->limitStr($r['sha256'] ?? null, 64),
                        'source_table' => $this->limitStr($r['source_table'] ?? null, 30),
                        'source_id' => isset($r['source_id']) ? (int) $r['source_id'] : null,
                        'updated_at' => $now,
                    ];

                    if (isset($existingByKey[$cKey])) {
                        $id = $existingByKey[$cKey];
                        DB::table('kejuruteraan.traffic_infrastructure_decisions')
                            ->where('id', $id)
                            ->update($payload);
                        $stats['updated']++;
                    } else {
                        $id = (string) Str::ulid();
                        DB::table('kejuruteraan.traffic_infrastructure_decisions')->insert([
                            'id' => $id,
                            'canonical_key' => $cKey,
                            ...$payload,
                            'created_at' => $now,
                        ]);
                        $existingByKey[$cKey] = $id;
                        $stats['created']++;
                    }

                    if ($lat !== null && $lon !== null) {
                        DB::statement(
                            'UPDATE kejuruteraan.traffic_infrastructure_decisions
                             SET location = ST_SetSRID(ST_MakePoint(?, ?), 4326)
                             WHERE id = ?',
                            [$lon, $lat, $id],
                        );
                    }
                }
            });
        }

        return $stats;
    }

    /**
     * Retrieve nearby (<= 600 m) or street-matched JKLLI decisions for an Engineering site.
     *
     * @return Collection<int, object>
     */
    public function nearbyDecisionsForSite(?object $site, int $limit = 6): Collection
    {
        if ($site === null || ! Schema::hasTable('kejuruteraan.traffic_infrastructure_decisions')) {
            return collect();
        }

        $lat = $site->latitude !== null ? (float) $site->latitude : null;
        $lon = $site->longitude !== null ? (float) $site->longitude : null;
        $addr = trim((string) ($site->development_address ?? ''));

        $matchedRoadName = null;
        if ($addr !== '' && preg_match('/\b((?:Jalan|Lorong|Persiaran|Lebuh|Lebuhraya|Lintang)\s+[A-Za-z0-9 \'\-]{3,45}?)(?=,|\.|Mukim|Seberang|\d{5}|$)/iu', $addr, $m)) {
            $matchedRoadName = trim($m[1]);
        }

        if ($lat !== null && $lon !== null && $lat >= 5.0 && $lon >= 100.0) {
            return DB::table('kejuruteraan.traffic_infrastructure_decisions')
                ->where(function ($q) use ($lon, $lat, $matchedRoadName): void {
                    $q->whereRaw(
                        'location IS NOT NULL AND geocode_method IN (?, ?) AND ST_DWithin(location::geography, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, 600)',
                        ['paper_coords', 'gis_road', $lon, $lat],
                    );
                    if ($matchedRoadName !== null) {
                        $q->orWhere('road_name', 'ilike', $matchedRoadName);
                    }
                })
                ->selectRaw(
                    'id, paper_number, file_reference, meeting_number, decision_date, category, title, road_name, taman_or_precinct, decision_code, decision_text, summary_text,
                     CASE WHEN location IS NOT NULL THEN ROUND(ST_Distance(location::geography, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography)::numeric, 0) ELSE NULL END AS distance_m',
                    [$lon, $lat],
                )
                ->orderByRaw('distance_m ASC NULLS LAST')
                ->orderByDesc('decision_date')
                ->limit($limit)
                ->get();
        }

        if ($matchedRoadName !== null) {
            return DB::table('kejuruteraan.traffic_infrastructure_decisions')
                ->where('road_name', 'ilike', $matchedRoadName)
                ->selectRaw('id, paper_number, file_reference, meeting_number, decision_date, category, title, road_name, taman_or_precinct, decision_code, decision_text, summary_text, NULL::numeric AS distance_m')
                ->orderByDesc('decision_date')
                ->limit($limit)
                ->get();
        }

        return collect();
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  array<string, array{0: float, 1: float}>  $roadIndex
     * @param  array<string, array{0: float, 1: float}>  $tamanIndex
     * @param  array<string, array{0: float, 1: float}>  $districtCentroids
     * @return array{0: ?float, 1: ?float, 2: ?string}
     */
    private function resolveCoordinates(
        array $r,
        array $roadIndex,
        array $tamanIndex,
        array $districtCentroids,
    ): array {
        if (isset($r['latitude'], $r['longitude'])) {
            $lat = (float) $r['latitude'];
            $lon = (float) $r['longitude'];
            if ($lat >= 5.05 && $lat <= 5.65 && $lon >= 100.30 && $lon <= 100.60) {
                return [round($lat, 7), round($lon, 7), 'paper_coords'];
            }
        }

        $roadNames = is_array($r['road_names'] ?? null) ? $r['road_names'] : [];
        if (! empty($r['road_name']) && ! in_array($r['road_name'], $roadNames, true)) {
            array_unshift($roadNames, $r['road_name']);
        }
        foreach ($roadNames as $rn) {
            $normR = $this->normalisePlaceKey((string) $rn);
            // Strip "JALAN SUSUR " -> "JALAN " if exact susur not in GIS
            $altR = preg_replace('/^JALANSUSUR/', '', $normR) ?? $normR;
            foreach ([$normR, $altR] as $candKey) {
                if ($candKey !== '' && isset($roadIndex[$candKey])) {
                    return [$roadIndex[$candKey][0], $roadIndex[$candKey][1], 'gis_road'];
                }
            }
        }

        if (! empty($r['taman_or_precinct'])) {
            $tKey = $this->normalisePlaceKey((string) $r['taman_or_precinct']);
            if ($tKey !== '' && isset($tamanIndex[$tKey])) {
                return [$tamanIndex[$tKey][0], $tamanIndex[$tKey][1], 'taman_centroid'];
            }
        }

        $dist = (string) ($r['district'] ?? '');
        if (isset($districtCentroids[$dist])) {
            return [$districtCentroids[$dist][0], $districtCentroids[$dist][1], 'district_centroid'];
        }

        return [null, null, null];
    }

    /**
     * @return array<string, array{0: float, 1: float}>
     */
    private function buildRoadCentroidIndex(): array
    {
        if (! Schema::hasTable('core.gis_layers') || ! Schema::hasTable('core.gis_features')) {
            return [];
        }
        $snapId = DB::table('core.gis_layers')->where('id', 'roads')->value('active_snapshot_id');
        if ($snapId === null) {
            return [];
        }

        $rows = DB::select("
            SELECT UPPER(REGEXP_REPLACE(COALESCE(attributes ->> 'nama', ''), '[^A-Za-z0-9]+', '', 'g')) AS road_key,
                   ST_Y(ST_PointOnSurface(ST_Collect(geom))) AS lat,
                   ST_X(ST_PointOnSurface(ST_Collect(geom))) AS lon
            FROM core.gis_features
            WHERE snapshot_id = ?
              AND COALESCE(TRIM(attributes ->> 'nama'), '') <> ''
            GROUP BY 1
        ", [$snapId]);

        $idx = [];
        foreach ($rows as $r) {
            if ($r->road_key !== '' && $r->lat !== null && $r->lon !== null) {
                $idx[(string) $r->road_key] = [round((float) $r->lat, 7), round((float) $r->lon, 7)];
            }
        }

        return $idx;
    }

    /**
     * @return array<string, array{0: float, 1: float}>
     */
    private function buildTamanCentroidIndex(): array
    {
        $rows = DB::select("
            SELECT UPPER(REGEXP_REPLACE((regexp_match(development_address, '((?:Taman|Bandar|Kampung)\s+[A-Za-z0-9 ''\-]{3,40})', 'i'))[1], '[^A-Za-z0-9]+', '', 'g')) AS t_key,
                   AVG(latitude) AS lat,
                   AVG(longitude) AS lon
            FROM core.sites
            WHERE latitude IS NOT NULL AND longitude IS NOT NULL
              AND development_address ~* '(?:Taman|Bandar|Kampung)\s+[A-Za-z0-9]'
            GROUP BY 1
            HAVING COUNT(*) >= 1
        ");

        $idx = [];
        foreach ($rows as $r) {
            if (! empty($r->t_key) && $r->lat !== null && $r->lon !== null) {
                $idx[(string) $r->t_key] = [round((float) $r->lat, 7), round((float) $r->lon, 7)];
            }
        }

        return $idx;
    }

    private function normalisePlaceKey(string $raw): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $raw) ?? '');
    }

    private function limitStr(mixed $val, int $max): ?string
    {
        if ($val === null) {
            return null;
        }
        $s = trim((string) $val);

        return $s === '' ? null : Str::limit($s, $max, '');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readJsonl(string $path): array
    {
        $rows = [];
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return [];
        }
        while (($line = fgets($fh)) !== false) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }
        fclose($fh);

        return $rows;
    }
}
