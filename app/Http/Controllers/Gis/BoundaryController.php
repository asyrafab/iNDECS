<?php

declare(strict_types=1);

namespace App\Http\Controllers\Gis;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Services\Gis\BoundaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BoundaryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $bboxRaw = trim($request->string('bbox')->toString());
        $parts = array_map('trim', explode(',', $bboxRaw));
        if (count($parts) !== 4 || ! collect($parts)->every(fn (string $v): bool => is_numeric($v))) {
            return response()->json(['type' => 'FeatureCollection', 'features' => []]);
        }

        [$west, $south, $east, $north] = array_map('floatval', $parts);
        if ($west >= $east || $south >= $north || ($east - $west) > 0.35 || ($north - $south) > 0.35) {
            return response()->json(['type' => 'FeatureCollection', 'features' => []]);
        }

        $exclude = trim($request->string('exclude')->toString());

        $rows = Application::query()
            ->visibleTo($request->user())
            ->join('core.application_sites as asite', function ($join): void {
                $join->on('asite.application_id', '=', 'core.applications.id')
                    ->where('asite.is_primary', '=', true);
            })
            ->join('core.sites as s', 's.id', '=', 'asite.site_id')
            ->where(function ($q): void {
                $q->whereNotNull('s.boundary')
                    ->orWhereNotNull('s.location')
                    ->orWhere(function ($q2): void {
                        $q2->whereNotNull('s.longitude')->whereNotNull('s.latitude');
                    });
            })
            ->when($exclude !== '', fn ($q) => $q->where('core.applications.id', '!=', $exclude))
            ->whereRaw(
                '(
                    (s.boundary IS NOT NULL AND s.boundary && ST_MakeEnvelope(?, ?, ?, ?, 4326) AND ST_Intersects(s.boundary, ST_MakeEnvelope(?, ?, ?, ?, 4326)))
                    OR (s.boundary IS NULL AND s.location IS NOT NULL AND s.location && ST_MakeEnvelope(?, ?, ?, ?, 4326))
                    OR (s.boundary IS NULL AND s.location IS NULL AND s.longitude BETWEEN ? AND ? AND s.latitude BETWEEN ? AND ?)
                )',
                [
                    $west, $south, $east, $north,
                    $west, $south, $east, $north,
                    $west, $south, $east, $north,
                    $west, $east, $south, $north,
                ],
            )
            ->orderByRaw('CASE WHEN s.boundary IS NOT NULL THEN 0 ELSE 1 END ASC')
            ->orderByDesc('core.applications.submission_date')
            ->limit(300)
            ->get([
                'core.applications.id',
                'core.applications.application_type_id',
                'core.applications.responsible_department_id',
                'core.applications.application_reference',
                'core.applications.external_reference',
                'core.applications.title',
                DB::raw('CASE
                    WHEN s.boundary IS NOT NULL THEN ST_AsGeoJSON(s.boundary, 6)
                    WHEN s.location IS NOT NULL THEN ST_AsGeoJSON(s.location, 6)
                    WHEN s.longitude IS NOT NULL AND s.latitude IS NOT NULL THEN ST_AsGeoJSON(ST_SetSRID(ST_MakePoint(s.longitude::double precision, s.latitude::double precision), 4326), 6)
                    ELSE NULL
                END AS geojson'),
            ]);

        $features = [];
        foreach ($rows as $row) {
            $geometry = json_decode((string) $row->geojson, true);
            if (! is_array($geometry)) {
                continue;
            }

            $features[] = [
                'type' => 'Feature',
                'id' => (string) $row->id,
                'geometry' => $geometry,
                'properties' => [
                    'reference' => (string) $row->application_reference,
                    'external_reference' => $row->external_reference ? (string) $row->external_reference : null,
                    'application_type_id' => (string) $row->application_type_id,
                    'department' => $this->departmentKey((string) $row->application_type_id, (string) ($row->responsible_department_id ?? '')),
                    'title' => Str::limit(preg_replace('/\s+/', ' ', (string) $row->title) ?? (string) $row->title, 160),
                    'url' => $this->applicationUrl((string) $row->application_type_id, (string) $row->id),
                ],
            ];
        }

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $features,
        ]);
    }

    public function pickCadastralLot(Request $request): JsonResponse
    {
        $lon = $request->input('lon');
        $lat = $request->input('lat');
        if (! is_numeric($lon) || ! is_numeric($lat)) {
            return response()->json(['lot' => null], 422);
        }

        $lonF = (float) $lon;
        $latF = (float) $lat;
        [$west, $south, $east, $north] = array_map('floatval', (array) config('gis.region_bbox'));
        if ($lonF < $west || $lonF > $east || $latF < $south || $latF > $north) {
            return response()->json(['lot' => null]);
        }

        $row = DB::selectOne(
            'SELECT fid, norm_daerah, norm_mukim, norm_seksyen, norm_lot, upi, source_year,
                    ROUND(ST_Area(geom::geography)::numeric, 2) AS area_m2,
                    ST_AsGeoJSON(ST_Multi(ST_CollectionExtract(ST_MakeValid(geom), 3)), 7) AS geojson
             FROM core.complete_cadastral
             WHERE geom && ST_SetSRID(ST_MakePoint(?, ?), 4326)
               AND ST_Covers(geom, ST_SetSRID(ST_MakePoint(?, ?), 4326))
             ORDER BY source_year DESC NULLS LAST, ST_Area(geom) ASC
             LIMIT 1',
            [$lonF, $latF, $lonF, $latF],
        );

        if ($row === null || $row->geojson === null) {
            return response()->json(['lot' => null]);
        }

        $daerah = $this->districtLabel((string) ($row->norm_daerah ?? ''));
        $mukim = $this->mukimLabel((string) ($row->norm_daerah ?? ''), (string) ($row->norm_mukim ?? ''));
        $section = $this->sectionLabel((string) ($row->norm_seksyen ?? '000'));
        $lotNumber = ((string) ($row->norm_lot ?? '')) !== '' ? (string) $row->norm_lot : 'FID-'.$row->fid;

        return response()->json([
            'lot' => [
                'fid' => (int) $row->fid,
                'lot_number' => $lotNumber,
                'mukim' => $mukim,
                'section' => $section,
                'district' => $daerah,
                'source_year' => $row->source_year !== null ? (int) $row->source_year : null,
                'area_m2' => (float) $row->area_m2,
                'geometry' => json_decode((string) $row->geojson, true),
            ],
        ]);
    }

    public function cadastralHierarchy(): JsonResponse
    {
        $rows = DB::select(
            "SELECT DISTINCT norm_daerah, norm_mukim, COALESCE(NULLIF(norm_seksyen, ''), '000') AS norm_seksyen
             FROM core.complete_cadastral
             WHERE norm_daerah IN ('01', '02', '03')
               AND norm_mukim IS NOT NULL
               AND norm_mukim <> ''
               AND norm_mukim <> '00'
             ORDER BY norm_daerah, norm_mukim, norm_seksyen",
        );

        $tree = [];
        foreach ($rows as $row) {
            $dCode = (string) $row->norm_daerah;
            $mCode = (string) $row->norm_mukim;
            $sCode = (string) $row->norm_seksyen;

            $mLabel = $this->mukimLabel($dCode, $mCode);
            if ($mLabel === '') {
                continue;
            }

            if (! isset($tree[$dCode])) {
                $tree[$dCode] = [
                    'code' => $dCode,
                    'label' => $this->districtLabel($dCode),
                    'mukims' => [],
                ];
            }
            if (! isset($tree[$dCode]['mukims'][$mCode])) {
                $tree[$dCode]['mukims'][$mCode] = [
                    'code' => $mCode,
                    'label' => $mLabel,
                    'seksyens' => [],
                ];
            }
            $tree[$dCode]['mukims'][$mCode]['seksyens'][$sCode] = [
                'code' => $sCode,
                'label' => $this->sectionLabel($sCode) ?? 'Tiada seksyen',
            ];
        }

        $districts = [];
        foreach ($tree as $d) {
            $mukims = [];
            foreach ($d['mukims'] as $m) {
                $m['seksyens'] = array_values($m['seksyens']);
                $mukims[] = $m;
            }
            $d['mukims'] = $mukims;
            $districts[] = $d;
        }

        return response()->json(['districts' => $districts]);
    }

    public function searchCadastralLots(Request $request): JsonResponse
    {
        $daerah = trim($request->string('daerah')->toString());
        $mukim = trim($request->string('mukim')->toString());
        $seksyen = trim($request->string('seksyen')->toString());
        $lotRaw = trim($request->string('lot')->toString());

        $normLot = $this->normaliseLotQuery($lotRaw);
        if ($normLot === '') {
            return response()->json(['lots' => [], 'message' => 'Sila masukkan nombor lot.'], 422);
        }

        $where = ['norm_lot = ?', 'geom IS NOT NULL'];
        $params = [$normLot];

        if ($daerah !== '' && in_array($daerah, ['01', '02', '03'], true)) {
            $where[] = 'norm_daerah = ?';
            $params[] = $daerah;
        }
        if ($mukim !== '' && preg_match('/^[0-9]{2}$/', $mukim) === 1) {
            $where[] = 'norm_mukim = ?';
            $params[] = $mukim;
        }
        if ($seksyen !== '' && preg_match('/^[0-9]{3}$/', $seksyen) === 1) {
            if ($seksyen === '000') {
                $where[] = "(norm_seksyen = '000' OR norm_seksyen IS NULL OR norm_seksyen = '')";
            } else {
                $where[] = 'norm_seksyen = ?';
                $params[] = $seksyen;
            }
        }

        $sql = 'SELECT fid, norm_daerah, norm_mukim, norm_seksyen, norm_lot, source_year,
                       ROUND(ST_Area(geom::geography)::numeric, 2) AS area_m2,
                       ST_XMin(geom) AS west, ST_YMin(geom) AS south, ST_XMax(geom) AS east, ST_YMax(geom) AS north,
                       ST_AsGeoJSON(ST_Multi(ST_CollectionExtract(ST_MakeValid(geom), 3)), 7) AS geojson
                FROM core.complete_cadastral
                WHERE '.implode(' AND ', $where).'
                ORDER BY source_year DESC NULLS LAST, fid ASC
                LIMIT 15';

        $rows = DB::select($sql, $params);

        $lots = [];
        foreach ($rows as $row) {
            $geometry = json_decode((string) $row->geojson, true);
            if (! is_array($geometry)) {
                continue;
            }
            $lots[] = [
                'fid' => (int) $row->fid,
                'lot_number' => (string) $row->norm_lot,
                'district' => $this->districtLabel((string) ($row->norm_daerah ?? '')),
                'mukim' => $this->mukimLabel((string) ($row->norm_daerah ?? ''), (string) ($row->norm_mukim ?? '')),
                'section' => $this->sectionLabel((string) ($row->norm_seksyen ?? '000')),
                'source_year' => $row->source_year !== null ? (int) $row->source_year : null,
                'area_m2' => (float) $row->area_m2,
                'bbox' => [(float) $row->west, (float) $row->south, (float) $row->east, (float) $row->north],
                'geometry' => $geometry,
            ];
        }

        return response()->json(['lots' => $lots]);
    }

    private function districtLabel(string $code): string
    {
        return match ($code) {
            '01' => 'Seberang Perai Tengah',
            '02' => 'Seberang Perai Utara',
            '03' => 'Seberang Perai Selatan',
            default => '',
        };
    }

    private function mukimLabel(string $daerahCode, string $mukimCode): string
    {
        $m = (int) $mukimCode;
        if ($m >= 1 && $m <= 21) {
            return 'Mukim '.$m;
        }

        return match ($daerahCode.':'.$mukimCode) {
            '01:40' => 'Bandar Bukit Mertajam',
            '01:41' => 'Bandar Perai',
            '02:40' => 'Bandar Butterworth',
            '02:41' => 'Bandar Kepala Batas',
            '03:40' => 'Bandar Nibong Tebal',
            '03:41' => 'Bandar Sungai Bakap',
            default => '',
        };
    }

    private function sectionLabel(string $code): ?string
    {
        if ($code === '' || $code === '000') {
            return null;
        }
        $trimmed = ltrim($code, '0');

        return $trimmed !== '' ? 'Seksyen '.$trimmed : null;
    }

    private function normaliseLotQuery(string $raw): string
    {
        $clean = strtoupper(trim($raw));
        $clean = preg_replace('/^(?:NO\.?\s*)?(?:LOT|PTD?|PLOT)\s*/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', '', $clean) ?? $clean;
        if ($clean === '') {
            return '';
        }
        if (ctype_digit($clean)) {
            $stripped = ltrim($clean, '0');

            return $stripped !== '' ? $stripped : '0';
        }

        return $clean;
    }

    public function unionCadastralLots(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fids' => ['required', 'array', 'min:1', 'max:150'],
            'fids.*' => ['integer', 'min:1'],
        ]);

        $fids = array_values(array_unique(array_map('intval', $data['fids'])));
        $placeholders = implode(',', array_fill(0, count($fids), '?'));

        $row = DB::selectOne(
            "WITH u AS (
                SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Union(geom)), 3)) AS g
                FROM core.complete_cadastral
                WHERE fid IN ({$placeholders}) AND geom IS NOT NULL
            )
            SELECT ST_AsGeoJSON(g, 7) AS geojson,
                   ROUND(ST_Area(g::geography)::numeric, 2) AS area_m2
            FROM u
            WHERE g IS NOT NULL AND NOT ST_IsEmpty(g)",
            $fids,
        );

        if ($row === null || $row->geojson === null) {
            return response()->json(['geometry' => null, 'area_m2' => 0], 422);
        }

        return response()->json([
            'geometry' => json_decode((string) $row->geojson, true),
            'area_m2' => (float) $row->area_m2,
        ]);
    }

    public function store(Request $request, Application $application, BoundaryService $boundaries): RedirectResponse
    {
        abort_unless($boundaries->canSet($request->user(), $application), 403);
        $data = $request->validate([
            'boundary' => ['required', 'string'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'picked_lot_fids' => ['nullable', 'string', 'max:2000'],
        ], ['boundary.required' => 'Lukis atau pilih lot sempadan tapak terlebih dahulu.']);

        $pickedFids = [];
        if (! empty($data['picked_lot_fids'])) {
            foreach (explode(',', (string) $data['picked_lot_fids']) as $part) {
                if (is_numeric(trim($part)) && (int) trim($part) > 0) {
                    $pickedFids[] = (int) trim($part);
                }
            }
        }

        $boundaries->storeForApplication(
            $application,
            $data['boundary'],
            (int) $data['expected_version'],
            $request->user(),
            $pickedFids,
        );

        if ($request->boolean('next_review')) {
            $next = $boundaries->nextNeedsReviewApplication($request->user(), $application)['next'];
            if ($next !== null) {
                $targetUrl = $this->applicationUrl((string) $next->application_type_id, (string) $next->id);
                if ($targetUrl !== null) {
                    return redirect()
                        ->to($targetUrl)
                        ->with('success', "Sempadan {$application->application_reference} telah disimpan dan disahkan.");
                }
            }
        }

        return back()->with('success', 'Sempadan tapak telah disimpan dan disahkan.');
    }

    public function confirm(Request $request, Application $application, BoundaryService $boundaries): RedirectResponse
    {
        abort_unless($boundaries->canSet($request->user(), $application), 403);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $boundaries->confirmForApplication($application, (int) $data['expected_version'], $request->user());

        if ($request->boolean('next_review')) {
            $next = $boundaries->nextNeedsReviewApplication($request->user(), $application)['next'];
            if ($next !== null) {
                $targetUrl = $this->applicationUrl((string) $next->application_type_id, (string) $next->id);
                if ($targetUrl !== null) {
                    return redirect()
                        ->to($targetUrl)
                        ->with('success', "Sempadan {$application->application_reference} telah disahkan.");
                }
            }
        }

        return back()->with('success', 'Sempadan tapak telah disahkan.');
    }

    private function applicationUrl(string $typeId, string $id): ?string
    {
        return match ($typeId) {
            'PKM' => route('perancang.show', $id),
            'PB', 'PBK', 'PBS', 'PMT', 'TEL' => route('bangunan.show', $id),
            'LJUP', 'PKT', 'PKP' => route('kejuruteraan.show', $id),
            default => null,
        };
    }

    private function departmentKey(string $typeId, string $departmentId): string
    {
        return match ($typeId) {
            'PKM' => 'perancang',
            'PB', 'PBK', 'PBS', 'PMT', 'TEL' => 'bangunan',
            'LJUP', 'PKT', 'PKP' => 'kejuruteraan',
            'PL' => 'landskap',
            default => match ($departmentId) {
                'JPBD' => 'perancang',
                'JBANG' => 'bangunan',
                'JKEJ' => 'kejuruteraan',
                'JLAND' => 'landskap',
                default => 'perancang',
            },
        };
    }
}
