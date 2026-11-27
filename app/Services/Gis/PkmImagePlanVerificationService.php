<?php

declare(strict_types=1);

namespace App\Services\Gis;

use App\Models\ApplicationDocument;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

final class PkmImagePlanVerificationService
{
    public const DEFAULT_PYTHON_BIN = 'C:\\Program Files\\ArcGIS\\Pro\\bin\\Python\\envs\\arcgispro-py3\\python.exe';

    /**
     * Verify all PKM site boundaries against their georeferenced (.jgw) layout plan images.
     *
     * @return array{
     *     evaluated: int,
     *     plan_confirmed: int,
     *     plan_oversized_or_partial: int,
     *     plan_mismatch_no_content: int,
     *     plan_inconclusive: int,
     *     plan_unreadable: int,
     *     upgraded_to_auto_verified: int,
     *     downgraded_to_needs_review: int
     * }
     */
    public function verifyAll(?string $pythonBin = null, int $workers = 6, bool $includeOfficerVerified = false): array
    {
        $python = $this->resolvePythonBinary($pythonBin);
        $scriptPath = base_path('scripts'.DIRECTORY_SEPARATOR.'gis'.DIRECTORY_SEPARATOR.'verify_image_plans.py');
        if (! is_file($scriptPath)) {
            throw new RuntimeException("Skrip pengesahan pelan imej tidak ditemui: {$scriptPath}");
        }

        $rows = DB::table('core.applications as a')
            ->join('core.application_sites as asite', function ($join): void {
                $join->on('asite.application_id', '=', 'a.id')
                    ->where('asite.is_primary', '=', true);
            })
            ->join('core.sites as s', 's.id', '=', 'asite.site_id')
            ->where('a.application_type_id', 'PKM')
            ->whereNotNull('s.boundary')
            ->when(! $includeOfficerVerified, fn ($q) => $q->where('s.boundary_status', '!=', Site::BOUNDARY_STATUS_OFFICER_VERIFIED))
            ->select([
                'a.id as application_id',
                's.id as site_id',
                's.boundary_status',
                's.boundary_confidence',
                's.boundary_checks',
                DB::raw('ST_AsGeoJSON(ST_Transform(s.boundary, 990001)) AS boundary_gj'),
            ])
            ->get();

        $priorityOrder = [
            'pkm_mjkp_pelan_tapak_scan' => 1,
            'pkm_mjkp_plan' => 2,
            'pkm_mjkp_bangunan_scan' => 3,
            'pkm_mjkp_pecah_semp_scan' => 4,
            'pkm_mjkp_kerja_tanah_scan' => 5,
            'development_plan' => 6,
            'site_plan' => 7,
        ];

        $inFile = tempnam(sys_get_temp_dir(), 'pkm_img_in_');
        $outFile = tempnam(sys_get_temp_dir(), 'pkm_img_out_');
        if ($inFile === false || $outFile === false) {
            throw new RuntimeException('Gagal mencipta fail sementara untuk pengesahan pelan imej.');
        }

        $siteMeta = [];
        $queued = 0;

        try {
            $fh = fopen($inFile, 'wb');
            if ($fh === false) {
                throw new RuntimeException('Gagal membuka fail input sementara.');
            }

            foreach ($rows->chunk(300) as $chunk) {
                $appIds = $chunk->pluck('application_id')->all();
                $docsByApp = ApplicationDocument::query()
                    ->whereIn('application_id', $appIds)
                    ->where('is_current', true)
                    ->with('documentType')
                    ->get()
                    ->groupBy('application_id');

                foreach ($chunk as $row) {
                    $docs = $docsByApp->get($row->application_id);
                    if ($docs === null || $docs->isEmpty()) {
                        continue;
                    }

                    [$imgPath, $worldPath] = $this->findGeoreferencedPlanPaths($docs, $priorityOrder);
                    if ($imgPath === null || $worldPath === null) {
                        continue;
                    }

                    $gj = json_decode((string) $row->boundary_gj, true);
                    if (! is_array($gj)) {
                        continue;
                    }

                    fwrite($fh, json_encode([
                        'site_id' => (string) $row->site_id,
                        'image_path' => $imgPath,
                        'world_path' => $worldPath,
                        'boundary_gj' => $gj,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");

                    $siteMeta[(string) $row->site_id] = [
                        'status' => (string) $row->boundary_status,
                        'confidence' => $row->boundary_confidence !== null ? (int) $row->boundary_confidence : 50,
                        'checks' => is_string($row->boundary_checks) ? (json_decode($row->boundary_checks, true) ?: []) : [],
                    ];
                    $queued++;
                }
            }
            fclose($fh);

            $stats = [
                'evaluated' => $queued,
                'plan_confirmed' => 0,
                'plan_oversized_or_partial' => 0,
                'plan_mismatch_no_content' => 0,
                'plan_inconclusive' => 0,
                'plan_unreadable' => 0,
                'upgraded_to_auto_verified' => 0,
                'downgraded_to_needs_review' => 0,
            ];

            if ($queued === 0) {
                return $stats;
            }

            $process = new Process([$python, $scriptPath, $inFile, $outFile, (string) max(1, $workers)]);
            $process->setTimeout(600);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new RuntimeException('Skrip pengesahan pelan imej gagal: '.trim($process->getErrorOutput() ?: $process->getOutput()));
            }

            $outHandle = fopen($outFile, 'rb');
            if ($outHandle === false) {
                throw new RuntimeException('Gagal membaca fail keputusan pengesahan pelan imej.');
            }

            $batch = [];
            while (($line = fgets($outHandle)) !== false) {
                $decoded = json_decode(trim($line), true);
                if (! is_array($decoded) || ! isset($decoded['site_id'])) {
                    continue;
                }
                $batch[] = $decoded;
                if (count($batch) >= 200) {
                    $this->applyBatchResults($batch, $siteMeta, $stats);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $this->applyBatchResults($batch, $siteMeta, $stats);
            }
            fclose($outHandle);

            return $stats;
        } finally {
            @unlink($inFile);
            @unlink($outFile);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $batch
     * @param  array<string, array{status: string, confidence: int, checks: array<string, mixed>}>  $siteMeta
     * @param  array<string, int>  $stats
     */
    private function applyBatchResults(array $batch, array $siteMeta, array &$stats): void
    {
        DB::transaction(function () use ($batch, $siteMeta, &$stats): void {
            $now = now();

            foreach ($batch as $res) {
                $siteId = (string) $res['site_id'];
                if (! isset($siteMeta[$siteId])) {
                    continue;
                }

                $verdict = (string) ($res['verdict'] ?? 'plan_unreadable');
                if (isset($stats[$verdict])) {
                    $stats[$verdict]++;
                }

                $meta = $siteMeta[$siteId];
                $oldStatus = $meta['status'];
                $confidence = $meta['confidence'];
                $checks = $meta['checks'];
                $flags = is_array($checks['flags'] ?? null) ? array_values(array_unique($checks['flags'])) : [];

                // Clear prior image-plan flags before re-applying
                $flags = array_values(array_diff($flags, [
                    'image_plan_mismatch',
                    'image_plan_oversized_or_partial',
                ]));

                $imagePlanEvidence = [
                    'verdict' => $verdict,
                    'in_frame_pct' => $res['in_frame_pct'] ?? null,
                    'frame_share_pct' => $res['frame_share_pct'] ?? null,
                    'total_color_pct' => $res['total_color_pct'] ?? null,
                    'inside_color_pct' => $res['inside_color_pct'] ?? null,
                    'outside_color_pct' => $res['outside_color_pct'] ?? null,
                    'contrast_ratio' => $res['contrast_ratio'] ?? null,
                    'color_capture_pct' => $res['color_capture_pct'] ?? null,
                    'edge_red_blue_pct' => $res['edge_red_blue_pct'] ?? null,
                ];
                $checks['image_plan'] = $imagePlanEvidence;

                $newStatus = $oldStatus;
                $usesTemporaryLot = (bool) ($checks['uses_temporary_lot'] ?? false);
                $pointInside = (bool) ($checks['point_inside'] ?? false);

                if ($verdict === 'plan_confirmed') {
                    $confidence = min(100, $confidence + 15);
                    $checks['jgw_overlaps'] = true;

                    // When the georeferenced layout plan visually confirms the polygon AND point is inside
                    // AND there is no temporary lot or area/geometry conflict, resolve soft fallback flags.
                    if (! $usesTemporaryLot && $pointInside) {
                        $flags = array_values(array_diff($flags, [
                            'matched_via_old_lot',
                            'point_fallback_no_title_lot',
                            'jgw_no_overlap',
                        ]));
                    }

                    $areaRatio = $checks['area_ratio'] ?? null;
                    $areaAcceptable = $areaRatio === null || ((float) $areaRatio >= 0.70 && (float) $areaRatio <= 1.40);

                    if ($flags === [] && ! $usesTemporaryLot && $pointInside && $areaAcceptable && $confidence >= 75) {
                        $newStatus = Site::BOUNDARY_STATUS_AUTO_VERIFIED;
                        if ($oldStatus !== Site::BOUNDARY_STATUS_AUTO_VERIFIED) {
                            $stats['upgraded_to_auto_verified']++;
                        }
                    }
                } elseif ($verdict === 'plan_mismatch_no_content') {
                    $flags[] = 'image_plan_mismatch';
                    $confidence = max(0, $confidence - 30);
                    $newStatus = Site::BOUNDARY_STATUS_NEEDS_REVIEW;
                    if ($oldStatus === Site::BOUNDARY_STATUS_AUTO_VERIFIED) {
                        $stats['downgraded_to_needs_review']++;
                    }
                } elseif ($verdict === 'plan_oversized_or_partial') {
                    $flags[] = 'image_plan_oversized_or_partial';
                    $confidence = max(0, $confidence - 25);
                    $newStatus = Site::BOUNDARY_STATUS_NEEDS_REVIEW;
                    if ($oldStatus === Site::BOUNDARY_STATUS_AUTO_VERIFIED) {
                        $stats['downgraded_to_needs_review']++;
                    }
                }

                $checks['flags'] = array_values(array_unique($flags));

                DB::table('core.sites')
                    ->where('id', $siteId)
                    ->update([
                        'boundary_status' => $newStatus,
                        'boundary_confidence' => $confidence,
                        'boundary_checks' => json_encode($checks, JSON_UNESCAPED_UNICODE),
                        'boundary_verified_at' => $newStatus === Site::BOUNDARY_STATUS_AUTO_VERIFIED ? $now : null,
                        'updated_at' => $now,
                    ]);
            }
        });
    }

    /**
     * @param  Collection<int, ApplicationDocument>  $documents
     * @param  array<string, int>  $priorityOrder
     * @return array{0: ?string, 1: ?string}
     */
    private function findGeoreferencedPlanPaths($documents, array $priorityOrder): array
    {
        $candidates = $documents
            ->filter(function (ApplicationDocument $doc) use ($priorityOrder): bool {
                $code = $doc->documentType?->code ?? '';
                $ext = strtolower(pathinfo((string) $doc->original_name, PATHINFO_EXTENSION));

                return isset($priorityOrder[$code]) && in_array($ext, ['jpg', 'jpeg', 'png'], true);
            })
            ->sortBy(fn (ApplicationDocument $doc): int => $priorityOrder[$doc->documentType?->code ?? ''] ?? 99);

        foreach ($candidates as $doc) {
            $disk = $doc->storageDisk();
            $rel = $doc->resolvedStoragePath();
            if (! $disk->exists($rel)) {
                continue;
            }
            $imgPath = $disk->path($rel);
            $base = preg_replace('/\.[^.]+$/', '', $imgPath);
            if (! is_string($base)) {
                continue;
            }
            foreach (['jgw', 'JGW', 'jpgw', 'JPGW', 'pgw', 'PGW'] as $ext) {
                if (is_file($base.'.'.$ext)) {
                    return [$imgPath, $base.'.'.$ext];
                }
            }
        }

        return [null, null];
    }

    private function resolvePythonBinary(?string $override): string
    {
        $candidates = array_filter([
            $override,
            (string) config('gis.python_image_bin', ''),
            self::DEFAULT_PYTHON_BIN,
            'python',
        ]);

        foreach ($candidates as $bin) {
            if ($bin === 'python' || is_file($bin)) {
                return $bin;
            }
        }

        return 'python';
    }
}
