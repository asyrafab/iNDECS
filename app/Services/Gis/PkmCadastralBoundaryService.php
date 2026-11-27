<?php

declare(strict_types=1);

namespace App\Services\Gis;

use App\Models\Application;
use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class PkmCadastralBoundaryService
{
    public const DEFAULT_GDB_PATH = 'C:\\Users\\Asyra\\Documents\\ArcGIS\\Projects\\MyProject\\MyProject.gdb';

    public const DEFAULT_LAYER_NAME = 'Complete_Cadastral';

    public const MAX_ANCHOR_DISTANCE_M = 250.0;

    public function __construct(
        private readonly BoundaryService $boundaryService,
    ) {}

    /**
     * Generate and verify site boundaries (core.sites.boundary) and sync cadastral lots (core.lots)
     * for PKM applications by matching final lot numbers and administrative/spatial context
     * against Complete_Cadastral, while strictly flagging PT / Plot / Lot Sementara applications
     * and distant/inconsistent matches for officer review.
     *
     * @return array{
     *     cadastral_features: int,
     *     total_applications: int,
     *     boundaries_generated: int,
     *     boundaries_cleared: int,
     *     lots_synced: int,
     *     auto_verified: int,
     *     needs_review: int,
     *     missing: int,
     *     temporary_lot_flagged: int,
     *     rejected_too_far: int,
     *     tier1_exact_dms: int,
     *     tier2_dm_match: int,
     *     tier3_daerah_or_near_lot: int,
     *     tier4_fallback_lot: int,
     *     tier5_spatial_point_in_poly: int,
     *     unmatched: int
     * }
     */
    public function generateForAllPkm(
        ?string $gdbPath = null,
        bool $reloadCadastral = false,
        bool $overwriteExisting = false,
        bool $includeOfficerVerified = false,
    ): array {
        $cadastralCount = $this->ensureCadastralLayerLoaded(
            $gdbPath ?? self::DEFAULT_GDB_PATH,
            self::DEFAULT_LAYER_NAME,
            $reloadCadastral,
        );

        $apps = DB::table('core.applications as a')
            ->join('perancang.app_pkm_applications as p', 'p.application_id', '=', 'a.id')
            ->join('core.application_sites as asite', function ($join): void {
                $join->on('asite.application_id', '=', 'a.id')
                    ->where('asite.is_primary', '=', true);
            })
            ->join('core.sites as s', 's.id', '=', 'asite.site_id')
            ->where('a.application_type_id', 'PKM')
            ->when(! $includeOfficerVerified, fn ($q) => $q->where('s.boundary_status', '!=', Site::BOUNDARY_STATUS_OFFICER_VERIFIED))
            ->when(! $overwriteExisting, fn ($q) => $q->whereNull('s.boundary'))
            ->select([
                'a.id as application_id',
                'a.application_reference',
                'a.title',
                'p.legacy_payload',
                'p.legacy_keluasan',
                's.id as site_id',
                's.district',
                's.mukim',
                's.site_area',
                's.longitude',
                's.latitude',
            ])
            ->orderBy('p.legacy_mjkp_id')
            ->get();

        $stats = [
            'cadastral_features' => $cadastralCount,
            'total_applications' => $apps->count(),
            'boundaries_generated' => 0,
            'boundaries_cleared' => 0,
            'lots_synced' => 0,
            'auto_verified' => 0,
            'needs_review' => 0,
            'missing' => 0,
            'temporary_lot_flagged' => 0,
            'rejected_too_far' => 0,
            'tier1_exact_dms' => 0,
            'tier2_dm_match' => 0,
            'tier3_daerah_or_near_lot' => 0,
            'tier4_fallback_lot' => 0,
            'tier5_spatial_point_in_poly' => 0,
            'unmatched' => 0,
        ];

        foreach ($apps->chunk(200) as $chunk) {
            $appIds = $chunk->pluck('application_id')->all();
            $appModels = Application::query()
                ->whereIn('id', $appIds)
                ->with('currentDocuments.documentType')
                ->get()
                ->keyBy('id');

            DB::transaction(function () use ($chunk, $appModels, &$stats): void {
                $now = now();

                foreach ($chunk as $appRow) {
                    $payload = is_string($appRow->legacy_payload)
                        ? (json_decode($appRow->legacy_payload, true) ?: [])
                        : [];

                    $ctx = $this->parseTitleAndContext(
                        (string) $appRow->title,
                        $payload,
                        $appRow->district !== null ? (string) $appRow->district : null,
                    );

                    if ($ctx['uses_temporary_lot']) {
                        $stats['temporary_lot_flagged']++;
                    }

                    $lon = $appRow->longitude !== null ? (float) $appRow->longitude : null;
                    $lat = $appRow->latitude !== null ? (float) $appRow->latitude : null;
                    $hasPoint = $lon !== null && $lat !== null && $lon > 100.0 && $lat > 5.0;

                    $appModel = $appModels->get($appRow->application_id);
                    $jgwPolygonWkt = $appModel !== null ? $this->resolveJgwPolygonWkt($appModel) : null;
                    $declaredAreaM2 = $this->parseDeclaredAreaM2(
                        $appRow->legacy_keluasan !== null ? (string) $appRow->legacy_keluasan : null,
                    );

                    [$matchedLots, $winningTier, $rejectReason] = $this->matchCadastralLotsForApplication(
                        $ctx,
                        $lon,
                        $lat,
                        $hasPoint,
                        $jgwPolygonWkt,
                    );

                    if ($matchedLots === [] || $winningTier === null) {
                        $stats['unmatched']++;
                        $flags = [];
                        if ($ctx['uses_temporary_lot']) {
                            $flags[] = 'temporary_lot_reference';
                        }
                        if ($ctx['temporary_lot_only']) {
                            $flags[] = 'no_final_lot_number';
                        }
                        if ($rejectReason === 'rejected_too_far') {
                            $flags[] = 'title_lot_far_from_point';
                            $stats['rejected_too_far']++;
                        } elseif ($flags === []) {
                            $flags[] = 'no_matching_cadastral_lot';
                        }

                        $status = ($ctx['uses_temporary_lot'] || $rejectReason === 'rejected_too_far')
                            ? Site::BOUNDARY_STATUS_NEEDS_REVIEW
                            : Site::BOUNDARY_STATUS_MISSING;

                        $stats[$status === Site::BOUNDARY_STATUS_NEEDS_REVIEW ? 'needs_review' : 'missing']++;
                        $stats['boundaries_cleared']++;

                        $checks = [
                            'point_inside' => false,
                            'point_distance_m' => null,
                            'declared_area_m2' => $declaredAreaM2 !== null ? round($declaredAreaM2, 2) : null,
                            'geometry_area_m2' => null,
                            'area_ratio' => null,
                            'jgw_available' => $jgwPolygonWkt !== null,
                            'jgw_overlaps' => null,
                            'num_polygons' => 0,
                            'max_diameter_m' => null,
                            'matched_lot_count' => 0,
                            'parsed_primary_lots' => $ctx['primary_lots'],
                            'parsed_fallback_lots' => $ctx['fallback_lots'],
                            'uses_temporary_lot' => $ctx['uses_temporary_lot'],
                            'temporary_lot_only' => $ctx['temporary_lot_only'],
                            'flags' => $flags,
                        ];

                        DB::table('core.sites')
                            ->where('id', $appRow->site_id)
                            ->update([
                                'boundary' => null,
                                'boundary_status' => $status,
                                'boundary_confidence' => 0,
                                'boundary_match_tier' => $rejectReason ?? ($ctx['temporary_lot_only'] ? 'temporary_lot_unmatched' : 'unmatched'),
                                'boundary_checks' => json_encode($checks, JSON_UNESCAPED_UNICODE),
                                'boundary_verified_at' => null,
                                'boundary_verified_by' => null,
                                'updated_at' => $now,
                            ]);

                        continue;
                    }

                    $fids = array_values(array_unique(array_map(fn (object $c): int => (int) $c->fid, $matchedLots)));
                    $fidPlaceholders = implode(',', array_fill(0, count($fids), '?'));

                    $pointExpr = $hasPoint
                        ? sprintf('ST_SetSRID(ST_MakePoint(%F, %F), 4326)', $lon, $lat)
                        : 'NULL::geometry';
                    $jgwExpr = $jgwPolygonWkt !== null
                        ? "ST_SetSRID(ST_GeomFromText('{$jgwPolygonWkt}'), 4326)"
                        : 'NULL::geometry';

                    $unionRow = DB::selectOne(
                        "WITH u AS (
                            SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Union(geom)), 3)) AS g
                            FROM core.complete_cadastral
                            WHERE fid IN ({$fidPlaceholders}) AND geom IS NOT NULL
                        )
                        SELECT
                            ST_AsHEXEWKB(g) AS hex,
                            ROUND(ST_Area(g::geography)::numeric, 2) AS area_m2,
                            ST_NumGeometries(g) AS num_polys,
                            ROUND(ST_Length(ST_LongestLine(g, g)::geography)::numeric, 2) AS max_diameter_m,
                            CASE WHEN {$pointExpr} IS NOT NULL THEN ST_Contains(g, {$pointExpr}) ELSE NULL END AS point_contains,
                            CASE WHEN {$pointExpr} IS NOT NULL THEN ROUND(ST_Distance(g::geography, ({$pointExpr})::geography)::numeric, 2) ELSE NULL END AS point_dist_m,
                            CASE WHEN {$jgwExpr} IS NOT NULL THEN ST_Intersects(g, {$jgwExpr}) ELSE NULL END AS jgw_overlaps
                        FROM u
                        WHERE g IS NOT NULL AND NOT ST_IsEmpty(g)",
                        $fids,
                    );

                    if ($unionRow === null || $unionRow->hex === null) {
                        $stats['unmatched']++;
                        $stats['missing']++;

                        continue;
                    }

                    $eval = $this->evaluateBoundaryVerification(
                        ctx: $ctx,
                        winningTier: $winningTier,
                        geomAreaM2: (float) $unionRow->area_m2,
                        declaredAreaM2: $declaredAreaM2,
                        pointContains: $unionRow->point_contains !== null ? (bool) $unionRow->point_contains : null,
                        pointDistM: $unionRow->point_dist_m !== null ? (float) $unionRow->point_dist_m : null,
                        jgwAvailable: $jgwPolygonWkt !== null,
                        jgwOverlaps: $unionRow->jgw_overlaps !== null ? (bool) $unionRow->jgw_overlaps : null,
                        numPolys: (int) $unionRow->num_polys,
                        maxDiameterM: (float) $unionRow->max_diameter_m,
                        matchedLotCount: count($matchedLots),
                    );

                    $stats[$winningTier]++;
                    $stats['boundaries_generated']++;
                    $stats[$eval['status'] === Site::BOUNDARY_STATUS_AUTO_VERIFIED ? 'auto_verified' : 'needs_review']++;

                    $firstLot = reset($matchedLots);
                    $resolvedMukim = $this->formatMukimName(
                        (string) $firstLot->norm_daerah,
                        (string) $firstLot->norm_mukim,
                        (string) $firstLot->norm_seksyen,
                    ) ?? $appRow->mukim;

                    $updateSite = [
                        'boundary' => DB::raw("'".$unionRow->hex."'::geometry"),
                        'boundary_status' => $eval['status'],
                        'boundary_confidence' => $eval['confidence'],
                        'boundary_match_tier' => $winningTier,
                        'boundary_checks' => json_encode($eval['checks'], JSON_UNESCAPED_UNICODE),
                        'boundary_verified_at' => $eval['status'] === Site::BOUNDARY_STATUS_AUTO_VERIFIED ? $now : null,
                        'boundary_verified_by' => null,
                        'updated_at' => $now,
                    ];

                    if ($appRow->site_area === null && $unionRow->area_m2 !== null && (float) $unionRow->area_m2 > 0) {
                        $updateSite['site_area'] = (float) $unionRow->area_m2;
                        $updateSite['site_area_unit'] = 'm²';
                    }

                    if ($appRow->mukim === null || $appRow->mukim === 'Mukim Tidak Dinyatakan') {
                        $updateSite['mukim'] = $resolvedMukim;
                    }

                    DB::table('core.sites')
                        ->where('id', $appRow->site_id)
                        ->update($updateSite);

                    $stats['lots_synced'] += $this->syncApplicationLots(
                        (string) $appRow->application_id,
                        $matchedLots,
                        $now,
                    );
                }
            });
        }

        return $stats;
    }

    /**
     * Ensure core.complete_cadastral is populated and indexed.
     */
    public function ensureCadastralLayerLoaded(
        string $gdbPath = self::DEFAULT_GDB_PATH,
        string $layerName = self::DEFAULT_LAYER_NAME,
        bool $forceReload = false,
    ): int {
        $existingCount = (int) DB::table('core.complete_cadastral')->count();
        if ($existingCount > 0 && ! $forceReload) {
            $unnormalised = DB::table('core.complete_cadastral')
                ->whereNull('norm_daerah')
                ->exists();
            if ($unnormalised) {
                $this->normaliseLoadedTable();
            }

            return $existingCount;
        }

        if (! is_dir($gdbPath) && ! is_file($gdbPath)) {
            throw new RuntimeException("Sumber FileGDB kadaster tidak ditemui: {$gdbPath}");
        }

        $dumpFile = tempnam(sys_get_temp_dir(), 'cc_pgdump_');
        if ($dumpFile === false) {
            throw new RuntimeException('Gagal mencipta fail sementara PGDUMP.');
        }

        try {
            $ogr = (string) config('gis.ogr2ogr', 'ogr2ogr');
            $p1 = new Process([
                $ogr,
                '-f', 'PGDUMP',
                $dumpFile,
                $gdbPath,
                $layerName,
                '-nln', 'core.complete_cadastral',
                '-nlt', 'PROMOTE_TO_MULTI',
                '-lco', 'GEOMETRY_NAME=geom',
                '-lco', 'SCHEMA=core',
                '-lco', 'CREATE_SCHEMA=OFF',
                '-lco', 'DROP_TABLE=IF_EXISTS',
                '-lco', 'SPATIAL_INDEX=NONE',
                '-t_srs', 'EPSG:4326',
                '-overwrite',
            ]);
            $p1->setTimeout(600);
            $p1->run();

            if (! $p1->isSuccessful()) {
                throw new RuntimeException('ogr2ogr gagal: '.trim($p1->getErrorOutput() ?: $p1->getOutput()));
            }

            $conn = config('database.connections.pgsql');
            $p2 = new Process([
                $this->resolvePsqlBinary($ogr),
                '-X', '-q',
                '-v', 'ON_ERROR_STOP=1',
                '-h', (string) $conn['host'],
                '-p', (string) $conn['port'],
                '-U', (string) $conn['username'],
                '-d', (string) $conn['database'],
                '-f', $dumpFile,
            ], base_path(), ['PGPASSWORD' => (string) $conn['password']]);
            $p2->setTimeout(600);
            $p2->run();

            if (! $p2->isSuccessful()) {
                throw new RuntimeException('psql gagal: '.trim($p2->getErrorOutput() ?: $p2->getOutput()));
            }
        } finally {
            @unlink($dumpFile);
        }

        $this->normaliseLoadedTable();

        return (int) DB::table('core.complete_cadastral')->count();
    }

    /**
     * Populate normalised lookup columns (norm_daerah, norm_mukim, norm_seksyen, norm_lot)
     * and create B-tree + GiST indexes on core.complete_cadastral.
     */
    public function normaliseLoadedTable(): void
    {
        DB::statement('
            ALTER TABLE core.complete_cadastral
            ADD COLUMN IF NOT EXISTS norm_daerah varchar(2),
            ADD COLUMN IF NOT EXISTS norm_mukim varchar(2),
            ADD COLUMN IF NOT EXISTS norm_seksyen varchar(3),
            ADD COLUMN IF NOT EXISTS norm_lot varchar(20)
        ');

        DB::statement("
            UPDATE core.complete_cadastral
            SET
                norm_daerah = LPAD(COALESCE(
                    NULLIF(BTRIM(daerah), ''),
                    CASE WHEN LENGTH(BTRIM(upi)) >= 10 THEN SUBSTRING(BTRIM(upi) FROM 3 FOR 2) END
                ), 2, '0'),
                norm_mukim = LPAD(COALESCE(
                    NULLIF(BTRIM(mukim), ''),
                    CASE WHEN LENGTH(BTRIM(upi)) >= 10 THEN SUBSTRING(BTRIM(upi) FROM 5 FOR 2) END
                ), 2, '0'),
                norm_seksyen = LPAD(COALESCE(
                    NULLIF(BTRIM(seksyen), ''),
                    CASE WHEN LENGTH(BTRIM(upi)) >= 10 THEN SUBSTRING(BTRIM(upi) FROM 7 FOR 3) END,
                    '000'
                ), 3, '0'),
                norm_lot = LTRIM(UPPER(COALESCE(
                    NULLIF(BTRIM(lot), ''),
                    CASE WHEN LENGTH(BTRIM(upi)) >= 10 THEN SUBSTRING(BTRIM(upi) FROM 10) END
                )), '0')
            WHERE norm_daerah IS NULL OR norm_lot IS NULL
        ");

        DB::statement('CREATE INDEX IF NOT EXISTS cc_norm_lot_dms_idx ON core.complete_cadastral (norm_lot, norm_daerah, norm_mukim, norm_seksyen)');
        DB::statement('CREATE INDEX IF NOT EXISTS cc_norm_lot_d_idx ON core.complete_cadastral (norm_lot, norm_daerah)');
        DB::statement('CREATE INDEX IF NOT EXISTS cc_geom_gist_idx ON core.complete_cadastral USING GIST (geom)');
    }

    /**
     * Extract administrative context and ONLY final cadastral lot numbers from title + payload.
     * Strictly detects and flags PT / Plot / Lot Sementara references so temporary numbers
     * are never blindly matched against final JUPEM cadastral lot numbers.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     daerah: ?string,
     *     mukims: list<string>,
     *     seksyens: list<string>,
     *     primary_lots: list<string>,
     *     fallback_lots: list<string>,
     *     uses_temporary_lot: bool,
     *     temporary_lot_only: bool
     * }
     */
    public function parseTitleAndContext(string $title, array $payload = [], ?string $siteDistrict = null): array
    {
        $upper = mb_strtoupper($title, 'UTF-8');
        $upper = str_replace(['–', '—', '−'], '-', $upper);

        $daerah = null;
        $rawDaerah = trim((string) ($payload['daerah'] ?? ''));
        if (in_array($rawDaerah, ['01', '02', '03'], true)) {
            $daerah = $rawDaerah;
        } elseif (in_array($rawDaerah, ['1', '2', '3'], true)) {
            $daerah = '0'.$rawDaerah;
        }

        if (str_contains($upper, 'SEBERANG PERAI TENGAH') || str_contains($upper, 'SEBERANG PRAI TENGAH') || preg_match('/\bS\.?P\.?T\.?\b/', $upper)) {
            $daerah = '01';
        } elseif (str_contains($upper, 'SEBERANG PERAI UTARA') || str_contains($upper, 'SEBERANG PRAI UTARA') || preg_match('/\bS\.?P\.?U\.?\b/', $upper)) {
            $daerah = '02';
        } elseif (str_contains($upper, 'SEBERANG PERAI SELATAN') || str_contains($upper, 'SEBERANG PRAI SELATAN') || preg_match('/\bS\.?P\.?S\.?\b/', $upper)) {
            $daerah = '03';
        } elseif ($daerah === null) {
            $daerah = match ($siteDistrict) {
                'Seberang Perai Tengah' => '01',
                'Seberang Perai Utara' => '02',
                'Seberang Perai Selatan' => '03',
                default => null,
            };
        }

        $mukims = [];
        $seksyens = [];

        if (preg_match_all('/\b(?:MUKIM|MK\.?)\s*(\d{1,2})(?:\s*(?:DAN|&)\s*(\d{1,2}))?\b/u', $upper, $mMatches, PREG_SET_ORDER)) {
            foreach ($mMatches as $mm) {
                $n1 = (int) $mm[1];
                if (($n1 >= 1 && $n1 <= 21) || ($n1 >= 40 && $n1 <= 47)) {
                    $mukims[] = sprintf('%02d', $n1);
                }
                if (! empty($mm[2])) {
                    $n2 = (int) $mm[2];
                    if (($n2 >= 1 && $n2 <= 21) || ($n2 >= 40 && $n2 <= 47)) {
                        $mukims[] = sprintf('%02d', $n2);
                    }
                }
            }
        }

        $cleanedForSek = preg_replace('/\b(?:DI\s+BAWAH|DIBAWAH|BAWAH|AKTA|KTN)\s+(?:SEKSYEN|SEK\.?)\s+\d+[A-Z]?\b/u', ' ', $upper) ?? $upper;
        if (preg_match_all('/\b(?:SEKSYEN|SEK\.?)\s*(\d{1,2})\b(?![A-Z])/u', $cleanedForSek, $sMatches)) {
            foreach ($sMatches[1] as $sm) {
                $sn = (int) $sm;
                if ($sn >= 1 && $sn <= 10) {
                    $seksyens[] = sprintf('%03d', $sn);
                }
            }
        }

        if (str_contains($upper, 'BANDAR BUTTERWORTH') || (str_contains($upper, 'BUTTERWORTH') && $seksyens !== [])) {
            $daerah ??= '02';
            $mukims[] = '40';
        }
        if (str_contains($upper, 'BANDAR KEPALA BATAS') || (str_contains($upper, 'KEPALA BATAS') && $mukims === [])) {
            $daerah ??= '02';
            $mukims[] = '41';
        }
        if (str_contains($upper, 'BANDAR BUKIT MERTAJAM') || (str_contains($upper, 'BUKIT MERTAJAM') && $seksyens !== [])) {
            $daerah ??= '01';
            $mukims[] = '40';
        }
        if (str_contains($upper, 'BANDAR PERAI') || str_contains($upper, 'BANDAR PRAI')) {
            $daerah ??= '01';
            $mukims[] = '41';
        }
        if (str_contains($upper, 'BANDAR NIBONG TEBAL')) {
            $daerah ??= '03';
            $mukims[] = '40';
        }
        if (str_contains($upper, 'BANDAR SUNGAI BAKAP')) {
            $daerah ??= '03';
            $mukims[] = '41';
        }
        if (str_contains($upper, 'BANDAR ALMA')) {
            $daerah ??= '01';
            $mukims[] = '14';
            $mukims[] = '15';
        }
        if (str_contains($upper, 'BANDAR SEBERANG JAYA')) {
            $daerah ??= '01';
            $mukims[] = '01';
        }
        if (str_contains($upper, 'BANDAR BUKIT MINYAK')) {
            $daerah ??= '01';
            $mukims[] = '13';
            $mukims[] = '14';
        }
        if (str_contains($upper, 'BANDAR BUKIT TENGAH')) {
            $daerah ??= '01';
            $mukims[] = '11';
        }
        if (str_contains($upper, 'BANDAR PERDA')) {
            $daerah ??= '01';
            $mukims[] = '06';
            $mukims[] = '07';
        }
        if (str_contains($upper, 'BANDAR CASSIA') || str_contains($upper, 'BATU KAWAN')) {
            $daerah ??= '03';
            $mukims[] = '13';
        }
        if (str_contains($upper, 'BANDAR TASEK MUTIARA') || str_contains($upper, 'BANDAR SIMPANG AMPAT')) {
            $daerah ??= '03';
            $mukims[] = '15';
            $mukims[] = '14';
        }
        if (str_contains($upper, 'BANDAR JAWI')) {
            $daerah ??= '03';
            $mukims[] = '11';
            $mukims[] = '12';
        }
        if (str_contains($upper, 'BANDAR BERTAM')) {
            $daerah ??= '02';
            $mukims[] = '06';
        }

        if ($seksyens !== [] && $mukims === []) {
            $mukims[] = '40';
        }

        $rawMukim = trim((string) ($payload['mukim'] ?? ''));
        if (is_numeric($rawMukim) && (int) $rawMukim > 0) {
            $mukims[] = sprintf('%02d', (int) $rawMukim);
        }
        $rawSeksyen = trim((string) ($payload['seksyen'] ?? ''));
        if (is_numeric($rawSeksyen) && (int) $rawSeksyen > 0 && (int) $rawSeksyen <= 10) {
            $seksyens[] = sprintf('%03d', (int) $rawSeksyen);
            if (! in_array('40', $mukims, true)) {
                $mukims[] = '40';
            }
        }

        $mukims = array_values(array_unique($mukims));
        $seksyens = array_values(array_unique($seksyens));

        // Remove parenthetical notes for primary site-lot inspection (e.g. "(PT 4421)" next to a final Lot 33917)
        $cleaned = preg_replace('/\([^()]*\)/u', ' ', $upper) ?? $upper;

        // Detect temporary lot references used as site identifiers outside parentheses:
        // LOT PT / LOT P.T. / DI ATAS PT / DI ATAS PLOT / PELOT / LOT SEMENTARA / LESEN PENDUDUKAN SEMENTARA / HAKMILIK SEMENTARA
        $usesTemporaryLot = (bool) preg_match(
            '/(?<![A-Z])LOT\s*(?:-\s*LOT\s*)?P\.?\s*T\.?\s*\d'
            .'|\bDI\s+ATAS\s+(?:SEBAHAGIAN\s+)?P\.?\s*T\.?\s*\d'
            .'|\bDI\s+ATAS\s+(?:SEBAHAGIAN\s+)?(?:PLOT|PELOT)(?:\s*-\s*(?:PLOT|PELOT))?\s*[0-9A-Z]'
            .'|\bLOT\s+SEMENTARA\b'
            .'|\bHAKMILIK\s+SEMENTARA\b'
            .'|\bLESEN\s+PENDUDUKAN\s+SEMENTARA\b/u',
            $cleaned,
        );

        // Mask out PT / Lot Sementara / neighbouring-lot phrases BEFORE extracting final cadastral LOT numbers
        // so "LOT PT 1463 - PT 1483, PT 1502 - PT 1593" or "BERSEMPADAN LOT 999" are never misread as site lots.
        $cleanedForFinalLots = preg_replace(
            '/\b(?:BERSEMPADAN|BERJIRAN|DI\s+BELAKANG)\s+(?:DENGAN\s+)?(?:LOT\s*-\s*LOT|LOT)\s*[0-9][0-9\s,&\/\-]*/u',
            ' ',
            $cleaned,
        ) ?? $cleaned;
        $cleanedForFinalLots = preg_replace(
            '/(?<![A-Z])(?:LOT\s*-\s*LOT|LOT|NO\.?\s*LOT)\s*(?:-\s*LOT\s*)?(?:P\.?\s*T\.?|SEMENTARA)\s*[0-9][0-9A-Z\s,&\/\-]*(?=\b(?:MUKIM|MK|SEKSYEN|SEK|JALAN|JLN|LORONG|TAMAN|BANDAR|DAERAH|UNTUK|TETUAN|SERENTAK|DAN\s+TANAH|DAN\s+LOT\s+[0-9])|[,\.\n]|$)/u',
            ' ',
            $cleanedForFinalLots,
        ) ?? $cleanedForFinalLots;
        // Also strip individual "LOT PT 123" / "LOT P.T. 123-140" tokens inside mixed lists like "Lot 10246 Dan Lot Pt 2104"
        $cleanedForFinalLots = preg_replace(
            '/(?<![A-Z])(?:LOT\s+)?P\.?\s*T\.?\s*[0-9]+(?:\s*-\s*(?:P\.?\s*T\.?\s*)?[0-9]+)*/u',
            ' ',
            $cleanedForFinalLots,
        ) ?? $cleanedForFinalLots;

        $primary = [];
        $fallback = [];
        $parenPrimary = [];

        // Parenthetical final lots: "(Lot 1278)" or "(Sebahagian Lot 3901)" — strictly excluding PT / Lot Sementara
        if (preg_match_all('/\(\s*[^()]*?(?<![A-Z])LOT\s+(?!LAMA|ASAL|BARU|P\.?\s*T\.?|SEMENTARA)([0-9][^()]*)\)/u', $upper, $pPrimary)) {
            foreach ($pPrimary[1] as $pm) {
                foreach ($this->parseLotTokens($this->trimLotSegment($pm)) as $l) {
                    $parenPrimary[] = $l;
                }
            }
        }

        // Parenthetical fallback final lots ONLY ("(Lot Lama 365 & 366)", "(Lot Baru 1023)") — NEVER "(PT 4421)"!
        if (preg_match_all('/\(\s*[^()]*?\bLOT\s+(?:LAMA|ASAL|BARU)\s+(?!P\.?\s*T\.?)([0-9][^()]*)\)/u', $upper, $pFallback)) {
            foreach ($pFallback[1] as $pf) {
                foreach ($this->parseLotTokens($this->trimLotSegment($pf)) as $l) {
                    $fallback[] = $l;
                }
            }
        }

        // Main final cadastral LOT segments outside parentheses (strictly excluding PT / Lot Sementara)
        $pattern = '/(?<![A-Z])(?:LOT\s*-\s*LOT|LOT|NO\.?\s*LOT)\s*(?:-\s*LOT\s*)?(?:NO\.?\s*|BARU\s*|LAMA\s*)?(?!P\.?\s*T\.?|SEMENTARA)([0-9][0-9A-Z\s,&\/\-]*)/u';
        if (preg_match_all($pattern, $cleanedForFinalLots, $matches)) {
            foreach ($matches[1] as $seg) {
                foreach ($this->parseLotTokens($this->trimLotSegment($seg)) as $l) {
                    $primary[] = $l;
                }
            }
        }

        if ($primary === [] && $parenPrimary !== []) {
            $primary = $parenPrimary;
        } else {
            $fallback = array_merge($fallback, $parenPrimary);
        }

        // "DI ATAS 1296, 1298 DAN 1300, MUKIM" where clerk omitted the word "LOT" (only when NOT PT/Plot)
        if ($primary === [] && ! $usesTemporaryLot) {
            if (preg_match_all('/\bDI\s+ATAS\s+(?:SEBAHAGIAN\s+)?([0-9]{1,6}(?:\s*(?:,|DAN|&|-|HINGGA)\s*[0-9]{1,6})*)\s*(?=[,\s]+(?:MUKIM|MK|SEKSYEN|SEK|LORONG|JALAN|BANDAR|DAERAH))/u', $cleanedForFinalLots, $daMatches)) {
                foreach ($daMatches[1] as $seg) {
                    foreach ($this->parseLotTokens($this->trimLotSegment($seg)) as $l) {
                        $primary[] = $l;
                    }
                }
            }
        }

        $primary = array_values(array_unique(array_filter($primary)));
        $fallback = array_values(array_unique(array_diff(array_filter($fallback), $primary)));

        return [
            'daerah' => $daerah,
            'mukims' => $mukims,
            'seksyens' => $seksyens,
            'primary_lots' => $primary,
            'fallback_lots' => $fallback,
            'uses_temporary_lot' => $usesTemporaryLot,
            'temporary_lot_only' => $usesTemporaryLot && $primary === [],
        ];
    }

    /**
     * Parse legacy_keluasan text (e.g. "21.3 E", "4.8894 hektar", "1177 mp", "12,500 kp") into m².
     */
    public function parseDeclaredAreaM2(?string $raw): ?float
    {
        if ($raw === null || trim($raw) === '' || trim($raw) === '-') {
            return null;
        }

        $s = mb_strtolower(str_replace(',', '', $raw), 'UTF-8');
        if (! preg_match('/(\d+(?:\.\d+)?)\s*(ekar|ek|e\b|acres?|ac\b|hektar|hek|ha\b|mp|m2|m²|meter\s*persegi|sqm|sq\.?\s*m|kp|kps|kaki\s*persegi|sqft|sq\.?\s*ft)/u', $s, $m)) {
            return null;
        }

        $val = (float) $m[1];
        if ($val <= 0.0) {
            return null;
        }

        $unit = $m[2];
        if (str_starts_with($unit, 'e') || str_starts_with($unit, 'ac')) {
            return $val * 4046.8564;
        }
        if (str_starts_with($unit, 'h')) {
            return $val * 10000.0;
        }
        if (str_starts_with($unit, 'k') || str_contains($unit, 'ft')) {
            return $val * 0.092903;
        }

        return $val;
    }

    /**
     * @param  array{
     *     daerah: ?string,
     *     mukims: list<string>,
     *     seksyens: list<string>,
     *     primary_lots: list<string>,
     *     fallback_lots: list<string>,
     *     uses_temporary_lot: bool,
     *     temporary_lot_only: bool
     * }  $ctx
     * @return array{0: array<string, object>, 1: ?string, 2: ?string}
     */
    private function matchCadastralLotsForApplication(
        array $ctx,
        ?float $lon,
        ?float $lat,
        bool $hasPoint,
        ?string $jgwPolygonWkt,
    ): array {
        $allCandidateLots = array_values(array_unique(array_merge($ctx['primary_lots'], $ctx['fallback_lots'])));
        $matchedByLot = [];
        $winningTier = null;
        $rejectReason = null;

        if ($allCandidateLots !== []) {
            $placeholders = implode(',', array_fill(0, count($allCandidateLots), '?'));
            $distSelect = $hasPoint
                ? sprintf('ST_Distance(geom::geography, ST_SetSRID(ST_MakePoint(%F, %F), 4326)::geography) AS dist_m', $lon, $lat)
                : '999999.0 AS dist_m';
            $jgwSelect = $jgwPolygonWkt !== null
                ? "ST_Intersects(geom, ST_SetSRID(ST_GeomFromText('{$jgwPolygonWkt}'), 4326)) AS hits_jgw"
                : 'false AS hits_jgw';

            $candidates = DB::select(
                "SELECT fid, norm_daerah, norm_mukim, norm_seksyen, norm_lot, upi, area, source_year, {$distSelect}, {$jgwSelect}
                 FROM core.complete_cadastral
                 WHERE norm_lot IN ({$placeholders}) AND geom IS NOT NULL",
                $allCandidateLots,
            );

            $byLot = [];
            foreach ($candidates as $c) {
                $byLot[(string) $c->norm_lot][] = $c;
            }

            foreach (['primary' => $ctx['primary_lots'], 'fallback' => $ctx['fallback_lots']] as $groupType => $lotList) {
                if ($matchedByLot !== [] && $groupType === 'fallback') {
                    break;
                }

                foreach ($lotList as $lotNum) {
                    $lotCands = $byLot[$lotNum] ?? [];
                    if ($lotCands === []) {
                        continue;
                    }

                    $bestCand = null;
                    $bestScore = -1.0;
                    $bestTierForLot = null;

                    foreach ($lotCands as $c) {
                        $daerahMatch = ($ctx['daerah'] !== null && $c->norm_daerah === $ctx['daerah']);
                        $mukimMatch = ($ctx['mukims'] !== [] && in_array((string) $c->norm_mukim, $ctx['mukims'], true));
                        $seksyenMatch = ($ctx['seksyens'] === []
                            ? ((string) $c->norm_seksyen === '000')
                            : in_array((string) $c->norm_seksyen, $ctx['seksyens'], true));
                        $dist = (float) $c->dist_m;
                        $hitsJgw = (bool) $c->hits_jgw;
                        $yearBonus = (int) ($c->source_year ?? 2000);
                        $jgwBonus = $hitsJgw ? 25000.0 : 0.0;

                        $tier = null;
                        $score = 0.0;

                        if ($daerahMatch && $mukimMatch && $seksyenMatch) {
                            $tier = 'tier1_exact_dms';
                            $score = 100000.0 + $jgwBonus - min($dist, 50000.0) + $yearBonus;
                        } elseif ($daerahMatch && $mukimMatch) {
                            $tier = 'tier2_dm_match';
                            $score = 80000.0 + $jgwBonus - min($dist, 50000.0) + $yearBonus;
                        } elseif ($mukimMatch && ($ctx['daerah'] === null || $dist <= 3000.0 || $hitsJgw)) {
                            $tier = 'tier2_dm_match';
                            $score = 70000.0 + $jgwBonus - min($dist, 50000.0) + $yearBonus;
                        } elseif (($hasPoint && $dist <= 2000.0) || $hitsJgw) {
                            $tier = 'tier3_daerah_or_near_lot';
                            $score = 60000.0 + $jgwBonus - min($dist, 50000.0) + $yearBonus;
                        } elseif ($daerahMatch && $ctx['mukims'] === [] && (! $hasPoint || $dist <= 5000.0)) {
                            $tier = 'tier3_daerah_or_near_lot';
                            $score = 40000.0 + $jgwBonus - min($dist, 30000.0) + $yearBonus;
                        }

                        if ($tier !== null && $score > $bestScore) {
                            $bestScore = $score;
                            $bestCand = $c;
                            $bestTierForLot = $groupType === 'fallback' ? 'tier4_fallback_lot' : $tier;
                        }
                    }

                    if ($bestCand !== null && $bestTierForLot !== null) {
                        $matchedByLot[$lotNum] = ['cand' => $bestCand, 'tier' => $bestTierForLot];
                    }
                }
            }

            // Spatial Anchor Gate:
            // If the application has a verified site point, ensure matched title lots are actually near the site point
            // (or overlap the georeferenced .jgw layout). Reject distant false matches (> 250 m) instead of saving wrong polygons!
            if ($matchedByLot !== [] && $hasPoint) {
                $minDist = min(array_map(fn (array $item): float => (float) $item['cand']->dist_m, $matchedByLot));
                $anyHitsJgw = in_array(true, array_map(fn (array $item): bool => (bool) $item['cand']->hits_jgw, $matchedByLot), true);

                if ($minDist > self::MAX_ANCHOR_DISTANCE_M && ! $anyHitsJgw) {
                    $matchedByLot = [];
                    $rejectReason = 'rejected_too_far';
                } elseif (count($matchedByLot) > 1) {
                    $maxAllowed = max(1200.0, $minDist + 800.0);
                    $matchedByLot = array_filter(
                        $matchedByLot,
                        fn (array $item): bool => (float) $item['cand']->dist_m <= $maxAllowed || (bool) $item['cand']->hits_jgw,
                    );
                }
            }
        }

        if ($matchedByLot !== []) {
            $firstItem = reset($matchedByLot);
            $winningTier = $firstItem['tier'];
            $lots = [];
            foreach ($matchedByLot as $lotKey => $item) {
                $lots[$lotKey] = $item['cand'];
            }

            return [$lots, $winningTier, null];
        }

        // Never guess a partial single lot via point-in-polygon when the title explicitly uses PT / Plot / Lot Sementara
        // or when a title lot was rejected for being too far from the site point.
        if ($ctx['temporary_lot_only'] || $rejectReason === 'rejected_too_far') {
            return [[], null, $rejectReason];
        }

        if ($hasPoint) {
            $spatialCand = DB::selectOne(
                'SELECT fid, norm_daerah, norm_mukim, norm_seksyen, norm_lot, upi, area, source_year,
                        ST_Distance(geom::geography, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) AS dist_m
                 FROM core.complete_cadastral
                 WHERE geom && ST_Expand(ST_SetSRID(ST_MakePoint(?, ?), 4326), 0.0003)
                   AND ST_DWithin(geom::geography, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, 15)
                 ORDER BY ST_Distance(geom::geography, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) ASC, source_year DESC NULLS LAST
                 LIMIT 1',
                [$lon, $lat, $lon, $lat, $lon, $lat, $lon, $lat],
            );

            if ($spatialCand !== null) {
                $lotKey = ((string) $spatialCand->norm_lot) !== '' ? (string) $spatialCand->norm_lot : 'FID-'.$spatialCand->fid;

                return [[$lotKey => $spatialCand], 'tier5_spatial_point_in_poly', null];
            }
        }

        return [[], null, null];
    }

    /**
     * Compute 4-signal verification score, flags, and final boundary_status.
     *
     * @param  array<string, mixed>  $ctx
     * @return array{status: string, confidence: int, checks: array<string, mixed>}
     */
    private function evaluateBoundaryVerification(
        array $ctx,
        string $winningTier,
        float $geomAreaM2,
        ?float $declaredAreaM2,
        ?bool $pointContains,
        ?float $pointDistM,
        bool $jgwAvailable,
        ?bool $jgwOverlaps,
        int $numPolys,
        float $maxDiameterM,
        int $matchedLotCount,
    ): array {
        $flags = [];

        $pointInside = $pointContains === true || ($pointDistM !== null && $pointDistM <= 15.0);
        if ($pointDistM !== null && ! $pointInside) {
            $flags[] = 'point_outside_boundary';
        }

        $areaRatio = null;
        if ($declaredAreaM2 !== null && $declaredAreaM2 > 1.0 && $geomAreaM2 > 0.0) {
            $areaRatio = round($geomAreaM2 / $declaredAreaM2, 3);
            if ($areaRatio < 0.50 || $areaRatio > 2.00) {
                $flags[] = 'area_mismatch';
            }
        }

        if ($jgwAvailable && $jgwOverlaps === false) {
            $flags[] = 'jgw_no_overlap';
        }

        if (! empty($ctx['uses_temporary_lot'])) {
            $flags[] = 'temporary_lot_reference';
        }

        if ($winningTier === 'tier5_spatial_point_in_poly') {
            $flags[] = 'point_fallback_no_title_lot';
        } elseif ($winningTier === 'tier4_fallback_lot') {
            $flags[] = 'matched_via_old_lot';
        }

        if ($numPolys > 4 || $maxDiameterM > 1500.0) {
            $flags[] = 'fragmented_or_wide_geometry';
        }

        $score = match ($winningTier) {
            'tier1_exact_dms' => 65,
            'tier2_dm_match' => 58,
            'tier3_daerah_or_near_lot' => 55,
            'tier4_fallback_lot' => 45,
            default => 30,
        };

        if ($pointInside) {
            $score += 20;
        } elseif ($pointDistM !== null && $pointDistM > 100.0) {
            $score -= 35;
        } elseif ($pointDistM !== null) {
            $score -= 15;
        }

        if ($areaRatio !== null) {
            if ($areaRatio >= 0.80 && $areaRatio <= 1.25) {
                $score += 15;
            } elseif ($areaRatio >= 0.65 && $areaRatio <= 1.50) {
                $score += 5;
            } elseif ($areaRatio < 0.50 || $areaRatio > 2.00) {
                $score -= 25;
            }
        }

        if ($jgwAvailable) {
            $score += $jgwOverlaps === true ? 10 : -20;
        }

        if (! empty($ctx['uses_temporary_lot'])) {
            $score -= 25;
        }

        if ($numPolys > 4 || $maxDiameterM > 1500.0) {
            $score -= 15;
        }

        $confidence = max(0, min(100, $score));

        $strongTier = in_array($winningTier, ['tier1_exact_dms', 'tier2_dm_match', 'tier3_daerah_or_near_lot'], true);
        $areaAcceptable = $areaRatio === null || ($areaRatio >= 0.70 && $areaRatio <= 1.40);

        $status = ($flags === [] && $strongTier && $pointInside && $areaAcceptable && $confidence >= 75)
            ? Site::BOUNDARY_STATUS_AUTO_VERIFIED
            : Site::BOUNDARY_STATUS_NEEDS_REVIEW;

        return [
            'status' => $status,
            'confidence' => $confidence,
            'checks' => [
                'point_inside' => $pointInside,
                'point_distance_m' => $pointDistM,
                'declared_area_m2' => $declaredAreaM2 !== null ? round($declaredAreaM2, 2) : null,
                'geometry_area_m2' => round($geomAreaM2, 2),
                'area_ratio' => $areaRatio,
                'jgw_available' => $jgwAvailable,
                'jgw_overlaps' => $jgwOverlaps,
                'num_polygons' => $numPolys,
                'max_diameter_m' => round($maxDiameterM, 2),
                'matched_lot_count' => $matchedLotCount,
                'parsed_primary_lots' => $ctx['primary_lots'],
                'parsed_fallback_lots' => $ctx['fallback_lots'],
                'uses_temporary_lot' => (bool) ($ctx['uses_temporary_lot'] ?? false),
                'temporary_lot_only' => (bool) ($ctx['temporary_lot_only'] ?? false),
                'flags' => $flags,
            ],
        ];
    }

    private function resolveJgwPolygonWkt(Application $application): ?string
    {
        $layout = $this->boundaryService->georeferencedLayoutFor($application);
        if ($layout === null || ! isset($layout['corners']) || count($layout['corners']) !== 4) {
            return null;
        }

        $coords = [];
        foreach ($layout['corners'] as $pt) {
            $coords[] = sprintf('%F %F', (float) $pt[0], (float) $pt[1]);
        }
        $coords[] = $coords[0];

        return 'POLYGON(('.implode(', ', $coords).'))';
    }

    /**
     * @param  array<string, object>  $matchedLots
     */
    private function syncApplicationLots(string $applicationId, array $matchedLots, mixed $now): int
    {
        $existingLotIds = DB::table('core.application_lots')
            ->where('application_id', $applicationId)
            ->pluck('lot_id')
            ->all();

        if ($existingLotIds !== []) {
            DB::table('core.application_lots')->where('application_id', $applicationId)->delete();
            DB::table('core.lots')->whereIn('id', $existingLotIds)->delete();
        }

        $synced = 0;
        foreach ($matchedLots as $lotKey => $cand) {
            $lotNumber = ((string) $cand->norm_lot) !== '' ? (string) $cand->norm_lot : (string) $lotKey;
            $daerahCode = (string) ($cand->norm_daerah ?? '');
            $mukimCode = (string) ($cand->norm_mukim ?? '');
            $seksyenCode = (string) ($cand->norm_seksyen ?? '000');

            $district = $this->formatDistrictName($daerahCode) ?? 'Seberang Perai Tengah';
            $mukim = $this->formatMukimName($daerahCode, $mukimCode, $seksyenCode) ?? 'Mukim Tidak Dinyatakan';
            $section = ($seksyenCode !== '' && $seksyenCode !== '000')
                ? 'Seksyen '.ltrim($seksyenCode, '0')
                : null;
            $area = isset($cand->area) && (float) $cand->area > 0 ? round((float) $cand->area, 2) : null;

            $lotId = (string) Str::ulid();
            DB::table('core.lots')->insert([
                'id' => $lotId,
                'lot_number' => $lotNumber,
                'lot_type' => 'Lot',
                'section' => $section,
                'mukim' => $mukim,
                'district' => $district,
                'state' => 'Pulau Pinang',
                'land_area' => $area,
                'land_area_unit' => $area !== null ? 'm²' : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('core.application_lots')->insert([
                'application_id' => $applicationId,
                'lot_id' => $lotId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $synced++;
        }

        return $synced;
    }

    private function formatDistrictName(string $daerahCode): ?string
    {
        return match ($daerahCode) {
            '01' => 'Seberang Perai Tengah',
            '02' => 'Seberang Perai Utara',
            '03' => 'Seberang Perai Selatan',
            default => null,
        };
    }

    private function formatMukimName(string $daerahCode, string $mukimCode, string $seksyenCode): ?string
    {
        $m = (int) $mukimCode;
        if ($m >= 1 && $m <= 21) {
            return 'Mukim '.$m;
        }

        $bandar = match ($daerahCode.':'.$mukimCode) {
            '01:40' => 'Bandar Bukit Mertajam',
            '01:41' => 'Bandar Perai',
            '01:42' => 'Bandar Alma',
            '01:43' => 'Bandar Bukit Minyak',
            '01:44' => 'Bandar Bukit Tengah',
            '01:45' => 'Bandar Perda',
            '01:46' => 'Bandar Seberang Jaya',
            '02:40' => 'Bandar Butterworth',
            '02:41' => 'Bandar Kepala Batas',
            '02:42' => 'Bandar Sungai Dua',
            '02:43' => 'Bandar Teluk Air Tawar',
            '02:44' => 'Bandar Bertam',
            '02:45' => 'Bandar Tasek Gelugor',
            '02:46' => 'Bandar Pokok Sena',
            '02:47' => 'Bandar Ara Kuda',
            '03:40' => 'Bandar Nibong Tebal',
            '03:41' => 'Bandar Sungai Bakap',
            '03:42' => 'Bandar Jawi',
            '03:43' => 'Bandar Cassia',
            '03:44' => 'Bandar Simpang Ampat',
            '03:45' => 'Bandar Tasek Mutiara',
            default => null,
        };

        if ($bandar !== null && $seksyenCode !== '' && $seksyenCode !== '000') {
            return $bandar.' Seksyen '.ltrim($seksyenCode, '0');
        }

        return $bandar;
    }

    private function trimLotSegment(string $segment): string
    {
        return preg_split('/\b(?:MUKIM|MK|SEKSYEN|SEK|TINGKAT|UNIT|BLOK|FASA|JALAN|JLN|LORONG|LRG|TAMAN|TMN|BANDAR|PEKAN|DAERAH|UNTUK|TETUAN|DENGAN|KEPADA|BAGI|MELALUI|BERTARIKH|PADA|DLM|BIL|SEBERANG|PULAU|NEGERI|KAMPUNG|KG|PERMATANG|SUNGAI|SG|BUKIT|BKT|TELUK|CHANGKAT|PLOT|PELOT|SEMENTARA)\b/u', $segment)[0] ?? $segment;
    }

    /**
     * @return list<string>
     */
    private function parseLotTokens(string $text): array
    {
        $lots = [];

        // Expand ranges BEFORE replacing "LOT" with commas so "LOT 2565 - LOT 2569" expands properly.
        $text = preg_replace_callback(
            '/\b(\d{1,6})\s*(?:-|HINGGA|KE)\s*(?:(?:LOT-LOT|LOT|NO\.?)\s*)*(\d{1,6})\b/u',
            function (array $m): string {
                $start = (int) $m[1];
                $end = (int) $m[2];
                if ($end >= $start && ($end - $start) <= 100) {
                    return implode(',', range($start, $end));
                }

                return $m[1].','.$m[2];
            },
            $text,
        ) ?? $text;

        $text = preg_replace('/\b(?:DAN|SERTA|ATAU|SEBAHAGIAN|SBHGN|BHGN|LOT-LOT|LOT|NO\.?)\b/u', ',', $text) ?? $text;

        foreach (preg_split('/[,&\/]+/u', $text) ?: [] as $part) {
            $part = trim($part);
            if (preg_match('/^0*(\d{1,6})\b/', $part, $m)) {
                $num = ltrim($m[1], '0');
                if ($num !== '') {
                    $lots[] = $num;
                }
            }
        }

        return $lots;
    }

    private function resolvePsqlBinary(string $ogr): string
    {
        foreach (['psql.exe', 'psql'] as $name) {
            $candidate = dirname($ogr).DIRECTORY_SEPARATOR.$name;
            if (dirname($ogr) !== '.' && is_file($candidate)) {
                return $candidate;
            }
        }

        return 'psql';
    }
}
