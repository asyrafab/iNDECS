<?php

declare(strict_types=1);

namespace App\Services\Gis;

use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use App\Models\BangunanApplication;
use App\Models\Site;
use App\Models\User;
use App\Services\Kejuruteraan\EngineeringApplicationAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Validates and normalises drawn site boundaries with PostGIS and stores them on the primary site. */
final class BoundaryService
{
    public const INVALID = 'Sempadan tidak sah.';

    public const SELF_INTERSECTING = 'Sempadan bertindih sendiri.';

    public const OUTSIDE = 'Lokasi berada di luar kawasan MBSP.';

    private const MAX_BYTES = 1048576;

    private const MAX_VERTICES = 10000;

    /**
     * Returns WKB hex (EWKB, SRID 4326) of a MultiPolygon.
     *
     * @throws ValidationException
     */
    public function normalise(string $geojson, string $field = 'boundary'): string
    {
        $invalid = fn (string $message = self::INVALID) => ValidationException::withMessages([$field => $message]);

        if (strlen($geojson) > self::MAX_BYTES) {
            throw $invalid();
        }
        $decoded = json_decode($geojson, true, 16);
        if (! is_array($decoded) || ! in_array($decoded['type'] ?? null, ['Polygon', 'MultiPolygon'], true)
            || ! is_array($decoded['coordinates'] ?? null) || $decoded['coordinates'] === []) {
            throw $invalid();
        }
        $vertices = 0;
        if (! $this->validCoordinates($decoded['coordinates'], $decoded['type'] === 'Polygon' ? 2 : 3, $vertices) || $vertices > self::MAX_VERTICES) {
            throw $invalid();
        }
        // Re-encode only the type and coordinates so that nothing else in the input reaches PostGIS (crs, members).
        $clean = json_encode(['type' => $decoded['type'], 'coordinates' => $decoded['coordinates']]);

        [$west, $south, $east, $north] = array_map('floatval', (array) config('gis.region_bbox'));

        try {
            // A nested transaction is a savepoint, so a PostGIS parse error cannot poison the caller's transaction.
            $row = DB::transaction(fn () => DB::selectOne(
                'WITH raw AS (SELECT ST_SetSRID(ST_GeomFromGeoJSON(?), 4326) AS geom),
                      fixed AS (
                          SELECT geom, ST_Multi(ST_CollectionExtract(ST_MakeValid(geom), 3)) AS repaired FROM raw
                      )
                 SELECT ST_IsValid(geom) AS valid,
                        ST_IsEmpty(repaired) AS empty,
                        ST_Area(geom) AS raw_area,
                        ST_Area(repaired) AS repaired_area,
                        ST_Area(repaired::geography) AS area_m2,
                        ST_Intersects(repaired, ST_MakeEnvelope(?, ?, ?, ?, 4326)) AS inside,
                        ST_AsHEXEWKB(repaired) AS hex
                 FROM fixed',
                [$clean, $west, $south, $east, $north],
            ));
        } catch (QueryException) {
            throw $invalid();
        }

        if ($row === null || $row->empty || $row->hex === null || (float) $row->area_m2 < 1.0) {
            throw $invalid();
        }
        if (! $row->valid && abs((float) $row->raw_area - (float) $row->repaired_area) > 0.01 * (float) $row->repaired_area) {
            throw $invalid(self::SELF_INTERSECTING);
        }
        if (! $row->inside) {
            throw $invalid(self::OUTSIDE);
        }

        return $row->hex;
    }

    /**
     * @param  list<int>  $pickedFids
     */
    public function storeForApplication(Application $application, string $geojson, int $expectedVersion, User $actor, array $pickedFids = []): void
    {
        abort_unless($this->canSet($actor, $application), 403);
        $hex = $this->normalise($geojson, 'boundary');
        $pickedFids = array_values(array_unique(array_filter(array_map('intval', $pickedFids), fn (int $fid): bool => $fid > 0)));

        DB::transaction(function () use ($application, $hex, $expectedVersion, $actor, $pickedFids): void {
            $record = Application::query()->lockForUpdate()->findOrFail($application->id);
            if ($record->row_version !== $expectedVersion) {
                throw ValidationException::withMessages(['boundary' => 'Rekod telah berubah. Muat semula sebelum meneruskan.']);
            }
            $site = $record->sites()->wherePivot('is_primary', true)->first();
            if ($site === null) {
                throw ValidationException::withMessages(['boundary' => 'Permohonan ini tiada tapak utama.']);
            }
            $before = DB::selectOne('SELECT ST_Area(boundary::geography) AS area FROM sites WHERE id = ? AND boundary IS NOT NULL', [$site->id]);
            $now = now();
            $matchTier = $pickedFids !== [] ? 'officer_picked_lots' : 'officer_drawn';
            $checks = is_array($site->boundary_checks) ? $site->boundary_checks : [];
            $checks['officer_confirmed'] = true;
            $checks['flags'] = [];
            if ($pickedFids !== []) {
                $checks['picked_cadastral_fids'] = $pickedFids;
            }

            DB::update(
                "UPDATE sites
                 SET boundary = ?::geometry,
                     boundary_status = 'officer_verified',
                     boundary_confidence = 100,
                     boundary_match_tier = ?,
                     boundary_checks = ?::jsonb,
                     boundary_verified_at = ?,
                     boundary_verified_by = ?,
                     updated_at = ?
                 WHERE id = ?",
                [
                    $hex,
                    $matchTier,
                    json_encode($checks, JSON_UNESCAPED_UNICODE),
                    $now,
                    $actor->id,
                    $now,
                    $site->id,
                ],
            );

            if ($pickedFids !== []) {
                $this->syncPickedCadastralLots($record->id, $pickedFids, $now);
            }

            $after = DB::selectOne('SELECT ST_Area(boundary::geography) AS area FROM sites WHERE id = ?', [$site->id]);
            $record->update(['row_version' => $record->row_version + 1]);
            AuditLog::query()->create([
                'auditable_type' => Application::class, 'auditable_id' => $record->id,
                'event' => 'site_boundary_set', 'actor_id' => $actor->id,
                'before_values' => ['area_m2' => $before === null ? null : round((float) $before->area, 2)],
                'after_values' => [
                    'area_m2' => round((float) $after->area, 2),
                    'match_tier' => $matchTier,
                    'picked_lot_count' => count($pickedFids),
                ],
                'ip_address' => request()?->ip(),
            ]);
        });
    }

    public function confirmForApplication(Application $application, int $expectedVersion, User $actor): void
    {
        abort_unless($this->canSet($actor, $application), 403);

        DB::transaction(function () use ($application, $expectedVersion, $actor): void {
            $record = Application::query()->lockForUpdate()->findOrFail($application->id);
            if ($record->row_version !== $expectedVersion) {
                throw ValidationException::withMessages(['boundary' => 'Rekod telah berubah. Muat semula sebelum meneruskan.']);
            }
            $site = $record->sites()->wherePivot('is_primary', true)->first();
            if ($site === null) {
                throw ValidationException::withMessages(['boundary' => 'Permohonan ini tiada tapak utama.']);
            }
            $existing = DB::selectOne('SELECT ST_Area(boundary::geography) AS area FROM sites WHERE id = ? AND boundary IS NOT NULL', [$site->id]);
            if ($existing === null) {
                throw ValidationException::withMessages(['boundary' => 'Tiada sempadan untuk disahkan. Pilih lot atau lukis sempadan terlebih dahulu.']);
            }

            $now = now();
            $checks = is_array($site->boundary_checks) ? $site->boundary_checks : [];
            $previousStatus = $site->boundary_status;
            $checks['officer_confirmed'] = true;
            $checks['flags'] = [];

            DB::update(
                "UPDATE sites
                 SET boundary_status = 'officer_verified',
                     boundary_confidence = 100,
                     boundary_checks = ?::jsonb,
                     boundary_verified_at = ?,
                     boundary_verified_by = ?,
                     updated_at = ?
                 WHERE id = ?",
                [
                    json_encode($checks, JSON_UNESCAPED_UNICODE),
                    $now,
                    $actor->id,
                    $now,
                    $site->id,
                ],
            );

            $record->update(['row_version' => $record->row_version + 1]);
            AuditLog::query()->create([
                'auditable_type' => Application::class, 'auditable_id' => $record->id,
                'event' => 'site_boundary_confirmed', 'actor_id' => $actor->id,
                'before_values' => ['boundary_status' => $previousStatus],
                'after_values' => ['boundary_status' => Site::BOUNDARY_STATUS_OFFICER_VERIFIED, 'area_m2' => round((float) $existing->area, 2)],
                'ip_address' => request()?->ip(),
            ]);
        });
    }

    /**
     * Find the next visible application in the same department needing boundary review plus total remaining count.
     *
     * @return array{next: ?Application, remaining: int}
     */
    public function nextNeedsReviewApplication(User $actor, Application $current): array
    {
        if ($current->application_type_id === 'PKM') {
            $baseQuery = Application::query()
                ->pkm()
                ->visibleTo($actor)
                ->whereHas('sites', fn ($q) => $q->whereIn('boundary_status', [Site::BOUNDARY_STATUS_NEEDS_REVIEW, Site::BOUNDARY_STATUS_MISSING]));
        } elseif (in_array($current->application_type_id, BangunanApplication::TYPES, true)) {
            $types = collect(BangunanApplication::TYPES)
                ->filter(fn (string $type) => $actor->canPerformBangunan('access', $type) && $actor->canPerformBangunan('register', $type))
                ->values()
                ->all();
            if ($types === []) {
                return ['next' => null, 'remaining' => 0];
            }
            $baseQuery = Application::query()
                ->where('responsible_department_id', 'JBANG')
                ->whereIn('application_type_id', $types)
                ->visibleTo($actor)
                ->whereHas('sites', fn ($q) => $q->whereIn('boundary_status', [Site::BOUNDARY_STATUS_NEEDS_REVIEW, Site::BOUNDARY_STATUS_MISSING]));
        } elseif (in_array($current->application_type_id, ['PKT', 'PKP'], true)) {
            $types = app(EngineeringApplicationAccess::class)->types($actor, 'register');
            if ($types === []) {
                return ['next' => null, 'remaining' => 0];
            }
            $baseQuery = Application::query()
                ->where('responsible_department_id', 'JKEJ')
                ->whereIn('application_type_id', $types)
                ->visibleTo($actor)
                ->whereHas('sites', fn ($q) => $q->whereIn('boundary_status', [Site::BOUNDARY_STATUS_NEEDS_REVIEW, Site::BOUNDARY_STATUS_MISSING]));
        } elseif ($current->application_type_id === 'PL') {
            if (! ($actor->canPerformLandskap('access') && $actor->canPerformLandskap('register'))) {
                return ['next' => null, 'remaining' => 0];
            }
            $baseQuery = Application::query()
                ->where('responsible_department_id', 'JLAND')
                ->where('application_type_id', 'PL')
                ->visibleTo($actor)
                ->whereHas('sites', fn ($q) => $q->whereIn('boundary_status', [Site::BOUNDARY_STATUS_NEEDS_REVIEW, Site::BOUNDARY_STATUS_MISSING]));
        } else {
            return ['next' => null, 'remaining' => 0];
        }

        $remaining = (clone $baseQuery)->count();
        if ($remaining === 0) {
            return ['next' => null, 'remaining' => 0];
        }

        $next = (clone $baseQuery)
            ->where('id', '>', $current->id)
            ->orderBy('id')
            ->first();

        if ($next === null) {
            $next = (clone $baseQuery)
                ->where('id', '!=', $current->id)
                ->orderBy('id')
                ->first();
        }

        return ['next' => $next, 'remaining' => $remaining];
    }

    /**
     * @param  list<int>  $pickedFids
     */
    private function syncPickedCadastralLots(string $applicationId, array $pickedFids, mixed $now): void
    {
        $placeholders = implode(',', array_fill(0, count($pickedFids), '?'));
        $rows = DB::select(
            "SELECT fid, norm_daerah, norm_mukim, norm_seksyen, norm_lot, area
             FROM core.complete_cadastral
             WHERE fid IN ({$placeholders})",
            $pickedFids,
        );

        if ($rows === []) {
            return;
        }

        $existingLotIds = DB::table('core.application_lots')
            ->where('application_id', $applicationId)
            ->pluck('lot_id')
            ->all();

        if ($existingLotIds !== []) {
            DB::table('core.application_lots')->where('application_id', $applicationId)->delete();
            DB::table('core.lots')->whereIn('id', $existingLotIds)->delete();
        }

        foreach ($rows as $cand) {
            $lotNumber = ((string) ($cand->norm_lot ?? '')) !== '' ? (string) $cand->norm_lot : 'FID-'.$cand->fid;
            $daerahCode = (string) ($cand->norm_daerah ?? '');
            $mukimCode = (string) ($cand->norm_mukim ?? '');
            $seksyenCode = (string) ($cand->norm_seksyen ?? '000');

            $district = match ($daerahCode) {
                '01' => 'Seberang Perai Tengah',
                '02' => 'Seberang Perai Utara',
                '03' => 'Seberang Perai Selatan',
                default => 'Seberang Perai Tengah',
            };
            $m = (int) $mukimCode;
            $mukim = ($m >= 1 && $m <= 21) ? 'Mukim '.$m : match ($daerahCode.':'.$mukimCode) {
                '01:40' => 'Bandar Bukit Mertajam',
                '01:41' => 'Bandar Perai',
                '02:40' => 'Bandar Butterworth',
                '02:41' => 'Bandar Kepala Batas',
                '03:40' => 'Bandar Nibong Tebal',
                '03:41' => 'Bandar Sungai Bakap',
                default => 'Mukim Tidak Dinyatakan',
            };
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
        }
    }

    public function canSet(User $actor, Application $application): bool
    {
        if (! $actor->canAccessApplication($application)) {
            return false;
        }

        return match ($application->application_type_id) {
            'PKM' => $actor->canPerformPkm('perancang.pkm.register'),
            'PL' => $actor->canPerformLandskap('register'),
            'PKT', 'PKP' => $actor->canPerformEngineering('register', $application->application_type_id),
            default => $actor->canPerformBangunan('register', $application->application_type_id),
        };
    }

    /**
     * Resolves a georeferenced layout plan image (.jpg/.jpeg/.png + .jgw/.jpgw/.pgw world file)
     * attached to the application and returns its inline URL, filename, and 4 WGS84 corners.
     *
     * @return array{url: string, name: string, corners: list<array{0: float, 1: float}>}|null
     */
    public function georeferencedLayoutFor(Application $application, int $srid = 990001): ?array
    {
        $documents = $application->relationLoaded('currentDocuments')
            ? $application->currentDocuments
            : $application->currentDocuments()->with('documentType')->get();

        $priorityOrder = [
            'pkm_mjkp_pelan_tapak_scan' => 1,
            'pkm_mjkp_plan' => 2,
            'pkm_mjkp_bangunan_scan' => 3,
            'pkm_mjkp_pecah_semp_scan' => 4,
            'pkm_mjkp_kerja_tanah_scan' => 5,
            'development_plan' => 6,
            'site_plan' => 7,
        ];

        $candidates = $documents
            ->filter(function (ApplicationDocument $doc) use ($priorityOrder): bool {
                $code = $doc->documentType?->code ?? '';
                $ext = strtolower(pathinfo((string) $doc->original_name, PATHINFO_EXTENSION));

                return isset($priorityOrder[$code]) && in_array($ext, ['jpg', 'jpeg', 'png'], true);
            })
            ->sortBy(fn (ApplicationDocument $doc): int => $priorityOrder[$doc->documentType?->code ?? ''] ?? 99);

        [$west, $south, $east, $north] = array_map('floatval', (array) config('gis.region_bbox'));

        foreach ($candidates as $document) {
            $disk = $document->storageDisk();
            $relPath = $document->resolvedStoragePath();
            if (! $disk->exists($relPath)) {
                continue;
            }

            $imageFile = $disk->path($relPath);
            $worldFile = $this->findWorldFile($imageFile);
            if ($worldFile === null) {
                continue;
            }

            $values = preg_split('/\s+/', trim((string) @file_get_contents($worldFile)), -1, PREG_SPLIT_NO_EMPTY);
            $info = @getimagesize($imageFile);
            if ($info === false || ! is_array($values) || count($values) < 6) {
                continue;
            }

            $slice = array_slice($values, 0, 6);
            if (! collect($slice)->every(fn ($v): bool => is_numeric($v))) {
                continue;
            }

            $corners = AffinePlacement::fromWorldFile($slice, (int) $info[0], (int) $info[1]);
            $ring = collect([...$corners, $corners[0]])
                ->map(fn (array $p): string => sprintf('%.9F %.9F', $p[0], $p[1]))
                ->implode(',');
            $wkt = "POLYGON(({$ring}))";

            try {
                $row = DB::selectOne(
                    'SELECT ST_AsGeoJSON(c) AS geojson,
                            ST_Intersects(c, ST_MakeEnvelope(?, ?, ?, ?, 4326)) AS inside
                     FROM (SELECT ST_Transform(ST_GeomFromText(?, ?), 4326) AS c) t',
                    [$west, $south, $east, $north, $wkt, $srid],
                );
            } catch (Throwable) {
                continue;
            }

            if ($row === null || ! $row->inside || ! is_string($row->geojson)) {
                continue;
            }

            $decoded = json_decode($row->geojson, true);
            $ringCoords = $decoded['coordinates'][0] ?? null;
            if (! is_array($ringCoords) || count($ringCoords) < 4) {
                continue;
            }

            return [
                'url' => route('perancang.documents.download', [$application, $document, 'inline' => 1], false),
                'name' => (string) $document->original_name,
                'corners' => array_map(
                    fn (array $pt): array => [round((float) $pt[0], 7), round((float) $pt[1], 7)],
                    array_slice($ringCoords, 0, 4),
                ),
            ];
        }

        return null;
    }

    /**
     * Returns the first attached plan image (.jpg/.jpeg/.png) even when it has no .jgw world file.
     *
     * @return array{url: string, name: string}|null
     */
    public function unreferencedPlanImageFor(Application $application): ?array
    {
        $documents = $application->relationLoaded('currentDocuments')
            ? $application->currentDocuments
            : $application->currentDocuments()->with('documentType')->get();

        $codes = [
            'pkm_mjkp_pelan_tapak_scan',
            'pkm_mjkp_plan',
            'pkm_mjkp_bangunan_scan',
            'pkm_mjkp_pecah_semp_scan',
            'pkm_mjkp_kerja_tanah_scan',
            'development_plan',
            'site_plan',
        ];

        foreach ($codes as $code) {
            $doc = $documents->first(function (ApplicationDocument $d) use ($code): bool {
                $ext = strtolower(pathinfo((string) $d->original_name, PATHINFO_EXTENSION));

                return ($d->documentType?->code ?? '') === $code && in_array($ext, ['jpg', 'jpeg', 'png'], true);
            });
            if ($doc !== null && $doc->storageDisk()->exists($doc->resolvedStoragePath())) {
                return [
                    'url' => route('perancang.documents.download', [$application, $doc, 'inline' => 1], false),
                    'name' => (string) $doc->original_name,
                ];
            }
        }

        return null;
    }

    private function findWorldFile(string $imageFile): ?string
    {
        $ext = strtolower(pathinfo($imageFile, PATHINFO_EXTENSION));
        $candidateExts = match ($ext) {
            'jpg', 'jpeg' => ['jgw', 'jpgw', 'jgwx', 'wld'],
            'png' => ['pgw', 'pngw', 'wld'],
            default => [],
        };
        if ($candidateExts === []) {
            return null;
        }

        $base = substr($imageFile, 0, -strlen($ext));
        foreach ($candidateExts as $wext) {
            foreach ([$wext, strtoupper($wext)] as $variant) {
                if (is_file($base.$variant)) {
                    return $base.$variant;
                }
            }
        }

        $dir = dirname($imageFile);
        $stem = strtolower(pathinfo($imageFile, PATHINFO_FILENAME));
        $entries = @scandir($dir);
        if (! is_array($entries)) {
            return null;
        }

        foreach ($entries as $entry) {
            $lower = strtolower($entry);
            foreach ($candidateExts as $wext) {
                if ($lower === "{$stem}.{$wext}") {
                    return $dir.DIRECTORY_SEPARATOR.$entry;
                }
            }
        }

        return null;
    }

    /** @param array<mixed> $node */
    private function validCoordinates(array $node, int $depth, int &$vertices): bool
    {
        if ($depth === 0) {
            $vertices++;

            // Two-dimensional positions only: the boundary columns are 2D and a Z value would fail at UPDATE.
            return count($node) === 2
                && (is_int($node[0] ?? null) || is_float($node[0] ?? null))
                && (is_int($node[1] ?? null) || is_float($node[1] ?? null));
        }
        if ($node === [] || ! array_is_list($node)) {
            return false;
        }
        foreach ($node as $child) {
            if (! is_array($child) || $vertices > self::MAX_VERTICES || ! $this->validCoordinates($child, $depth - 1, $vertices)) {
                return false;
            }
        }

        return true;
    }
}
