<?php

declare(strict_types=1);

namespace App\Services\Gis;

use App\Models\BangunanApplication;
use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BangunanCadastralBoundaryService
{
    public function __construct(
        private readonly PkmCadastralBoundaryService $pkmCadastralService,
    ) {}

    /**
     * Generate and verify site boundaries (core.sites.boundary), centroid points (longitude/latitude/location),
     * and cadastral lots (core.lots) for iNDECS Building applications (PB, PBK, PBS, PMT, TEL) by:
     * 1. Tier 0: Linking to a verified / geolocated PKM application via pmn_no_rjk_perancang or title planning ref
     * 2. Tiers 1–4: Matching final cadastral lot numbers from pmn_no_lot / core.lots / title against Complete_Cadastral
     * 3. Sibling inheritance: Propagating high-confidence boundaries across shared file_reference (pmn_no_rujukan)
     *
     * Strictly flags PT / Plot / Lot Sementara references and ambiguous multi-mukim matches for officer review.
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
     *     tier0_linked_pkm: int,
     *     tier1_exact_dms: int,
     *     tier2_dm_match: int,
     *     tier3_daerah_only: int,
     *     tier4_fallback_lot: int,
     *     tier5_shared_file_sibling: int,
     *     unmatched: int,
     *     fallback_points_generated: int,
     *     point_via_road: int,
     *     point_via_tempat: int,
     *     point_via_mukim_centroid: int
     * }
     */
    public function generateForAllBangunan(
        ?string $gdbPath = null,
        bool $reloadCadastral = false,
        bool $overwriteExisting = false,
        bool $includeOfficerVerified = false,
    ): array {
        return $this->generateForDepartment(
            departmentId: 'JBANG',
            types: BangunanApplication::TYPES,
            gdbPath: $gdbPath,
            reloadCadastral: $reloadCadastral,
            overwriteExisting: $overwriteExisting,
            includeOfficerVerified: $includeOfficerVerified,
            joinLegacyBangunan: true,
        );
    }

    /**
     * Generate and verify PostGIS site boundaries, centroid coordinates, and cadastral lots
     * for any department's application types (JBANG, JKEJ, JLAND).
     *
     * @param  list<string>  $types
     * @return array<string, int>
     */
    public function generateForDepartment(
        string $departmentId,
        array $types,
        ?string $gdbPath = null,
        bool $reloadCadastral = false,
        bool $overwriteExisting = false,
        bool $includeOfficerVerified = false,
        bool $joinLegacyBangunan = false,
    ): array {
        $cadastralCount = $this->pkmCadastralService->ensureCadastralLayerLoaded(
            $gdbPath ?? PkmCadastralBoundaryService::DEFAULT_GDB_PATH,
            PkmCadastralBoundaryService::DEFAULT_LAYER_NAME,
            $reloadCadastral,
        );

        $pkmLookup = $this->buildPkmBoundaryIndex();
        $caseSiblingLookup = $this->buildDevelopmentCaseBoundaryIndex();

        $query = DB::table('core.applications as a')
            ->join('core.application_sites as asite', function ($join): void {
                $join->on('asite.application_id', '=', 'a.id')
                    ->where('asite.is_primary', '=', true);
            })
            ->join('core.sites as s', 's.id', '=', 'asite.site_id')
            ->where('a.responsible_department_id', $departmentId)
            ->whereIn('a.application_type_id', $types)
            ->when(! $includeOfficerVerified, fn ($q) => $q->where('s.boundary_status', '!=', Site::BOUNDARY_STATUS_OFFICER_VERIFIED))
            ->when(! $overwriteExisting, fn ($q) => $q->whereNull('s.boundary'));

        if ($joinLegacyBangunan) {
            $query->leftJoin('bangunan.app_pb_legacy_records as l', 'l.application_id', '=', 'a.id')
                ->select([
                    'a.id as application_id',
                    'a.development_case_id',
                    'a.application_type_id',
                    'a.application_reference',
                    'a.external_reference',
                    'a.title',
                    'l.legacy_pmn_id',
                    'l.file_reference',
                    'l.source_payload',
                    's.id as site_id',
                    's.district',
                    's.mukim',
                    's.development_address',
                    's.site_area',
                ])
                ->orderByRaw('COALESCE(l.legacy_pmn_id, 999999999) ASC, a.id ASC');
        } else {
            $query->select([
                'a.id as application_id',
                'a.development_case_id',
                'a.application_type_id',
                'a.application_reference',
                'a.external_reference',
                'a.title',
                DB::raw('NULL::bigint as legacy_pmn_id'),
                DB::raw('NULL::varchar as file_reference'),
                DB::raw('NULL::jsonb as source_payload'),
                's.id as site_id',
                's.district',
                's.mukim',
                's.development_address',
                's.site_area',
            ])->orderBy('a.id');
        }

        $apps = $query->get();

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
            'tier0_linked_pkm' => 0,
            'tier1_exact_dms' => 0,
            'tier2_dm_match' => 0,
            'tier3_daerah_only' => 0,
            'tier4_fallback_lot' => 0,
            'tier5_shared_file_sibling' => 0,
            'unmatched' => 0,
            'fallback_points_generated' => 0,
            'point_via_road' => 0,
            'point_via_tempat' => 0,
            'point_via_mukim_centroid' => 0,
        ];

        // Track resolved boundaries by normalised file_reference (pmn_no_rujukan) so sibling applications
        // on the same file that lack a lot number can inherit their sibling's boundary.
        $resolvedByFileRef = [];
        $deferredForSibling = [];

        foreach ($apps->chunk(250) as $chunk) {
            $appIds = $chunk->pluck('application_id')->all();

            // Preload existing core.lots for native / non-legacy applications
            $existingLotsByApp = DB::table('core.application_lots as al')
                ->join('core.lots as lot', 'lot.id', '=', 'al.lot_id')
                ->whereIn('al.application_id', $appIds)
                ->select('al.application_id', 'lot.lot_number', 'lot.section', 'lot.mukim', 'lot.district')
                ->get()
                ->groupBy('application_id');

            // Batch-collect all candidate lot numbers across this 250-app chunk so we query core.complete_cadastral ONCE per chunk!
            $chunkContexts = [];
            $chunkLotNumbers = [];

            foreach ($chunk as $appRow) {
                $payload = is_string($appRow->source_payload)
                    ? (json_decode($appRow->source_payload, true) ?: [])
                    : [];

                $nativeLots = ($existingLotsByApp->get($appRow->application_id) ?? collect())
                    ->pluck('lot_number')
                    ->all();

                $ctx = $this->parseBangunanContext(
                    title: (string) $appRow->title,
                    payload: $payload,
                    siteDistrict: $appRow->district !== null ? (string) $appRow->district : null,
                    siteMukim: $appRow->mukim !== null ? (string) $appRow->mukim : null,
                    siteAddress: $appRow->development_address !== null ? (string) $appRow->development_address : null,
                    nativeLots: $nativeLots,
                );

                $chunkContexts[$appRow->application_id] = $ctx;
                foreach ($ctx['primary_lots'] as $l) {
                    $chunkLotNumbers[$l] = true;
                }
                foreach ($ctx['fallback_lots'] as $l) {
                    $chunkLotNumbers[$l] = true;
                }
            }

            $cadastralByLot = $this->fetchCadastralCandidatesByLot(array_keys($chunkLotNumbers));

            DB::transaction(function () use ($chunk, $chunkContexts, $cadastralByLot, $pkmLookup, $caseSiblingLookup, &$stats, &$resolvedByFileRef, &$deferredForSibling): void {
                $now = now();

                foreach ($chunk as $appRow) {
                    $ctx = $chunkContexts[$appRow->application_id];

                    if ($ctx['uses_temporary_lot']) {
                        $stats['temporary_lot_flagged']++;
                    }

                    // 1. Check Tier 0: Linked PKM reference OR shared Development Case sibling with a verified boundary
                    $linkedPkm = $this->resolveLinkedPkm($ctx['planning_ref_stems'], $pkmLookup);
                    if ($linkedPkm === null && ! empty($appRow->development_case_id) && isset($caseSiblingLookup[$appRow->development_case_id])) {
                        $linkedPkm = $caseSiblingLookup[$appRow->development_case_id];
                    }

                    // 2. Match cadastral lots if final lot numbers exist
                    [$matchedLots, $winningTier, $hasAmbiguity] = $this->matchCadastralLots(
                        $ctx,
                        $cadastralByLot,
                        $linkedPkm,
                    );

                    // Decide between Tier 0 (PKM boundary) and Tiers 1–4 (Cadastral lots):
                    // - If no cadastral lots matched (e.g., temporary PT lot or missing lot), use Tier 0 PKM boundary if available!
                    // - If Tier 0 PKM is officer_verified and cadastral match is weak (tier3/tier4 or partial), prefer Tier 0 PKM.
                    $usePkmBoundary = false;
                    if ($linkedPkm !== null) {
                        if ($matchedLots === [] || $winningTier === null) {
                            $usePkmBoundary = true;
                        } elseif (
                            $linkedPkm->boundary_status === Site::BOUNDARY_STATUS_OFFICER_VERIFIED
                            && ! in_array($winningTier, ['tier1_exact_dms', 'tier2_dm_match'], true)
                        ) {
                            $usePkmBoundary = true;
                        }
                    }

                    if ($usePkmBoundary && $linkedPkm !== null) {
                        $pkmIsVerified = in_array($linkedPkm->boundary_status, [
                            Site::BOUNDARY_STATUS_OFFICER_VERIFIED,
                            Site::BOUNDARY_STATUS_AUTO_VERIFIED,
                        ], true);

                        $flags = [];
                        if (! $pkmIsVerified) {
                            $flags[] = 'linked_from_pkm_needs_review';
                        }
                        if ($ctx['uses_temporary_lot']) {
                            $flags[] = 'temporary_lot_reference';
                        }

                        $status = ($pkmIsVerified && ! $ctx['uses_temporary_lot'])
                            ? Site::BOUNDARY_STATUS_AUTO_VERIFIED
                            : Site::BOUNDARY_STATUS_NEEDS_REVIEW;
                        $confidence = $pkmIsVerified
                            ? max(78, min(95, (int) ($linkedPkm->boundary_confidence ?? 85)))
                            : 65;

                        $checks = [
                            'linked_pkm_application_id' => $linkedPkm->application_id,
                            'linked_pkm_reference' => $linkedPkm->application_reference,
                            'linked_pkm_external_reference' => $linkedPkm->external_reference,
                            'linked_pkm_boundary_status' => $linkedPkm->boundary_status,
                            'geometry_area_m2' => $linkedPkm->area_m2 !== null ? round((float) $linkedPkm->area_m2, 2) : null,
                            'num_polygons' => (int) ($linkedPkm->num_polys ?? 1),
                            'matched_lot_count' => 0,
                            'parsed_primary_lots' => $ctx['primary_lots'],
                            'parsed_fallback_lots' => $ctx['fallback_lots'],
                            'uses_temporary_lot' => $ctx['uses_temporary_lot'],
                            'temporary_lot_only' => $ctx['temporary_lot_only'],
                            'flags' => $flags,
                        ];

                        $this->applySiteBoundaryUpdate(
                            siteId: (string) $appRow->site_id,
                            hex: (string) $linkedPkm->hex,
                            lon: $linkedPkm->lon !== null ? (float) $linkedPkm->lon : null,
                            lat: $linkedPkm->lat !== null ? (float) $linkedPkm->lat : null,
                            areaM2: $linkedPkm->area_m2 !== null ? (float) $linkedPkm->area_m2 : null,
                            currentSiteArea: $appRow->site_area,
                            currentMukim: $appRow->mukim !== null ? (string) $appRow->mukim : null,
                            resolvedMukim: $linkedPkm->mukim !== null ? (string) $linkedPkm->mukim : null,
                            currentDistrict: $appRow->district !== null ? (string) $appRow->district : null,
                            resolvedDistrict: $linkedPkm->district !== null ? (string) $linkedPkm->district : null,
                            status: $status,
                            confidence: $confidence,
                            tier: 'tier0_linked_pkm',
                            checks: $checks,
                            now: $now,
                        );

                        $stats['tier0_linked_pkm']++;
                        $stats['boundaries_generated']++;
                        $stats[$status === Site::BOUNDARY_STATUS_AUTO_VERIFIED ? 'auto_verified' : 'needs_review']++;

                        $fileRefKey = $this->normaliseFileRef((string) ($appRow->file_reference ?: $appRow->external_reference));
                        if ($fileRefKey !== null) {
                            $resolvedByFileRef[$fileRefKey] ??= [
                                'hex' => (string) $linkedPkm->hex,
                                'lon' => $linkedPkm->lon !== null ? (float) $linkedPkm->lon : null,
                                'lat' => $linkedPkm->lat !== null ? (float) $linkedPkm->lat : null,
                                'area_m2' => $linkedPkm->area_m2 !== null ? (float) $linkedPkm->area_m2 : null,
                                'num_polys' => (int) ($linkedPkm->num_polys ?? 1),
                                'mukim' => $linkedPkm->mukim,
                                'district' => $linkedPkm->district,
                                'source_reference' => (string) $appRow->application_reference,
                            ];
                        }

                        continue;
                    }

                    if ($matchedLots === [] || $winningTier === null) {
                        $fileRefKey = $this->normaliseFileRef((string) ($appRow->file_reference ?: $appRow->external_reference));
                        $deferredForSibling[] = [
                            'appRow' => $appRow,
                            'ctx' => $ctx,
                            'fileRefKey' => $fileRefKey,
                        ];

                        continue;
                    }

                    $fids = array_values(array_unique(array_map(fn (object $c): int => (int) $c->fid, $matchedLots)));
                    $fidPlaceholders = implode(',', array_fill(0, count($fids), '?'));

                    $unionRow = DB::selectOne(
                        "WITH u AS (
                            SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Union(geom)), 3)) AS g
                            FROM core.complete_cadastral
                            WHERE fid IN ({$fidPlaceholders}) AND geom IS NOT NULL
                        ),
                        pt AS (
                            SELECT g, ST_PointOnSurface(g) AS p FROM u WHERE g IS NOT NULL AND NOT ST_IsEmpty(g)
                        )
                        SELECT
                            ST_AsHEXEWKB(g) AS hex,
                            ROUND(ST_Area(g::geography)::numeric, 2) AS area_m2,
                            ST_NumGeometries(g) AS num_polys,
                            ROUND(ST_Length(ST_LongestLine(g, g)::geography)::numeric, 2) AS max_diameter_m,
                            ROUND(ST_X(p)::numeric, 7) AS lon,
                            ROUND(ST_Y(p)::numeric, 7) AS lat
                        FROM pt",
                        $fids,
                    );

                    if ($unionRow === null || $unionRow->hex === null) {
                        $deferredForSibling[] = [
                            'appRow' => $appRow,
                            'ctx' => $ctx,
                            'fileRefKey' => $this->normaliseFileRef((string) ($appRow->file_reference ?: $appRow->external_reference)),
                        ];

                        continue;
                    }

                    $eval = $this->evaluateBangunanVerification(
                        ctx: $ctx,
                        winningTier: $winningTier,
                        hasAmbiguity: $hasAmbiguity,
                        geomAreaM2: (float) $unionRow->area_m2,
                        numPolys: (int) $unionRow->num_polys,
                        maxDiameterM: (float) $unionRow->max_diameter_m,
                        matchedLotCount: count($matchedLots),
                        linkedPkm: $linkedPkm,
                    );

                    $stats[$winningTier]++;
                    $stats['boundaries_generated']++;
                    $stats[$eval['status'] === Site::BOUNDARY_STATUS_AUTO_VERIFIED ? 'auto_verified' : 'needs_review']++;

                    $firstLot = reset($matchedLots);
                    $resolvedDistrict = $this->formatDistrictName((string) $firstLot->norm_daerah) ?? $appRow->district;
                    $resolvedMukim = $this->formatMukimName(
                        (string) $firstLot->norm_daerah,
                        (string) $firstLot->norm_mukim,
                        (string) $firstLot->norm_seksyen,
                    ) ?? $appRow->mukim;

                    $this->applySiteBoundaryUpdate(
                        siteId: (string) $appRow->site_id,
                        hex: (string) $unionRow->hex,
                        lon: $unionRow->lon !== null ? (float) $unionRow->lon : null,
                        lat: $unionRow->lat !== null ? (float) $unionRow->lat : null,
                        areaM2: (float) $unionRow->area_m2,
                        currentSiteArea: $appRow->site_area,
                        currentMukim: $appRow->mukim !== null ? (string) $appRow->mukim : null,
                        resolvedMukim: $resolvedMukim !== null ? (string) $resolvedMukim : null,
                        currentDistrict: $appRow->district !== null ? (string) $appRow->district : null,
                        resolvedDistrict: $resolvedDistrict !== null ? (string) $resolvedDistrict : null,
                        status: $eval['status'],
                        confidence: $eval['confidence'],
                        tier: $winningTier,
                        checks: $eval['checks'],
                        now: $now,
                    );

                    $stats['lots_synced'] += $this->syncApplicationLots(
                        (string) $appRow->application_id,
                        $matchedLots,
                        $now,
                    );

                    $fileRefKey = $this->normaliseFileRef((string) ($appRow->file_reference ?: $appRow->external_reference));
                    if ($fileRefKey !== null) {
                        $resolvedByFileRef[$fileRefKey] ??= [
                            'hex' => (string) $unionRow->hex,
                            'lon' => $unionRow->lon !== null ? (float) $unionRow->lon : null,
                            'lat' => $unionRow->lat !== null ? (float) $unionRow->lat : null,
                            'area_m2' => (float) $unionRow->area_m2,
                            'num_polys' => (int) $unionRow->num_polys,
                            'mukim' => $resolvedMukim,
                            'district' => $resolvedDistrict,
                            'source_reference' => (string) $appRow->application_reference,
                        ];
                    }
                }
            });
        }

        // Second pass for applications that had no direct cadastral match:
        // 1. Inherit boundary from a resolved sibling sharing the same file_reference (pmn_no_rujukan) if available
        // 2. Otherwise, resolve a fallback point coordinate (road centroid -> taman/tempat centroid -> mukim/district centroid)
        //    so every application without a polygon boundary still displays a point marker on the map!
        if ($deferredForSibling !== []) {
            $pointFallbacks = $this->buildFallbackPointLookups();

            foreach (array_chunk($deferredForSibling, 250) as $deferredChunk) {
                DB::transaction(function () use ($deferredChunk, $resolvedByFileRef, $pointFallbacks, &$stats): void {
                    $now = now();
                    foreach ($deferredChunk as $item) {
                        $appRow = $item['appRow'];
                        $ctx = $item['ctx'];
                        $fileRefKey = $item['fileRefKey'];

                        if ($fileRefKey !== null && isset($resolvedByFileRef[$fileRefKey])) {
                            $sib = $resolvedByFileRef[$fileRefKey];
                            $flags = [];
                            if ($ctx['uses_temporary_lot']) {
                                $flags[] = 'temporary_lot_reference';
                            }

                            $checks = [
                                'shared_file_reference' => $appRow->file_reference ?: $appRow->external_reference,
                                'inherited_from_application' => $sib['source_reference'],
                                'geometry_area_m2' => $sib['area_m2'] !== null ? round((float) $sib['area_m2'], 2) : null,
                                'num_polygons' => $sib['num_polys'],
                                'matched_lot_count' => 0,
                                'parsed_primary_lots' => $ctx['primary_lots'],
                                'parsed_fallback_lots' => $ctx['fallback_lots'],
                                'uses_temporary_lot' => $ctx['uses_temporary_lot'],
                                'temporary_lot_only' => $ctx['temporary_lot_only'],
                                'flags' => $flags,
                            ];

                            $this->applySiteBoundaryUpdate(
                                siteId: (string) $appRow->site_id,
                                hex: (string) $sib['hex'],
                                lon: $sib['lon'],
                                lat: $sib['lat'],
                                areaM2: $sib['area_m2'],
                                currentSiteArea: $appRow->site_area,
                                currentMukim: $appRow->mukim !== null ? (string) $appRow->mukim : null,
                                resolvedMukim: $sib['mukim'] !== null ? (string) $sib['mukim'] : null,
                                currentDistrict: $appRow->district !== null ? (string) $appRow->district : null,
                                resolvedDistrict: $sib['district'] !== null ? (string) $sib['district'] : null,
                                status: Site::BOUNDARY_STATUS_NEEDS_REVIEW,
                                confidence: 70,
                                tier: 'tier5_shared_file_sibling',
                                checks: $checks,
                                now: $now,
                            );

                            $stats['tier5_shared_file_sibling']++;
                            $stats['boundaries_generated']++;
                            $stats['needs_review']++;
                        } else {
                            $this->recordUnmatchedSite($appRow, $ctx, $pointFallbacks, $stats, $now);
                        }
                    }
                });
            }
        }

        return $stats;
    }

    /**
     * Extract Daerah, Mukim, Seksyen, final Cadastral Lots, temporary lot flags, and PKM reference stems
     * from a Bangunan application's legacy payload, structured site fields, native lots, and project title.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $nativeLots
     * @return array{
     *     daerah: ?string,
     *     mukims: list<string>,
     *     seksyens: list<string>,
     *     primary_lots: list<string>,
     *     fallback_lots: list<string>,
     *     uses_temporary_lot: bool,
     *     temporary_lot_only: bool,
     *     planning_ref_stems: list<string>
     * }
     */
    public function parseBangunanContext(
        string $title,
        array $payload = [],
        ?string $siteDistrict = null,
        ?string $siteMukim = null,
        ?string $siteAddress = null,
        array $nativeLots = [],
    ): array {
        // 1. Resolve Daerah code ('01' SPT, '02' SPU, '03' SPS)
        $daerahCode = match (strtoupper(trim((string) ($payload['sd_daerah_kod'] ?? '')))) {
            'T', '01', '1' => '01',
            'U', '02', '2' => '02',
            'S', '03', '3' => '03',
            default => null,
        };

        if ($daerahCode === null && $siteDistrict !== null) {
            $daerahCode = match ($siteDistrict) {
                'Seberang Perai Tengah' => '01',
                'Seberang Perai Utara' => '02',
                'Seberang Perai Selatan' => '03',
                default => null,
            };
        }

        // 2. Parse sd_mukim / siteMukim (handles '13i', '1i', '11i', '6i', 'sek1'..'sek6', 'Mukim 13', 'Bandar ...')
        $structuredMukims = [];
        $structuredSeksyens = [];

        foreach ([(string) ($payload['sd_mukim'] ?? ''), (string) ($siteMukim ?? '')] as $rawM) {
            $rawM = trim($rawM);
            if ($rawM === '' || $rawM === 'Tidak direkodkan') {
                continue;
            }
            if (preg_match('/^sek\s*(\d{1,2})$/i', $rawM, $m)) {
                $structuredMukims[] = '40';
                $structuredSeksyens[] = sprintf('%03d', (int) $m[1]);
            } elseif (preg_match('/^(\d{1,2})i?$/i', $rawM, $m)) {
                $num = (int) $m[1];
                if (($num >= 1 && $num <= 21) || ($num >= 40 && $num <= 47)) {
                    $structuredMukims[] = sprintf('%02d', $num);
                }
            } elseif (preg_match('/\bMUKIM\s*(\d{1,2})\b/i', $rawM, $m)) {
                $num = (int) $m[1];
                if ($num >= 1 && $num <= 21) {
                    $structuredMukims[] = sprintf('%02d', $num);
                }
            }
        }

        // 3. Parse title + address context using PkmCadastralBoundaryService's battle-tested parser
        $combinedText = trim($title.($siteAddress ? "\n".$siteAddress : ''));
        $titleCtx = $this->pkmCadastralService->parseTitleAndContext(
            $combinedText,
            ['daerah' => $daerahCode],
            $siteDistrict,
        );

        $daerah = $daerahCode ?? $titleCtx['daerah'];
        $mukims = array_values(array_unique(array_merge($structuredMukims, $titleCtx['mukims'])));
        $seksyens = array_values(array_unique(array_merge($structuredSeksyens, $titleCtx['seksyens'])));

        if ($seksyens !== [] && $mukims === []) {
            $mukims[] = '40';
        }

        // 4. Parse explicit lot column (pmn_no_lot and/or native core.lots)
        $rawLotSources = [];
        $pmnNoLot = trim((string) ($payload['pmn_no_lot'] ?? ''));
        if ($pmnNoLot !== '' && ! in_array(strtoupper($pmnNoLot), ['-', '--', '---', '.', 'TIADA', 'N/A', 'NIL'], true)) {
            $rawLotSources[] = $pmnNoLot;
        }
        foreach ($nativeLots as $nl) {
            $nl = trim((string) $nl);
            if ($nl !== '' && ! in_array($nl, $rawLotSources, true)) {
                $rawLotSources[] = $nl;
            }
        }

        $explicitFinalLots = [];
        $explicitTempFlag = false;

        foreach ($rawLotSources as $rawLotStr) {
            $parsedExplicit = $this->parseExplicitLotField($rawLotStr);
            if ($parsedExplicit['uses_temporary']) {
                $explicitTempFlag = true;
            }
            foreach ($parsedExplicit['final_lots'] as $fl) {
                $explicitFinalLots[] = $fl;
            }
        }

        $explicitFinalLots = array_values(array_unique($explicitFinalLots));

        // Combine explicit final lots with title final lots:
        // - If explicit final lots exist, they lead; any additional title primary lots are also included if reasonable (<= 30)
        // - If pmn_no_lot was a temporary PT/Plot (e.g. "PLOT PF 3D" or "PT 1495") but the title gives "(LOT 20566)",
        //   titleCtx['primary_lots'] rescues the final cadastral lot!
        $primaryLots = array_values(array_unique(array_merge($explicitFinalLots, $titleCtx['primary_lots'])));
        $fallbackLots = array_values(array_unique(array_diff($titleCtx['fallback_lots'], $primaryLots)));

        $usesTemporaryLot = $explicitTempFlag || $titleCtx['uses_temporary_lot'];

        // Note: In Building applications, industrial lots frequently cite both Plot/PT and final Lot, e.g.:
        // "DI ATAS PLOT PF 3D (LOT 20566), MUKIM 13" or "DI NO. PMT 1169 (LOT 20004)".
        // If we have an explicit final lot (either from pmn_no_lot or title), it is not temporary_lot_only.
        $temporaryLotOnly = $usesTemporaryLot && $primaryLots === [];

        // 5. Extract Planning (PKM) reference stems from pmn_no_rjk_perancang and title
        $stems = [];
        foreach ([(string) ($payload['pmn_no_rjk_perancang'] ?? ''), $title] as $refText) {
            foreach ($this->extractPlanningRefStems($refText) as $stem) {
                $stems[$stem] = true;
            }
        }

        return [
            'daerah' => $daerah,
            'mukims' => $mukims,
            'seksyens' => $seksyens,
            'primary_lots' => $primaryLots,
            'fallback_lots' => $fallbackLots,
            'uses_temporary_lot' => $usesTemporaryLot,
            'temporary_lot_only' => $temporaryLotOnly,
            'planning_ref_stems' => array_keys($stems),
        ];
    }

    /**
     * Parse an explicit pmn_no_lot value (e.g. "4422", "1138&1146", "3064-3074", "PT4243", "PLOT 119", "PT 134 (LOT 20566)").
     *
     * @return array{final_lots: list<string>, uses_temporary: bool}
     */
    public function parseExplicitLotField(string $raw): array
    {
        $u = mb_strtoupper(trim($raw), 'UTF-8');
        $u = str_replace(['–', '—', '−'], '-', $u);

        $usesTemp = (bool) preg_match('/\b(?:P\.?\s*T\.?\s*D?\s*\d|PLOT|PELOT|SEMENTARA|HSD|H\.?S\.?\(?D\)?|H\.?S\.?\(?M\)?|HSM|PMT)\b/u', $u);

        // Strip out PT / Plot / HSD / HSM / PMT tokens so their numbers are never treated as final cadastral lots
        $cleaned = preg_replace(
            '/\b(?:LOT\s+)?(?:P\.?\s*T\.?\s*D?|PLOT|PELOT|PMT|HSD|H\.?S\.?\(?D\)?|HSM|H\.?S\.?\(?M\)?)\s*[A-Z0-9\/\-]+/u',
            ' ',
            $u,
        ) ?? $u;

        // Expand bounded numeric ranges like "3064-3074" or "6106-6136" (up to 100 lots)
        // Guard against unit/storey numbers like "14-1" or "1-01" where end < start!
        $cleaned = preg_replace_callback(
            '/\b(\d{1,6})\s*(?:-|HINGGA|KE)\s*(?:(?:LOT|NO\.?)\s*)*(\d{1,6})\b/u',
            function (array $m): string {
                $start = (int) $m[1];
                $end = (int) $m[2];
                if ($end > $start && ($end - $start) <= 100) {
                    return implode(',', range($start, $end));
                }

                return ' ';
            },
            $cleaned,
        ) ?? $cleaned;

        $cleaned = preg_replace('/\b(?:DAN|SERTA|ATAU|SEBAHAGIAN|SBHGN|BHGN|LOT-LOT|LOT|NO\.?)\b/u', ',', $cleaned) ?? $cleaned;

        $finalLots = [];
        foreach (preg_split('/[\s,&\/;()]+/u', $cleaned, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $token = trim($token);
            if (preg_match('/^0*(\d{1,6})$/', $token, $m)) {
                $num = ltrim($m[1], '0');
                if ($num !== '' && (int) $num > 0) {
                    $finalLots[] = $num;
                }
            }
        }

        return [
            'final_lots' => array_values(array_unique($finalLots)),
            'uses_temporary' => $usesTemp,
        ];
    }

    /**
     * Extract normalised planning file stems such as "70/39-6/117" or "71/3-31/355" or "MJKP/2007/325"
     * from a reference string or title.
     *
     * @return list<string>
     */
    public function extractPlanningRefStems(string $text): array
    {
        $u = mb_strtoupper(trim($text), 'UTF-8');
        if ($u === '' || $u === '-') {
            return [];
        }

        $stems = [];
        if (preg_match_all('/\b(70|71)\s*\/\s*(\d{1,3})\s*-\s*(\d{1,3})\s*\/\s*(\d{1,5})\b/u', $u, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $stems[] = $m[1].'/'.ltrim($m[2], '0').'-'.ltrim($m[3], '0').'/'.ltrim($m[4], '0');
            }
        }

        if (preg_match_all('/\bMJKP\s*\/\s*(\d{4})\s*\/\s*0*(\d{1,5})\b/u', $u, $mMatches, PREG_SET_ORDER)) {
            foreach ($mMatches as $m) {
                $stems[] = 'MJKP/'.$m[1].'/'.$m[2];
            }
        }

        if (preg_match_all('/\bPKM\s*\/\s*(\d{4})\s*\/\s*0*(\d{1,5})\b/u', $u, $pMatches, PREG_SET_ORDER)) {
            foreach ($pMatches as $m) {
                $stems[] = 'PKM/'.$m[1].'/'.$m[2];
            }
        }

        return array_values(array_unique($stems));
    }

    /**
     * Build an in-memory lookup of PKM applications that already have a boundary in core.sites,
     * keyed by normalised planning file stem.
     *
     * @return array<string, object>
     */
    private function buildPkmBoundaryIndex(): array
    {
        $rows = DB::select("
            SELECT
                a.id AS application_id,
                a.application_reference,
                a.external_reference,
                p.legacy_no_fail,
                s.district,
                s.mukim,
                s.boundary_status,
                s.boundary_confidence,
                ST_AsHEXEWKB(s.boundary) AS hex,
                ROUND(ST_Area(s.boundary::geography)::numeric, 2) AS area_m2,
                ST_NumGeometries(s.boundary) AS num_polys,
                ROUND(ST_X(ST_PointOnSurface(s.boundary))::numeric, 7) AS lon,
                ROUND(ST_Y(ST_PointOnSurface(s.boundary))::numeric, 7) AS lat
            FROM core.applications a
            JOIN perancang.app_pkm_applications p ON p.application_id = a.id
            JOIN core.application_sites asite ON asite.application_id = a.id AND asite.is_primary = true
            JOIN core.sites s ON s.id = asite.site_id
            WHERE a.application_type_id = 'PKM'
              AND s.boundary IS NOT NULL
        ");

        $index = [];
        foreach ($rows as $r) {
            $stems = array_merge(
                $this->extractPlanningRefStems((string) ($r->application_reference ?? '')),
                $this->extractPlanningRefStems((string) ($r->external_reference ?? '')),
                $this->extractPlanningRefStems((string) ($r->legacy_no_fail ?? '')),
            );

            foreach (array_unique($stems) as $stem) {
                if (! isset($index[$stem])) {
                    $index[$stem] = $r;

                    continue;
                }
                // Prefer officer_verified > auto_verified > needs_review
                $existingRank = $this->statusRank((string) $index[$stem]->boundary_status);
                $newRank = $this->statusRank((string) $r->boundary_status);
                if ($newRank > $existingRank) {
                    $index[$stem] = $r;
                }
            }
        }

        return $index;
    }

    /**
     * Index resolved PKM / Bangunan boundaries by development_case_id for cross-department sibling inheritance.
     *
     * @return array<string, object>
     */
    private function buildDevelopmentCaseBoundaryIndex(): array
    {
        $rows = DB::select('
            SELECT
                a.id AS application_id,
                a.development_case_id,
                a.application_reference,
                a.external_reference,
                s.district,
                s.mukim,
                s.boundary_status,
                s.boundary_confidence,
                ST_AsHEXEWKB(s.boundary) AS hex,
                ROUND(ST_Area(s.boundary::geography)::numeric, 2) AS area_m2,
                ST_NumGeometries(s.boundary) AS num_polys,
                ROUND(ST_X(ST_PointOnSurface(s.boundary))::numeric, 7) AS lon,
                ROUND(ST_Y(ST_PointOnSurface(s.boundary))::numeric, 7) AS lat
            FROM core.applications a
            JOIN core.application_sites asite ON asite.application_id = a.id AND asite.is_primary = true
            JOIN core.sites s ON s.id = asite.site_id
            WHERE a.development_case_id IS NOT NULL
              AND s.boundary IS NOT NULL
        ');

        $index = [];
        foreach ($rows as $r) {
            $caseId = (string) $r->development_case_id;
            if (! isset($index[$caseId]) || $this->statusRank((string) $r->boundary_status) > $this->statusRank((string) $index[$caseId]->boundary_status)) {
                $index[$caseId] = $r;
            }
        }

        return $index;
    }

    private function statusRank(string $status): int
    {
        return match ($status) {
            Site::BOUNDARY_STATUS_OFFICER_VERIFIED => 3,
            Site::BOUNDARY_STATUS_AUTO_VERIFIED => 2,
            Site::BOUNDARY_STATUS_NEEDS_REVIEW => 1,
            default => 0,
        };
    }

    /**
     * @param  list<string>  $stems
     * @param  array<string, object>  $pkmLookup
     */
    private function resolveLinkedPkm(array $stems, array $pkmLookup): ?object
    {
        $best = null;
        foreach ($stems as $stem) {
            if (! isset($pkmLookup[$stem])) {
                continue;
            }
            $cand = $pkmLookup[$stem];
            if ($best === null || $this->statusRank((string) $cand->boundary_status) > $this->statusRank((string) $best->boundary_status)) {
                $best = $cand;
            }
        }

        return $best;
    }

    /**
     * Batch-fetch cadastral lot candidates for an entire chunk of lot numbers.
     *
     * @param  list<string>  $lotNumbers
     * @return array<string, list<object>>
     */
    private function fetchCadastralCandidatesByLot(array $lotNumbers): array
    {
        if ($lotNumbers === []) {
            return [];
        }

        $byLot = [];
        foreach (array_chunk($lotNumbers, 500) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '?'));
            $rows = DB::select(
                "SELECT fid, norm_daerah, norm_mukim, norm_seksyen, norm_lot, upi, area, source_year,
                        ST_X(ST_PointOnSurface(geom)) AS lon,
                        ST_Y(ST_PointOnSurface(geom)) AS lat
                 FROM core.complete_cadastral
                 WHERE norm_lot IN ({$placeholders}) AND geom IS NOT NULL",
                $batch,
            );

            foreach ($rows as $r) {
                $byLot[(string) $r->norm_lot][] = $r;
            }
        }

        return $byLot;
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
     * @param  array<string, list<object>>  $cadastralByLot
     * @return array{0: array<string, object>, 1: ?string, 2: bool}
     */
    private function matchCadastralLots(array $ctx, array $cadastralByLot, ?object $linkedPkm): array
    {
        $matchedByLot = [];
        $winningTier = null;
        $hasAmbiguity = false;

        $anchorLon = $linkedPkm !== null && $linkedPkm->lon !== null ? (float) $linkedPkm->lon : null;
        $anchorLat = $linkedPkm !== null && $linkedPkm->lat !== null ? (float) $linkedPkm->lat : null;

        foreach (['primary' => $ctx['primary_lots'], 'fallback' => $ctx['fallback_lots']] as $groupType => $lotList) {
            if ($matchedByLot !== [] && $groupType === 'fallback') {
                break;
            }

            foreach ($lotList as $lotNum) {
                $lotCands = $cadastralByLot[$lotNum] ?? [];
                if ($lotCands === []) {
                    continue;
                }

                $bestCand = null;
                $bestScore = -1.0;
                $bestTierForLot = null;
                $sameTopTierLocations = [];

                foreach ($lotCands as $c) {
                    $daerahMatch = ($ctx['daerah'] !== null && (string) $c->norm_daerah === $ctx['daerah']);
                    $mukimMatch = ($ctx['mukims'] !== [] && in_array((string) $c->norm_mukim, $ctx['mukims'], true));
                    $seksyenMatch = ($ctx['seksyens'] === []
                        ? ((string) $c->norm_seksyen === '000')
                        : in_array((string) $c->norm_seksyen, $ctx['seksyens'], true));

                    $yearBonus = (int) ($c->source_year ?? 2000);
                    $proximityBonus = 0.0;
                    if ($anchorLon !== null && $anchorLat !== null && $c->lon !== null && $c->lat !== null) {
                        $approxDistM = hypot(((float) $c->lon - $anchorLon) * 110800.0, ((float) $c->lat - $anchorLat) * 110570.0);
                        $proximityBonus = max(0.0, 10000.0 - min($approxDistM, 10000.0));
                    }

                    $tier = null;
                    $score = 0.0;

                    if ($daerahMatch && $mukimMatch && $seksyenMatch) {
                        $tier = 'tier1_exact_dms';
                        $score = 100000.0 + $proximityBonus + $yearBonus;
                    } elseif ($daerahMatch && $mukimMatch) {
                        $tier = 'tier2_dm_match';
                        $score = 80000.0 + $proximityBonus + $yearBonus;
                    } elseif ($mukimMatch && $ctx['daerah'] === null) {
                        $tier = 'tier2_dm_match';
                        $score = 70000.0 + $proximityBonus + $yearBonus;
                    } elseif ($daerahMatch && $ctx['mukims'] === []) {
                        $tier = 'tier3_daerah_only';
                        $score = 40000.0 + $proximityBonus + $yearBonus;
                    }

                    if ($tier !== null) {
                        $locKey = $c->norm_daerah.':'.$c->norm_mukim.':'.$c->norm_seksyen;
                        $sameTopTierLocations[$tier][$locKey] = true;

                        if ($score > $bestScore) {
                            $bestScore = $score;
                            $bestCand = $c;
                            $bestTierForLot = $groupType === 'fallback' ? 'tier4_fallback_lot' : $tier;
                        }
                    }
                }

                if ($bestCand !== null && $bestTierForLot !== null) {
                    $rawTierKey = $groupType === 'fallback' ? 'tier1_exact_dms' : $bestTierForLot;
                    if (isset($sameTopTierLocations[$bestTierForLot]) && count($sameTopTierLocations[$bestTierForLot]) > 1) {
                        $hasAmbiguity = true;
                    } elseif (isset($sameTopTierLocations[$rawTierKey]) && count($sameTopTierLocations[$rawTierKey]) > 1) {
                        $hasAmbiguity = true;
                    }

                    $matchedByLot[$lotNum] = ['cand' => $bestCand, 'tier' => $bestTierForLot];
                }
            }
        }

        if ($matchedByLot === []) {
            return [[], null, false];
        }

        // Spatial clustering filter for multi-lot applications:
        // If one lot matched in the primary mukim and an outlier lot matched > 2 km away, drop the distant outlier.
        if (count($matchedByLot) > 1) {
            $first = reset($matchedByLot)['cand'];
            $refLon = (float) ($first->lon ?? 0.0);
            $refLat = (float) ($first->lat ?? 0.0);
            if ($refLon > 100.0 && $refLat > 5.0) {
                $filtered = array_filter($matchedByLot, function (array $item) use ($refLon, $refLat): bool {
                    $lon = (float) ($item['cand']->lon ?? 0.0);
                    $lat = (float) ($item['cand']->lat ?? 0.0);
                    $distM = hypot(($lon - $refLon) * 110800.0, ($lat - $refLat) * 110570.0);

                    return $distM <= 2500.0;
                });
                if ($filtered !== []) {
                    $matchedByLot = $filtered;
                }
            }
        }

        $firstItem = reset($matchedByLot);
        $winningTier = $firstItem['tier'];
        $lots = [];
        foreach ($matchedByLot as $lotKey => $item) {
            $lots[$lotKey] = $item['cand'];
        }

        return [$lots, $winningTier, $hasAmbiguity];
    }

    /**
     * Evaluate verification score, flags, and final boundary_status for a Bangunan application.
     *
     * @param  array<string, mixed>  $ctx
     * @return array{status: string, confidence: int, checks: array<string, mixed>}
     */
    private function evaluateBangunanVerification(
        array $ctx,
        string $winningTier,
        bool $hasAmbiguity,
        float $geomAreaM2,
        int $numPolys,
        float $maxDiameterM,
        int $matchedLotCount,
        ?object $linkedPkm,
    ): array {
        $flags = [];

        $primaryCount = count($ctx['primary_lots']);
        $isPartialMatch = $primaryCount > 1 && $matchedLotCount < $primaryCount;
        if ($isPartialMatch) {
            $flags[] = 'partial_lot_match';
        }

        if ($hasAmbiguity || $winningTier === 'tier3_daerah_only') {
            $flags[] = 'ambiguous_lot_across_mukims';
        }

        // Only flag temporary_lot_reference when no explicit final cadastral lot was matched or when partial
        if (! empty($ctx['uses_temporary_lot']) && ($primaryCount === 0 || $isPartialMatch)) {
            $flags[] = 'temporary_lot_reference';
        }

        if ($winningTier === 'tier4_fallback_lot') {
            $flags[] = 'matched_via_old_lot';
        }

        if ($numPolys > 4 || $maxDiameterM > 1500.0) {
            $flags[] = 'fragmented_or_wide_geometry';
        }

        $score = match ($winningTier) {
            'tier1_exact_dms' => 86,
            'tier2_dm_match' => 76,
            'tier3_daerah_only' => 58,
            'tier4_fallback_lot' => 60,
            default => 50,
        };

        if ($linkedPkm !== null) {
            $score += 8;
        }

        if ($isPartialMatch) {
            $score -= 15;
        }

        if ($hasAmbiguity) {
            $score -= 20;
        }

        if ($numPolys > 4 || $maxDiameterM > 1500.0) {
            $score -= 15;
        }

        $confidence = max(0, min(100, $score));

        $strongTier = in_array($winningTier, ['tier1_exact_dms', 'tier2_dm_match'], true);
        $status = ($flags === [] && $strongTier && ! $hasAmbiguity && $confidence >= 75)
            ? Site::BOUNDARY_STATUS_AUTO_VERIFIED
            : Site::BOUNDARY_STATUS_NEEDS_REVIEW;

        $checks = [
            'geometry_area_m2' => round($geomAreaM2, 2),
            'num_polygons' => $numPolys,
            'max_diameter_m' => round($maxDiameterM, 2),
            'matched_lot_count' => $matchedLotCount,
            'parsed_primary_lots' => $ctx['primary_lots'],
            'parsed_fallback_lots' => $ctx['fallback_lots'],
            'uses_temporary_lot' => (bool) ($ctx['uses_temporary_lot'] ?? false),
            'temporary_lot_only' => (bool) ($ctx['temporary_lot_only'] ?? false),
            'flags' => $flags,
        ];

        if ($linkedPkm !== null) {
            $checks['linked_pkm_reference'] = $linkedPkm->application_reference;
        }

        return [
            'status' => $status,
            'confidence' => $confidence,
            'checks' => $checks,
        ];
    }

    /**
     * @param  array<string, mixed>  $checks
     */
    private function applySiteBoundaryUpdate(
        string $siteId,
        string $hex,
        ?float $lon,
        ?float $lat,
        ?float $areaM2,
        mixed $currentSiteArea,
        ?string $currentMukim,
        ?string $resolvedMukim,
        ?string $currentDistrict,
        ?string $resolvedDistrict,
        string $status,
        int $confidence,
        string $tier,
        array $checks,
        mixed $now,
    ): void {
        $updateSite = [
            'boundary' => DB::raw("'".$hex."'::geometry"),
            'boundary_status' => $status,
            'boundary_confidence' => $confidence,
            'boundary_match_tier' => $tier,
            'boundary_checks' => json_encode($checks, JSON_UNESCAPED_UNICODE),
            'boundary_verified_at' => $status === Site::BOUNDARY_STATUS_AUTO_VERIFIED ? $now : null,
            'boundary_verified_by' => null,
            'updated_at' => $now,
        ];

        if ($lon !== null && $lat !== null && $lon > 100.0 && $lat > 5.0) {
            $updateSite['longitude'] = $lon;
            $updateSite['latitude'] = $lat;
            $updateSite['location'] = DB::raw(sprintf('ST_SetSRID(ST_MakePoint(%F, %F), 4326)', $lon, $lat));
        }

        if ($currentSiteArea === null && $areaM2 !== null && $areaM2 > 0) {
            $updateSite['site_area'] = $areaM2;
            $updateSite['site_area_unit'] = 'm²';
        }

        if ($resolvedMukim !== null && ($currentMukim === null || in_array($currentMukim, ['', 'Tidak direkodkan', 'Mukim Tidak Dinyatakan'], true) || preg_match('/^(?:\d{1,2}i?|sek\d+)$/i', $currentMukim))) {
            $updateSite['mukim'] = $resolvedMukim;
        }

        if ($resolvedDistrict !== null && ($currentDistrict === null || in_array($currentDistrict, ['', 'Tidak direkodkan'], true))) {
            $updateSite['district'] = $resolvedDistrict;
        }

        DB::table('core.sites')
            ->where('id', $siteId)
            ->update($updateSite);
    }

    /**
     * Build in-memory fallback point lookups (roads, taman/tempat centroids, mukim centroids, district centroids)
     * so every application that cannot resolve a polygon boundary still receives an approximate WGS84 point.
     *
     * @return array{
     *     roads: array<string, array{lon: float, lat: float}>,
     *     tempat_exact: array<string, array{lon: float, lat: float}>,
     *     tempat_district: array<string, array{lon: float, lat: float}>,
     *     mukims: array<string, array{lon: float, lat: float}>,
     *     districts: array<string, array{lon: float, lat: float}>
     * }
     */
    private function buildFallbackPointLookups(): array
    {
        $roads = [];
        $roadsLayer = DB::table('core.gis_layers')->where('id', 'roads')->first();
        if ($roadsLayer !== null && $roadsLayer->active_snapshot_id !== null) {
            $roadRows = DB::select("
                SELECT
                    UPPER(BTRIM(regexp_replace(attributes->>'nama', '\\s+', ' ', 'g'))) AS road_name,
                    ROUND(ST_X(ST_PointOnSurface(ST_Collect(geom)))::numeric, 7) AS lon,
                    ROUND(ST_Y(ST_PointOnSurface(ST_Collect(geom)))::numeric, 7) AS lat
                FROM core.gis_features
                WHERE snapshot_id = ?
                  AND attributes->>'nama' IS NOT NULL
                  AND BTRIM(attributes->>'nama') <> ''
                GROUP BY UPPER(BTRIM(regexp_replace(attributes->>'nama', '\\s+', ' ', 'g')))
            ", [$roadsLayer->active_snapshot_id]);

            foreach ($roadRows as $r) {
                if ($r->road_name && $r->lon !== null && $r->lat !== null) {
                    $roads[(string) $r->road_name] = ['lon' => (float) $r->lon, 'lat' => (float) $r->lat];
                }
            }
        }

        $tempatExact = [];
        $tempatDistrict = [];
        $tempatRows = DB::select("
            SELECT
                CASE s.district
                    WHEN 'Seberang Perai Tengah' THEN '01'
                    WHEN 'Seberang Perai Utara' THEN '02'
                    WHEN 'Seberang Perai Selatan' THEN '03'
                    ELSE '01'
                END AS norm_daerah,
                s.mukim,
                UPPER(BTRIM(regexp_replace(s.development_address, '\\s+', ' ', 'g'))) AS tempat,
                ROUND(AVG(s.longitude)::numeric, 7) AS lon,
                ROUND(AVG(s.latitude)::numeric, 7) AS lat
            FROM core.sites s
            WHERE s.boundary IS NOT NULL
              AND s.longitude IS NOT NULL
              AND s.latitude IS NOT NULL
              AND s.development_address IS NOT NULL
              AND BTRIM(s.development_address) NOT IN ('', '-', 'Tidak direkodkan', 'Tidak direkodkan (warisan)')
            GROUP BY 1, s.mukim, 3
        ");

        foreach ($tempatRows as $t) {
            if ($t->lon === null || $t->lat === null) {
                continue;
            }
            $mCode = null;
            if (preg_match('/\bMUKIM\s*(\d{1,2})\b/i', (string) $t->mukim, $mm)) {
                $mCode = sprintf('%02d', (int) $mm[1]);
            } elseif (preg_match('/^(\d{1,2})i?$/i', trim((string) $t->mukim), $mm)) {
                $mCode = sprintf('%02d', (int) $mm[1]);
            } elseif (str_starts_with(strtoupper((string) $t->mukim), 'BANDAR') || preg_match('/^sek/i', trim((string) $t->mukim))) {
                $mCode = '40';
            }
            $pt = ['lon' => (float) $t->lon, 'lat' => (float) $t->lat];
            if ($mCode !== null) {
                $tempatExact[$t->norm_daerah.'|'.$mCode.'|'.$t->tempat] = $pt;
            }
            $tempatDistrict[$t->norm_daerah.'|'.$t->tempat] ??= $pt;
        }

        $mukims = [];
        $districts = [
            '01' => ['lon' => 100.4560, 'lat' => 5.3550], // SPT default
            '02' => ['lon' => 100.4300, 'lat' => 5.4950], // SPU default
            '03' => ['lon' => 100.4850, 'lat' => 5.2150], // SPS default
        ];

        $mukimRows = DB::select("
            SELECT
                norm_daerah,
                norm_mukim,
                norm_seksyen,
                ROUND(AVG(ST_X(ST_PointOnSurface(geom)))::numeric, 7) AS lon,
                ROUND(AVG(ST_Y(ST_PointOnSurface(geom)))::numeric, 7) AS lat
            FROM core.complete_cadastral
            WHERE geom IS NOT NULL AND norm_daerah IN ('01', '02', '03') AND norm_mukim IS NOT NULL
            GROUP BY norm_daerah, norm_mukim, norm_seksyen
        ");
        foreach ($mukimRows as $m) {
            if ($m->lon === null || $m->lat === null) {
                continue;
            }
            $pt = ['lon' => (float) $m->lon, 'lat' => (float) $m->lat];
            $mukims[$m->norm_daerah.'|'.$m->norm_mukim.'|'.$m->norm_seksyen] = $pt;
            $mukims[$m->norm_daerah.'|'.$m->norm_mukim] ??= $pt;
        }

        return [
            'roads' => $roads,
            'tempat_exact' => $tempatExact,
            'tempat_district' => $tempatDistrict,
            'mukims' => $mukims,
            'districts' => $districts,
        ];
    }

    /**
     * Resolve the best approximate WGS84 point for a boundaryless application from road name, taman/tempat, or mukim/district.
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $pointFallbacks
     * @return array{lon: float, lat: float, source: string, label: string}
     */
    private function resolveFallbackPointForSite(object $appRow, array $ctx, array $pointFallbacks): array
    {
        $title = mb_strtoupper((string) $appRow->title, 'UTF-8');
        $address = mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) ($appRow->development_address ?? '')) ?? ''), 'UTF-8');
        $daerah = (string) ($ctx['daerah'] ?? '01');
        $mukim = (string) ($ctx['mukims'][0] ?? '');
        $seksyen = (string) ($ctx['seksyens'][0] ?? '000');

        // 1. Check road name in title or development_address against core.gis_features roads
        $searchText = $title."\n".$address;
        if (
            $pointFallbacks['roads'] !== []
            && preg_match_all(
                '/\b(JALAN|LORONG|LINTANG|PERSIARAN|LEBUH|SOLOK|TINGKAT|HALA|MEDAN)\s+([A-Z0-9][A-Z0-9\s\.\-\/]{1,40}?)(?=[,\.\(\r\n]|\b(?:TAMAN|MUKIM|MK|SEKSYEN|SEK|BANDAR|SEBERANG|SPT|SPU|SPS|PULAU|UNTUK|TETUAN)\b|$)/u',
                $searchText,
                $rm,
                PREG_SET_ORDER,
            )
        ) {
            foreach ($rm as $m) {
                $candRoad = trim(preg_replace('/\s+/', ' ', $m[1].' '.$m[2]) ?? '');
                if (isset($pointFallbacks['roads'][$candRoad])) {
                    $pt = $pointFallbacks['roads'][$candRoad];

                    return [
                        'lon' => $pt['lon'],
                        'lat' => $pt['lat'],
                        'source' => 'point_via_road',
                        'label' => $candRoad,
                    ];
                }
            }
        }

        // 2. Check Taman / Tempat (development_address) centroid within same Daerah + Mukim, or same Daerah
        if ($address !== '' && ! in_array($address, ['-', 'TIDAK DIREKODKAN', 'TIDAK DIREKODKAN (WARISAN)'], true)) {
            if ($mukim !== '' && isset($pointFallbacks['tempat_exact'][$daerah.'|'.$mukim.'|'.$address])) {
                $pt = $pointFallbacks['tempat_exact'][$daerah.'|'.$mukim.'|'.$address];

                return [
                    'lon' => $pt['lon'],
                    'lat' => $pt['lat'],
                    'source' => 'point_via_tempat',
                    'label' => $address,
                ];
            }
            if (isset($pointFallbacks['tempat_district'][$daerah.'|'.$address])) {
                $pt = $pointFallbacks['tempat_district'][$daerah.'|'.$address];

                return [
                    'lon' => $pt['lon'],
                    'lat' => $pt['lat'],
                    'source' => 'point_via_tempat',
                    'label' => $address,
                ];
            }
        }

        // 3. Check Mukim + Seksyen or Mukim centroid from complete_cadastral
        if ($mukim !== '') {
            if (isset($pointFallbacks['mukims'][$daerah.'|'.$mukim.'|'.$seksyen])) {
                $pt = $pointFallbacks['mukims'][$daerah.'|'.$mukim.'|'.$seksyen];

                return [
                    'lon' => $pt['lon'],
                    'lat' => $pt['lat'],
                    'source' => 'point_via_mukim_centroid',
                    'label' => "Mukim {$mukim}",
                ];
            }
            if (isset($pointFallbacks['mukims'][$daerah.'|'.$mukim])) {
                $pt = $pointFallbacks['mukims'][$daerah.'|'.$mukim];

                return [
                    'lon' => $pt['lon'],
                    'lat' => $pt['lat'],
                    'source' => 'point_via_mukim_centroid',
                    'label' => "Mukim {$mukim}",
                ];
            }
        }

        // 4. Fallback to District centroid
        $pt = $pointFallbacks['districts'][$daerah] ?? $pointFallbacks['districts']['01'];

        return [
            'lon' => $pt['lon'],
            'lat' => $pt['lat'],
            'source' => 'point_via_mukim_centroid',
            'label' => $this->formatDistrictName($daerah) ?? 'Seberang Perai Tengah',
        ];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $pointFallbacks
     * @param  array<string, int>  $stats
     */
    private function recordUnmatchedSite(object $appRow, array $ctx, array $pointFallbacks, array &$stats, mixed $now): void
    {
        $stats['unmatched']++;
        $flags = [];
        if ($ctx['uses_temporary_lot']) {
            $flags[] = 'temporary_lot_reference';
        }
        if ($ctx['temporary_lot_only']) {
            $flags[] = 'no_final_lot_number';
        }
        if ($flags === []) {
            $flags[] = 'no_matching_cadastral_lot';
        }

        $status = $ctx['uses_temporary_lot']
            ? Site::BOUNDARY_STATUS_NEEDS_REVIEW
            : Site::BOUNDARY_STATUS_MISSING;

        $stats[$status === Site::BOUNDARY_STATUS_NEEDS_REVIEW ? 'needs_review' : 'missing']++;
        $stats['boundaries_cleared']++;

        $fallbackPoint = $this->resolveFallbackPointForSite($appRow, $ctx, $pointFallbacks);
        $stats['fallback_points_generated']++;
        $stats[$fallbackPoint['source']]++;

        $checks = [
            'geometry_area_m2' => null,
            'num_polygons' => 0,
            'max_diameter_m' => null,
            'matched_lot_count' => 0,
            'parsed_primary_lots' => $ctx['primary_lots'],
            'parsed_fallback_lots' => $ctx['fallback_lots'],
            'uses_temporary_lot' => $ctx['uses_temporary_lot'],
            'temporary_lot_only' => $ctx['temporary_lot_only'],
            'point_fallback_source' => $fallbackPoint['source'],
            'point_fallback_label' => $fallbackPoint['label'],
            'flags' => $flags,
        ];

        $resolvedDistrict = $this->formatDistrictName((string) ($ctx['daerah'] ?? '')) ?? $appRow->district;
        $resolvedMukim = isset($ctx['mukims'][0])
            ? ($this->formatMukimName((string) ($ctx['daerah'] ?? '01'), (string) $ctx['mukims'][0], (string) ($ctx['seksyens'][0] ?? '000')) ?? $appRow->mukim)
            : $appRow->mukim;

        $updateSite = [
            'boundary' => null,
            'longitude' => $fallbackPoint['lon'],
            'latitude' => $fallbackPoint['lat'],
            'location' => DB::raw(sprintf('ST_SetSRID(ST_MakePoint(%F, %F), 4326)', $fallbackPoint['lon'], $fallbackPoint['lat'])),
            'boundary_status' => $status,
            'boundary_confidence' => 0,
            'boundary_match_tier' => $ctx['temporary_lot_only'] ? 'temporary_lot_unmatched' : 'unmatched',
            'boundary_checks' => json_encode($checks, JSON_UNESCAPED_UNICODE),
            'boundary_verified_at' => null,
            'boundary_verified_by' => null,
            'updated_at' => $now,
        ];

        $currentMukim = $appRow->mukim !== null ? (string) $appRow->mukim : null;
        if ($resolvedMukim !== null && ($currentMukim === null || in_array($currentMukim, ['', 'Tidak direkodkan', 'Mukim Tidak Dinyatakan'], true) || preg_match('/^(?:\d{1,2}i?|sek\d+)$/i', $currentMukim))) {
            $updateSite['mukim'] = $resolvedMukim;
        }

        $currentDistrict = $appRow->district !== null ? (string) $appRow->district : null;
        if ($resolvedDistrict !== null && ($currentDistrict === null || in_array($currentDistrict, ['', 'Tidak direkodkan'], true))) {
            $updateSite['district'] = $resolvedDistrict;
        }

        DB::table('core.sites')
            ->where('id', $appRow->site_id)
            ->update($updateSite);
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

        $lotRows = [];
        $pivotRows = [];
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
            $lotRows[] = [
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
            ];

            $pivotRows[] = [
                'application_id' => $applicationId,
                'lot_id' => $lotId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $synced++;
        }

        if ($lotRows !== []) {
            DB::table('core.lots')->insert($lotRows);
            DB::table('core.application_lots')->insert($pivotRows);
        }

        return $synced;
    }

    private function normaliseFileRef(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = preg_replace('/\s+/', '', strtoupper(trim($raw))) ?? '';
        if ($clean === '' || in_array($clean, ['-', '--', 'TIADA', 'N/A'], true)) {
            return null;
        }

        return $clean;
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
}
