<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Enums\DocumentVerificationStatus;
use App\Models\Application;
use App\Services\ApplicationReferenceGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class OscPhase1WorkingPapersService
{
    public const WORKING_PAPER_DOC_CODE = 'osc_working_paper';

    /**
     * Non-habitable / non-floor-area ancillary items in bangunan.legacy_bangunan.sb_jenis_binaan.
     *
     * @var list<string>
     */
    private const ANCILLARY_NON_FLOOR_KEYWORDS = [
        'TEMBOK', 'PAGAR', 'DENDENG', 'PAPAN TANDA', 'GERBANG',
        'EVCB', 'AED ', 'KOLAM', 'TANGKI', 'SOLAR PANEL',
        'STRUKTUR TELEKOMUNIKASI', 'STRUKTUR MENARA TELEKOMUNIKASI', 'PEMANTAU SPEKTRUM',
        'MENARA PENYEJUK', 'MENARA SUAR', 'UNIT PENAPIS', 'UNIT PENGERING', 'UNIT PENYEJUK',
        'GENSET', 'JANAKUASA', 'BIO SCRUBBER', 'STESEN INJAP', 'JEJANTAS',
    ];

    /**
     * Utility support structures excluded from habitable/commercial unit count when main buildings exist.
     *
     * @var list<string>
     */
    private const UTILITY_SUPPORT_KEYWORDS = [
        'PONDOK PENGAWAL', 'DEPO SAMPAH', 'PENCAWANG', 'SUBSTATION',
        'TANDAS AWAM', 'RUMAH PAM', 'STESEN PAM', 'BILIK SUIS', 'BILIK AHU',
        'BILIK MELANIKAL', 'LALUAN BERBUMBUNG', 'BUMBUNG', 'KANOPI',
        'LOJI ', 'LOGI ', 'PUSAT PEMBENTUNGAN', 'PUSAT ENAP',
    ];

    /**
     * Execute Phase 1 enrichment and registration idempotently.
     *
     * @return array<string, int>
     */
    public function importAndEnrich(
        ?string $papersDir = null,
        bool $registerNew = true,
    ): array {
        $dir = rtrim($papersDir ?? base_path('output/osc-papers'), '\\/');
        $bgnPath = $dir.DIRECTORY_SEPARATOR.'phase1_bgn_extracted.jsonl';
        $pkmPath = $dir.DIRECTORY_SEPARATOR.'phase1_pkm_ptj_extracted.jsonl';

        if (! is_file($bgnPath) || ! is_file($pkmPath)) {
            throw new RuntimeException("Fail ekstraksi Fasa 1 tidak ditemui di {$dir}. Jalankan scripts/osc/extract_phase1_papers.py terlebih dahulu.");
        }

        $now = now();
        $paperDocTypeId = $this->ensureDocumentType(
            self::WORKING_PAPER_DOC_CODE,
            'Kertas Mesyuarat JKOSC',
            'pdf,docx,doc,odt,zip',
            25600,
            $now,
        );
        $minuteDocTypeId = $this->ensureDocumentType(
            OscApplicationEnrichmentService::MINUTE_DOC_TYPE_CODE,
            'Minit Mesyuarat JKOSC',
            'pdf,docx,doc',
            51200,
            $now,
        );

        $this->syncReferenceSequences($now);

        $stats = [
            'bangunan_existing_enriched' => 0,
            'bangunan_gfa_populated' => 0,
            'bangunan_storeys_populated' => 0,
            'bangunan_units_populated' => 0,
            'bangunan_coords_enriched' => 0,
            'bangunan_new_registered' => 0,
            'pkm_existing_enriched' => 0,
            'pkm_new_registered' => 0,
            'ptj_new_registered' => 0,
            'pkm_components_saved' => 0,
            'pkm_technical_reviews_saved' => 0,
            'pkm_conditions_saved' => 0,
            'documents_attached' => 0,
            'decisions_newly_linked' => 0,
            'development_cases_linked' => 0,
        ];

        // 1. Load extracted BGN & PKM/PTJ records
        $bgnExtracted = $this->readJsonl($bgnPath);
        $pkmPtjExtracted = $this->readJsonl($pkmPath);

        // 2. Enrich existing Bangunan records + register missing 2024-2026 OSC/BGN applications
        $this->processBangunan($bgnExtracted, $paperDocTypeId, $minuteDocTypeId, $registerNew, $now, $stats);

        // 3. Enrich existing PKM records + register missing 2024-2026 PKM & PTJ applications
        $this->processPerancang($pkmPtjExtracted, $paperDocTypeId, $minuteDocTypeId, $registerNew, $now, $stats);

        // 4. Link newly registered records into core.osc_minute_decisions and core.development_cases
        $stats['decisions_newly_linked'] += $this->relinkUnmatchedDecisions($now);
        $stats['development_cases_linked'] += $this->linkDevelopmentCases($now);

        return $stats;
    }

    /**
     * @param  list<array<string, mixed>>  $bgnExtracted
     * @param  array<string, int>  $stats
     */
    private function processBangunan(
        array $bgnExtracted,
        int $paperDocTypeId,
        int $minuteDocTypeId,
        bool $registerNew,
        mixed $now,
        array &$stats,
    ): void {
        $byDeptRef = [];
        $byPaperCode = [];
        $byOscRef = [];

        foreach ($bgnExtracted as $rec) {
            $dRef = $this->normaliseFileRef($rec['department_file_ref'] ?? null);
            $pCode = $this->normalisePaperCode($rec['paper_code'] ?? null);
            $oRef = $this->normaliseFileRef($rec['osc_file_ref'] ?? null);

            if ($dRef !== '') {
                $byDeptRef[$dRef] = $this->mergeBgnRecord($byDeptRef[$dRef] ?? null, $rec);
            }
            if ($pCode !== '') {
                $byPaperCode[$pCode] = $this->mergeBgnRecord($byPaperCode[$pCode] ?? null, $rec);
            }
            if ($oRef !== '') {
                $byOscRef[$oRef] = $this->mergeBgnRecord($byOscRef[$oRef] ?? null, $rec);
            }
        }

        // Map existing decisions linked to Bangunan applications
        $decisionPaperByApp = DB::table('core.osc_minute_decisions as d')
            ->join('core.applications as a', 'a.id', '=', 'd.application_id')
            ->where('a.responsible_department_id', 'JBANG')
            ->whereNotNull('d.paper_code')
            ->pluck('d.paper_code', 'd.application_id')
            ->all();

        $matchedDeptRefs = [];
        $matchedPaperCodes = [];

        // Enrich existing Bangunan applications in chunks
        DB::table('core.applications as a')
            ->join('bangunan.app_pb_applications as pb', 'pb.application_id', '=', 'a.id')
            ->leftJoin('bangunan.app_pb_legacy_records as leg', 'leg.application_id', '=', 'a.id')
            ->leftJoin('core.application_sites as asite', function ($join): void {
                $join->on('asite.application_id', '=', 'a.id')->where('asite.is_primary', '=', true);
            })
            ->leftJoin('core.sites as s', 's.id', '=', 'asite.site_id')
            ->where('a.responsible_department_id', 'JBANG')
            ->select([
                'a.id as application_id',
                'a.application_type_id',
                'a.external_reference',
                'a.title',
                'pb.building_category',
                'pb.building_use',
                'pb.number_of_storeys',
                'pb.number_of_units',
                'pb.gross_floor_area',
                'pb.technical_notes',
                'leg.file_reference',
                'leg.buildings_payload',
                's.id as site_id',
                's.latitude',
                's.longitude',
            ])
            ->orderBy('a.id')
            ->chunk(400, function ($rows) use (
                $byDeptRef,
                $byPaperCode,
                $byOscRef,
                $decisionPaperByApp,
                $paperDocTypeId,
                &$matchedDeptRefs,
                &$matchedPaperCodes,
                $now,
                &$stats,
            ): void {
                DB::transaction(function () use (
                    $rows,
                    $byDeptRef,
                    $byPaperCode,
                    $byOscRef,
                    $decisionPaperByApp,
                    $paperDocTypeId,
                    &$matchedDeptRefs,
                    &$matchedPaperCodes,
                    $now,
                    &$stats,
                ): void {
                    foreach ($rows as $row) {
                        $extNorm = $this->normaliseFileRef($row->external_reference ?? $row->file_reference ?? null);
                        if ($extNorm !== '') {
                            $matchedDeptRefs[$extNorm] = true;
                        }

                        $paperMatch = null;
                        if ($extNorm !== '' && isset($byDeptRef[$extNorm])) {
                            $paperMatch = $byDeptRef[$extNorm];
                        } elseif ($extNorm !== '' && isset($byOscRef[$extNorm])) {
                            $paperMatch = $byOscRef[$extNorm];
                        } elseif (isset($decisionPaperByApp[$row->application_id])) {
                            $pNorm = $this->normalisePaperCode($decisionPaperByApp[$row->application_id]);
                            if ($pNorm !== '' && isset($byPaperCode[$pNorm])) {
                                $paperMatch = $byPaperCode[$pNorm];
                            }
                        }

                        if ($paperMatch !== null) {
                            $pCodeNorm = $this->normalisePaperCode($paperMatch['paper_code'] ?? null);
                            if ($pCodeNorm !== '') {
                                $matchedPaperCodes[$pCodeNorm] = true;
                            }
                        }

                        $legacyBlocks = is_string($row->buildings_payload)
                            ? (json_decode($row->buildings_payload, true) ?: [])
                            : [];

                        $derived = $this->deriveBangunanParticulars(
                            (string) $row->application_type_id,
                            (string) $row->title,
                            $legacyBlocks,
                            $paperMatch,
                        );

                        $updatePb = [];
                        $isLegacyPlaceholderUse = $row->building_use === null
                            || trim((string) $row->building_use) === ''
                            || $row->building_use === 'Tidak direkodkan (warisan)';

                        if ($isLegacyPlaceholderUse && $derived['building_use'] !== null) {
                            $updatePb['building_use'] = $derived['building_use'];
                        }
                        if ($row->number_of_storeys === null && $derived['number_of_storeys'] !== null) {
                            $updatePb['number_of_storeys'] = $derived['number_of_storeys'];
                            $stats['bangunan_storeys_populated']++;
                        }
                        if ($row->number_of_units === null && $derived['number_of_units'] !== null) {
                            $updatePb['number_of_units'] = $derived['number_of_units'];
                            $stats['bangunan_units_populated']++;
                        }
                        if ($row->gross_floor_area === null && $derived['gross_floor_area'] !== null) {
                            $updatePb['gross_floor_area'] = $derived['gross_floor_area'];
                            $stats['bangunan_gfa_populated']++;
                        }

                        $isDefaultLegacyNote = $row->technical_notes === null
                            || trim((string) $row->technical_notes) === ''
                            || str_starts_with((string) $row->technical_notes, 'Spesifikasi kumpulan asal dikekalkan');

                        if ($isDefaultLegacyNote && $derived['technical_notes'] !== null) {
                            $updatePb['technical_notes'] = $derived['technical_notes'];
                        }

                        if ($updatePb !== []) {
                            $updatePb['updated_at'] = $now;
                            DB::table('bangunan.app_pb_applications')
                                ->where('application_id', $row->application_id)
                                ->update($updatePb);
                            $stats['bangunan_existing_enriched']++;
                        }

                        // Enrich missing site coordinates if paper has valid Penang Mainland coordinates
                        if ($row->site_id !== null && $row->latitude === null && $paperMatch !== null) {
                            $lat = isset($paperMatch['latitude']) ? (float) $paperMatch['latitude'] : null;
                            $lon = isset($paperMatch['longitude']) ? (float) $paperMatch['longitude'] : null;
                            if ($lat !== null && $lon !== null && $lat >= 5.05 && $lat <= 5.65 && $lon >= 100.30 && $lon <= 100.60) {
                                DB::statement(
                                    'UPDATE core.sites
                                     SET latitude = ?, longitude = ?, location = ST_SetSRID(ST_MakePoint(?, ?), 4326), updated_at = ?
                                     WHERE id = ? AND latitude IS NULL',
                                    [$lat, $lon, $lon, $lat, $now, $row->site_id],
                                );
                                $stats['bangunan_coords_enriched']++;
                            }
                        }

                        // Attach compact working paper if saved locally
                        if ($paperMatch !== null && ! empty($paperMatch['local_attachment_path']) && str_starts_with((string) $paperMatch['local_attachment_path'], 'output/osc-papers/')) {
                            if ($this->attachLocalPaperDocument((string) $row->application_id, $paperDocTypeId, $paperMatch, $now)) {
                                $stats['documents_attached']++;
                            }
                        }
                    }
                });
            });

        if (! $registerNew) {
            return;
        }

        // Register genuinely new 2024-2026 OSC/BGN applications that have no existing MBSP/40 record
        $decisionsByPaper = DB::table('core.osc_minute_decisions as d')
            ->join('core.osc_minute_meetings as m', 'm.id', '=', 'd.minute_meeting_id')
            ->where('d.department_id', 'JBANG')
            ->whereNotNull('d.paper_code')
            ->select([
                'd.id',
                'd.application_id',
                'd.paper_code',
                'd.decision_code',
                'd.decision_date',
                'd.decision_text',
                'm.meeting_number',
                'm.local_attachment_path',
                'm.attachment_sha256',
            ])
            ->orderByDesc('d.decision_date')
            ->get()
            ->keyBy(fn ($d) => $this->normalisePaperCode((string) $d->paper_code));

        $newCandidates = [];
        foreach ($bgnExtracted as $rec) {
            $year = $this->extractYearFromPaperOrDate($rec['paper_code'] ?? null, $rec['meeting_date'] ?? null);
            if ($year < 2024) {
                continue;
            }
            $dNorm = $this->normaliseFileRef($rec['department_file_ref'] ?? null);
            $pNorm = $this->normalisePaperCode($rec['paper_code'] ?? null);
            if ($dNorm !== '' && isset($matchedDeptRefs[$dNorm])) {
                continue;
            }
            if ($pNorm !== '' && isset($matchedPaperCodes[$pNorm])) {
                continue;
            }
            if ($pNorm !== '' && isset($decisionsByPaper[$pNorm]) && $decisionsByPaper[$pNorm]->application_id !== null) {
                continue;
            }
            $dedupeKey = $dNorm !== '' ? 'DEPT:'.$dNorm : ($pNorm !== '' ? 'PAPER:'.$pNorm : '');
            if ($dedupeKey === '' || empty($rec['title'])) {
                continue;
            }
            $newCandidates[$dedupeKey] = $this->mergeBgnRecord($newCandidates[$dedupeKey] ?? null, $rec);
        }

        foreach (array_chunk(array_values($newCandidates), 100) as $chunk) {
            DB::transaction(function () use ($chunk, $decisionsByPaper, $paperDocTypeId, $minuteDocTypeId, $now, &$stats): void {
                foreach ($chunk as $cand) {
                    $pNorm = $this->normalisePaperCode($cand['paper_code'] ?? null);
                    $dec = $pNorm !== '' ? ($decisionsByPaper[$pNorm] ?? null) : null;
                    $subDateStr = $cand['submitted_at'] ?? $cand['meeting_date'] ?? ($dec->decision_date ?? null) ?? '2024-01-01';
                    $subDate = CarbonImmutable::parse($subDateStr);

                    $title = Str::limit(trim((string) $cand['title']), 500, '');
                    $type = $this->inferBangunanType($title);
                    $appId = (string) Str::ulid();
                    $ref = app(ApplicationReferenceGenerator::class)->next($type, $subDate);
                    $extRef = $cand['department_file_ref'] ?? $cand['osc_file_ref'] ?? $cand['paper_code'];

                    [$stage, $status] = $this->resolveStageAndStatusFromDecision($dec->decision_code ?? null);
                    $derived = $this->deriveBangunanParticulars($type, $title, [], $cand);

                    DB::table('core.applications')->insert([
                        'id' => $appId,
                        'application_type_id' => $type,
                        'application_reference' => $ref,
                        'external_reference' => $extRef ? Str::limit((string) $extRef, 255, '') : null,
                        'title' => $title,
                        'description' => sprintf(
                            'Didaftarkan daripada Kertas Mesyuarat JKOSC (%s)%s.',
                            $cand['paper_code'] ?? 'OSC/BGN',
                            ! empty($cand['osc_file_ref']) ? ' · Ruj. OSC: '.$cand['osc_file_ref'] : '',
                        ),
                        'submission_date' => $subDate->toDateString(),
                        'submission_year' => $subDate->year,
                        'responsible_department_id' => 'JBANG',
                        'workflow_template_id' => null,
                        'current_stage' => $stage->value,
                        'current_status' => $status->value,
                        'priority' => 'normal',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    DB::table('bangunan.app_pb_applications')->insert([
                        'application_id' => $appId,
                        'building_category' => $this->inferBangunanCategoryLabel($type, $title),
                        'building_use' => $derived['building_use'] ?? 'Pelan Bangunan (JKOSC)',
                        'number_of_storeys' => $derived['number_of_storeys'],
                        'number_of_units' => $derived['number_of_units'],
                        'gross_floor_area' => $derived['gross_floor_area'],
                        'technical_notes' => $derived['technical_notes'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $this->insertSiteAndLots(
                        $appId,
                        $cand['location'] ?? $title,
                        $cand['district'] ?? $this->inferDistrictFromPaperCode($cand['paper_code'] ?? null),
                        $cand['mukim'] ?? 'Tidak direkodkan',
                        is_array($cand['lots'] ?? null) ? $cand['lots'] : [],
                        isset($cand['latitude']) ? (float) $cand['latitude'] : null,
                        isset($cand['longitude']) ? (float) $cand['longitude'] : null,
                        $now,
                    );

                    $this->insertPartyIfPresent($appId, 'applicant', $cand['applicant_name'] ?? null, null, $now);
                    $this->insertPartyIfPresent($appId, 'owner', $cand['owner_name'] ?? null, null, $now);
                    $this->insertPartyIfPresent($appId, 'consultant', $cand['consultant_name'] ?? null, null, $now);

                    DB::table('core.stage_histories')->insert([
                        'application_id' => $appId,
                        'new_stage' => $stage->value,
                        'new_status' => $status->value,
                        'action' => 'osc_working_paper_imported',
                        'actor_id' => null,
                        'remarks' => sprintf(
                            'Didaftarkan daripada Kertas Mesyuarat JKOSC %s%s.',
                            $cand['paper_code'] ?? '-',
                            $dec !== null ? ' (Keputusan: '.$dec->decision_code.')' : '',
                        ),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    DB::table('core.audit_logs')->insert([
                        'auditable_type' => Application::class,
                        'auditable_id' => $appId,
                        'event' => 'osc_working_paper_imported',
                        'actor_id' => null,
                        'after_values' => json_encode([
                            'source' => $cand['source'] ?? 'osc_working_paper',
                            'paper_code' => $cand['paper_code'] ?? null,
                            'department_file_ref' => $cand['department_file_ref'] ?? null,
                            'application_reference' => $ref,
                        ], JSON_UNESCAPED_UNICODE),
                        'created_at' => $now,
                    ]);

                    if ($dec !== null && $dec->application_id === null) {
                        DB::table('core.osc_minute_decisions')->where('id', $dec->id)->update([
                            'application_id' => $appId,
                            'match_method' => 'phase1_working_paper_created',
                            'updated_at' => $now,
                        ]);
                        $stats['decisions_newly_linked']++;
                    }

                    if (! empty($cand['local_attachment_path']) && str_starts_with((string) $cand['local_attachment_path'], 'output/osc-papers/')) {
                        if ($this->attachLocalPaperDocument($appId, $paperDocTypeId, $cand, $now)) {
                            $stats['documents_attached']++;
                        }
                    }
                    if ($dec !== null && ! empty($dec->local_attachment_path)) {
                        if ($this->attachLocalMinuteDocument($appId, $minuteDocTypeId, $dec, $now)) {
                            $stats['documents_attached']++;
                        }
                    }

                    $stats['bangunan_new_registered']++;
                }
            });
        }
    }

    /**
     * @param  list<array<string, mixed>>  $pkmPtjExtracted
     * @param  array<string, int>  $stats
     */
    private function processPerancang(
        array $pkmPtjExtracted,
        int $paperDocTypeId,
        int $minuteDocTypeId,
        bool $registerNew,
        mixed $now,
        array &$stats,
    ): void {
        // Build index of ALL existing PKM applications so we enrich unextracted ones and never duplicate
        $existingPkm = DB::table('core.applications as a')
            ->join('perancang.app_pkm_applications as p', 'p.application_id', '=', 'a.id')
            ->leftJoin('core.application_sites as asite', function ($join): void {
                $join->on('asite.application_id', '=', 'a.id')->where('asite.is_primary', '=', true);
            })
            ->leftJoin('core.sites as s', 's.id', '=', 'asite.site_id')
            ->where('a.application_type_id', 'PKM')
            ->select([
                'a.id as application_id',
                'a.external_reference',
                'p.legacy_no_fail',
                'p.legacy_fail_m',
                'p.meeting_paper_ref',
                'p.osc_reference',
                'p.brief_extracted_at',
                'p.density',
                'p.plot_ratio',
                'p.number_of_units',
                'p.number_of_storeys',
                's.id as site_id',
                's.latitude',
            ])
            ->get();

        $appByRef = [];
        $appByPaper = [];
        $appMetaById = [];

        foreach ($existingPkm as $row) {
            $appMetaById[$row->application_id] = $row;
            foreach ([$row->external_reference, $row->legacy_no_fail, $row->osc_reference] as $refRaw) {
                $norm = $this->normaliseFileRef($refRaw);
                if ($norm !== '') {
                    $appByRef[$norm] = $row->application_id;
                }
            }
            foreach ([$row->legacy_fail_m, $row->meeting_paper_ref] as $pRaw) {
                $pNorm = $this->normalisePaperCode($pRaw);
                if ($pNorm !== '') {
                    $appByPaper[$pNorm] = $row->application_id;
                }
            }
        }

        $decisionsByPaper = DB::table('core.osc_minute_decisions as d')
            ->join('core.osc_minute_meetings as m', 'm.id', '=', 'd.minute_meeting_id')
            ->where('d.department_id', 'JPBD')
            ->whereNotNull('d.paper_code')
            ->select([
                'd.id',
                'd.application_id',
                'd.paper_code',
                'd.decision_code',
                'd.decision_date',
                'd.decision_text',
                'm.meeting_number',
                'm.local_attachment_path',
                'm.attachment_sha256',
            ])
            ->orderByDesc('d.decision_date')
            ->get()
            ->keyBy(fn ($d) => $this->normalisePaperCode((string) $d->paper_code));

        $toEnrich = [];
        $newCandidates = [];

        foreach ($pkmPtjExtracted as $rec) {
            $data = is_array($rec['data'] ?? null) ? $rec['data'] : [];
            $fNorm = $this->normaliseFileRef($data['file_reference'] ?? null);
            $oNorm = $this->normaliseFileRef($data['osc_reference'] ?? null);
            $pNorm = $this->normalisePaperCode($rec['paper_code'] ?? $data['meeting_paper_ref'] ?? null);

            $matchedAppId = null;
            if ($fNorm !== '' && isset($appByRef[$fNorm])) {
                $matchedAppId = $appByRef[$fNorm];
            } elseif ($pNorm !== '' && isset($appByPaper[$pNorm])) {
                $matchedAppId = $appByPaper[$pNorm];
            } elseif ($oNorm !== '' && isset($appByRef[$oNorm])) {
                $matchedAppId = $appByRef[$oNorm];
            } elseif ($pNorm !== '' && isset($decisionsByPaper[$pNorm]) && $decisionsByPaper[$pNorm]->application_id !== null) {
                $matchedAppId = (string) $decisionsByPaper[$pNorm]->application_id;
            }

            if ($matchedAppId !== null) {
                $meta = $appMetaById[$matchedAppId] ?? null;
                if ($meta !== null && $meta->brief_extracted_at === null) {
                    $toEnrich[$matchedAppId] = $rec;
                } elseif (! empty($rec['local_attachment_path'])) {
                    // Still attach modern working paper if saved locally
                    if ($this->attachLocalPaperDocument($matchedAppId, $paperDocTypeId, $rec, $now)) {
                        $stats['documents_attached']++;
                    }
                }

                continue;
            }

            // Unmatched paper: register if Phase 1A (2024-2026 PKM or PTJ) OR if PTJ (Penamaan Taman & Jalan)
            $isPtj = ($rec['record_kind'] ?? 'PKM') === 'PTJ';
            $isPhase1A = ($rec['phase'] ?? '') === '1A';
            if (! $registerNew || (! $isPhase1A && ! $isPtj)) {
                continue;
            }

            $dedupeKey = $fNorm !== '' ? 'FILE:'.$fNorm : ($pNorm !== '' ? 'PAPER:'.$pNorm : '');
            if ($dedupeKey === '') {
                continue;
            }
            $title = trim((string) ($data['extracted_title'] ?? $rec['tajuk_index'] ?? ''));
            if (mb_strlen($title) < 12) {
                continue;
            }
            // Prefer latest meeting revision if multiple papers share the same file_reference
            $existingCand = $newCandidates[$dedupeKey] ?? null;
            if ($existingCand === null || strcmp((string) ($rec['meeting_date'] ?? ''), (string) ($existingCand['meeting_date'] ?? '')) >= 0) {
                $newCandidates[$dedupeKey] = $rec;
            }
        }

        // Enrich existing unextracted PKM rows
        foreach (array_chunk($toEnrich, 100, true) as $chunk) {
            DB::transaction(function () use ($chunk, $appMetaById, $paperDocTypeId, $now, &$stats): void {
                foreach ($chunk as $appId => $rec) {
                    $meta = $appMetaById[$appId];
                    $data = $rec['data'];
                    $this->persistPkmBriefData(
                        (string) $appId,
                        $meta,
                        $data,
                        (string) ($rec['source_file'] ?? ''),
                        (string) ($rec['source_format'] ?? 'docx'),
                        $now,
                        $stats,
                    );
                    if (! empty($rec['local_attachment_path'])) {
                        if ($this->attachLocalPaperDocument((string) $appId, $paperDocTypeId, $rec, $now)) {
                            $stats['documents_attached']++;
                        }
                    }
                    $stats['pkm_existing_enriched']++;
                }
            });
        }

        // Register new 2024-2026 PKM & PTJ applications
        foreach (array_chunk(array_values($newCandidates), 100) as $chunk) {
            DB::transaction(function () use ($chunk, $decisionsByPaper, $paperDocTypeId, $minuteDocTypeId, $now, &$stats): void {
                foreach ($chunk as $rec) {
                    $data = $rec['data'];
                    $isPtj = ($rec['record_kind'] ?? 'PKM') === 'PTJ';
                    $pNorm = $this->normalisePaperCode($rec['paper_code'] ?? $data['meeting_paper_ref'] ?? null);
                    $dec = $pNorm !== '' ? ($decisionsByPaper[$pNorm] ?? null) : null;

                    $subDateStr = $data['initial_submitted_at']
                        ?? $rec['meeting_date']
                        ?? ($dec->decision_date ?? null)
                        ?? '2024-01-01';
                    $subDate = CarbonImmutable::parse($subDateStr);

                    $appId = (string) Str::ulid();
                    $ref = app(ApplicationReferenceGenerator::class)->next('PKM', $subDate);
                    $extRef = $data['osc_reference'] ?? $data['file_reference'] ?? $rec['paper_code'];
                    $title = Str::limit(trim((string) ($data['extracted_title'] ?? $rec['tajuk_index'])), 500, '');

                    [$stage, $status] = $this->resolveStageAndStatusFromDecision($dec->decision_code ?? null);

                    $ptjDetails = is_array($data['ptj_details'] ?? null) ? $data['ptj_details'] : [];
                    $gardenNames = implode(', ', $ptjDetails['proposed_garden_names'] ?? []);
                    $roadNames = implode(', ', array_slice($ptjDetails['proposed_road_names'] ?? [], 0, 12));

                    $descParts = [
                        sprintf('Didaftarkan daripada Kertas Mesyuarat JKOSC (%s)', $rec['paper_code'] ?? ($isPtj ? 'OSC/PTJ' : 'OSC/PKM')),
                    ];
                    if (! empty($data['file_reference'])) {
                        $descParts[] = 'No. Fail: '.$data['file_reference'];
                    }
                    if ($isPtj && $gardenNames !== '') {
                        $descParts[] = 'Cadangan Nama Taman: '.$gardenNames;
                    }
                    if ($isPtj && ! empty($ptjDetails['parent_pkm_ref'])) {
                        $descParts[] = 'Rujukan PKM Induk: '.$ptjDetails['parent_pkm_ref'];
                    }

                    DB::table('core.applications')->insert([
                        'id' => $appId,
                        'application_type_id' => 'PKM',
                        'application_reference' => $ref,
                        'external_reference' => $extRef ? Str::limit((string) $extRef, 255, '') : null,
                        'title' => $title,
                        'description' => implode(' · ', $descParts),
                        'submission_date' => $subDate->toDateString(),
                        'submission_year' => $subDate->year,
                        'responsible_department_id' => 'JPBD',
                        'workflow_template_id' => null,
                        'current_stage' => $stage->value,
                        'current_status' => $status->value,
                        'priority' => 'normal',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $proposedUse = $isPtj
                        ? Str::limit('Penamaan Taman & Jalan'.($gardenNames !== '' ? ': '.$gardenNames : '').($roadNames !== '' ? ' ('.$roadNames.')' : ''), 255, '')
                        : Str::limit($this->inferProposedLandUse($title), 255, '');

                    DB::table('perancang.app_pkm_applications')->insert([
                        'application_id' => $appId,
                        'permission_category' => $isPtj ? 'Penamaan Taman dan Jalan (PTJ)' : (($data['is_appeal'] ?? false) ? 'Rayuan Kebenaran Merancang' : 'Kebenaran Merancang (JKOSC)'),
                        'permission_type' => $isPtj ? 'Penamaan Taman & Jalan' : 'Pembangunan Tanah / Bangunan',
                        'existing_land_use' => Str::limit((string) ($data['site_condition'] ?? 'Mengikut brif mesyuarat'), 255, ''),
                        'proposed_land_use' => $proposedUse,
                        'legacy_no_fail' => $this->limitStr($data['file_reference'] ?? null, 120),
                        'legacy_fail_m' => $this->limitStr($rec['paper_code'] ?? null, 120),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $siteId = $this->insertSiteAndLots(
                        $appId,
                        $data['site_placement'] ?? $title,
                        $data['extracted_district'] ?? $this->inferDistrictFromPaperCode($rec['paper_code'] ?? null),
                        $data['extracted_mukim'] ?? 'Tidak direkodkan',
                        is_array($data['extracted_lots'] ?? null) ? $data['extracted_lots'] : [],
                        isset($data['latitude']) ? (float) $data['latitude'] : null,
                        isset($data['longitude']) ? (float) $data['longitude'] : null,
                        $now,
                    );

                    if ($isPtj && empty($data['layout_plan_ref']) && ! empty($ptjDetails['parent_pkm_ref'])) {
                        $data['layout_plan_ref'] = $ptjDetails['parent_pkm_ref'];
                    }
                    if ($isPtj && $roadNames !== '' && empty($data['road_access'])) {
                        $data['road_access'] = 'Cadangan Nama Jalan: '.$roadNames;
                    }

                    $metaStub = (object) [
                        'density' => null,
                        'plot_ratio' => null,
                        'number_of_units' => null,
                        'number_of_storeys' => null,
                        'site_id' => $siteId,
                        'latitude' => $data['latitude'] ?? null,
                    ];

                    $this->persistPkmBriefData(
                        $appId,
                        $metaStub,
                        $data,
                        (string) ($rec['source_file'] ?? ''),
                        (string) ($rec['source_format'] ?? 'docx'),
                        $now,
                        $stats,
                    );

                    $this->insertPartyIfPresent($appId, 'applicant', $data['applicant_name'] ?? null, $data['applicant_address'] ?? null, $now);
                    $this->insertPartyIfPresent($appId, 'consultant', $data['architect_name'] ?? null, $data['architect_address'] ?? null, $now);
                    if (! empty($data['developer_company_name']) && ($data['developer_company_name'] !== ($data['applicant_name'] ?? null))) {
                        $this->insertPartyIfPresent($appId, 'developer', (string) $data['developer_company_name'], $data['developer_registered_address'] ?? null, $now, $data['developer_ssm_number'] ?? null);
                    }

                    DB::table('core.stage_histories')->insert([
                        'application_id' => $appId,
                        'new_stage' => $stage->value,
                        'new_status' => $status->value,
                        'action' => 'osc_working_paper_imported',
                        'actor_id' => null,
                        'remarks' => sprintf(
                            'Didaftarkan daripada Kertas Mesyuarat JKOSC %s%s.',
                            $rec['paper_code'] ?? '-',
                            $dec !== null ? ' (Keputusan: '.$dec->decision_code.')' : '',
                        ),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    DB::table('core.audit_logs')->insert([
                        'auditable_type' => Application::class,
                        'auditable_id' => $appId,
                        'event' => 'osc_working_paper_imported',
                        'actor_id' => null,
                        'after_values' => json_encode([
                            'source' => 'osc_working_paper_'.$rec['phase'],
                            'record_kind' => $rec['record_kind'],
                            'paper_code' => $rec['paper_code'] ?? null,
                            'file_reference' => $data['file_reference'] ?? null,
                            'application_reference' => $ref,
                        ], JSON_UNESCAPED_UNICODE),
                        'created_at' => $now,
                    ]);

                    if ($dec !== null && $dec->application_id === null) {
                        DB::table('core.osc_minute_decisions')->where('id', $dec->id)->update([
                            'application_id' => $appId,
                            'match_method' => 'phase1_working_paper_created',
                            'updated_at' => $now,
                        ]);
                        $stats['decisions_newly_linked']++;
                    }

                    if (! empty($rec['local_attachment_path'])) {
                        if ($this->attachLocalPaperDocument($appId, $paperDocTypeId, $rec, $now)) {
                            $stats['documents_attached']++;
                        }
                    }
                    if ($dec !== null && ! empty($dec->local_attachment_path)) {
                        if ($this->attachLocalMinuteDocument($appId, $minuteDocTypeId, $dec, $now)) {
                            $stats['documents_attached']++;
                        }
                    }

                    if ($isPtj) {
                        $stats['ptj_new_registered']++;
                    } else {
                        $stats['pkm_new_registered']++;
                    }
                }
            });
        }
    }

    /**
     * Derive Bangunan particulars from legacy buildings_payload + matched OSC/BGN working paper.
     *
     * @param  list<array<string, mixed>>  $legacyBlocks
     * @param  array<string, mixed>|null  $paper
     * @return array{
     *     building_use: ?string,
     *     number_of_storeys: ?int,
     *     number_of_units: ?int,
     *     gross_floor_area: ?float,
     *     technical_notes: ?string
     * }
     */
    private function deriveBangunanParticulars(
        string $appType,
        string $title,
        array $legacyBlocks,
        ?array $paper,
    ): array {
        $mainBlocks = [];
        $allUses = [];
        $hasSpah = false;
        $hasOttv = false;
        $hasOku = false;

        foreach ($legacyBlocks as $b) {
            if (! is_array($b)) {
                continue;
            }
            $jenis = trim((string) ($b['sb_jenis_binaan'] ?? ''));
            if ($jenis !== '' && ! in_array($jenis, $allUses, true)) {
                $allUses[] = $jenis;
            }
            if (! empty($b['bgn_chk_spah'])) {
                $hasSpah = true;
            }
            if (! empty($b['bgn_chk_ottv'])) {
                $hasOttv = true;
            }
            if (! empty($b['bgn_chk_oku'])) {
                $hasOku = true;
            }

            $upJ = mb_strtoupper($jenis);
            $isNonFloor = false;
            foreach (self::ANCILLARY_NON_FLOOR_KEYWORDS as $kw) {
                if (str_contains($upJ, $kw)) {
                    $isNonFloor = true;
                    break;
                }
            }
            if (! $isNonFloor) {
                $mainBlocks[] = $b;
            }
        }

        $buildingUse = null;
        $storeys = null;
        $units = null;
        $gfa = null;

        if ($mainBlocks !== []) {
            $mainUses = [];
            $primaryUnitBlocks = [];
            $allMainUnits = 0;
            $maxStoreys = 0;
            $sumArea = 0.0;

            foreach ($mainBlocks as $mb) {
                $jenis = trim((string) ($mb['sb_jenis_binaan'] ?? ''));
                if ($jenis !== '' && ! in_array($jenis, $mainUses, true)) {
                    $mainUses[] = $jenis;
                }
                $st = (int) ($mb['bgn_tingkat'] ?? 0);
                if ($st >= 1 && $st <= 120 && $st > $maxStoreys) {
                    $maxStoreys = $st;
                }
                $u = (int) ($mb['bgn_unit'] ?? 0);
                if ($u > 0 && $u <= 50000) {
                    $allMainUnits += $u;
                    $upJ = mb_strtoupper($jenis);
                    $isSupport = false;
                    foreach (self::UTILITY_SUPPORT_KEYWORDS as $ukw) {
                        if (str_contains($upJ, $ukw)) {
                            $isSupport = true;
                            break;
                        }
                    }
                    if (! $isSupport) {
                        $primaryUnitBlocks[] = $u;
                    }
                }
                $luas = isset($mb['bgn_luas']) ? (float) $mb['bgn_luas'] : 0.0;
                if ($luas > 0 && $luas <= 5_000_000) {
                    $sumArea += $luas;
                }
            }

            if ($mainUses !== []) {
                $buildingUse = Str::limit(implode(', ', array_slice($mainUses, 0, 5)), 250, '…');
            }
            if ($maxStoreys > 0) {
                $storeys = $maxStoreys;
            }
            $unitTotal = $primaryUnitBlocks !== [] ? array_sum($primaryUnitBlocks) : $allMainUnits;
            if ($unitTotal > 0) {
                $units = $unitTotal;
            }
            if ($sumArea > 0) {
                $gfa = round($sumArea, 2);
            }
        } elseif ($allUses !== []) {
            $buildingUse = Str::limit(implode(', ', array_slice($allUses, 0, 4)), 250, '…');
            $uSum = 0;
            foreach ($legacyBlocks as $b) {
                $u = (int) ($b['bgn_unit'] ?? 0);
                if ($u > 0 && $u <= 10000) {
                    $uSum += $u;
                }
            }
            if ($uSum > 0) {
                $units = $uSum;
            }
        }

        // Supplement any remaining blanks from matched OSC/BGN working paper or title
        if ($buildingUse === null && ! empty($paper['building_use'])) {
            $buildingUse = Str::limit((string) $paper['building_use'], 250, '');
        }
        if ($buildingUse === null) {
            $buildingUse = $this->inferBuildingUseFromTitle($appType, $title);
        }

        if ($storeys === null && isset($paper['number_of_storeys']) && (int) $paper['number_of_storeys'] >= 1 && (int) $paper['number_of_storeys'] <= 120) {
            $storeys = (int) $paper['number_of_storeys'];
        }
        if ($storeys === null) {
            $storeys = $this->inferStoreysFromTitle($title);
        }

        if ($units === null && isset($paper['number_of_units']) && (int) $paper['number_of_units'] >= 1 && (int) $paper['number_of_units'] <= 50000) {
            $units = (int) $paper['number_of_units'];
        }
        if ($units === null) {
            $units = $this->inferUnitsFromTitle($title);
        }

        if ($gfa === null && isset($paper['gross_floor_area_sqm']) && (float) $paper['gross_floor_area_sqm'] > 0 && (float) $paper['gross_floor_area_sqm'] <= 5_000_000) {
            $gfa = round((float) $paper['gross_floor_area_sqm'], 2);
        }

        $noteParts = [];
        if ($legacyBlocks !== []) {
            $flags = array_values(array_filter([
                $hasSpah ? 'SPAH' : null,
                $hasOttv ? 'OTTV' : null,
                $hasOku ? 'OKU' : null,
            ]));
            $noteParts[] = sprintf(
                'Disatukan daripada %d kumpulan binaan rekod asal%s.',
                count($legacyBlocks),
                $flags !== [] ? ' (Penanda pematuhan: '.implode(', ', $flags).')' : '',
            );
        }
        if ($paper !== null) {
            $pLine = 'Kertas JKOSC: '.($paper['paper_code'] ?? 'OSC/BGN');
            if (! empty($paper['meeting_number'])) {
                $pLine .= ' (Mesyuarat '.$paper['meeting_number'].(! empty($paper['meeting_date']) ? ' pada '.$paper['meeting_date'] : '').')';
            }
            if (! empty($paper['layout_plan_ref'])) {
                $pLine .= ' · Pelan Susunatur: '.$paper['layout_plan_ref'];
            }
            if (! empty($paper['agencies_consulted']) && is_array($paper['agencies_consulted'])) {
                $pLine .= ' · Agensi dirujuk: '.implode(', ', array_slice($paper['agencies_consulted'], 0, 8));
            }
            $noteParts[] = $pLine;
        }

        return [
            'building_use' => $buildingUse,
            'number_of_storeys' => $storeys,
            'number_of_units' => $units,
            'gross_floor_area' => $gfa,
            'technical_notes' => $noteParts !== [] ? implode("\n", $noteParts) : null,
        ];
    }

    /**
     * Persist extracted PKM / PTJ brief fields and child tables idempotently.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, int>  $stats
     */
    private function persistPkmBriefData(
        string $appId,
        object $meta,
        array $data,
        string $sourceFile,
        string $sourceFormat,
        mixed $now,
        array &$stats,
    ): void {
        $updatePkm = [
            'brief_form_code' => $this->limitStr($data['brief_form_code'] ?? null, 30),
            'brief_template_version' => $this->limitStr($data['brief_template_version'] ?? null, 80),
            'committee_name' => $this->limitStr($data['committee_name'] ?? null, 160),
            'meeting_number' => $this->limitStr($data['meeting_number'] ?? null, 40),
            'meeting_date' => $data['meeting_date'] ?? null,
            'meeting_paper_ref' => $this->limitStr($data['meeting_paper_ref'] ?? null, 120),
            'layout_plan_ref' => $this->limitStr($data['layout_plan_ref'] ?? null, 80),
            'osc_reference' => $this->limitStr($data['osc_reference'] ?? null, 160),
            'is_appeal' => (bool) ($data['is_appeal'] ?? false),
            'initial_submitted_at' => $data['initial_submitted_at'] ?? null,
            'resubmitted_at' => $data['resubmitted_at'] ?? null,
            'plan_fee_paid_at' => $data['plan_fee_paid_at'] ?? null,
            'plan_fee_amount' => $this->validDecimal($data['plan_fee_amount'] ?? null, 9999999999.99),
            'gdv_amount' => $this->validDecimal($data['gdv_amount'] ?? null, 999999999999.99),
            'total_floor_area_sqft' => $this->validDecimal($data['total_floor_area_sqft'] ?? null, 9999999999.99),
            'total_floor_area_sqm' => $this->validDecimal($data['total_floor_area_sqm'] ?? null, 9999999999.99),
            'density_allowed_without_charge' => $this->limitStr($data['density_allowed_without_charge'] ?? null, 80),
            'density_max_with_charge' => $this->limitStr($data['density_max_with_charge'] ?? null, 80),
            'density_proposed_text' => $this->limitStr($data['density_proposed_text'] ?? null, 80),
            'plot_ratio_allowed_without_charge' => $this->limitStr($data['plot_ratio_allowed_without_charge'] ?? null, 60),
            'plot_ratio_allowed_with_charge' => $this->limitStr($data['plot_ratio_allowed_with_charge'] ?? null, 60),
            'plot_ratio_proposed_text' => $this->limitStr($data['plot_ratio_proposed_text'] ?? null, 60),
            'open_space_required_sqm' => $this->validDecimal($data['open_space_required_sqm'] ?? null, 99999999.99),
            'open_space_provided_sqm' => $this->validDecimal($data['open_space_provided_sqm'] ?? null, 99999999.99),
            'open_space_percentage' => $this->validDecimal($data['open_space_percentage'] ?? null, 999.99),
            'open_space_notes' => $data['open_space_notes'] ?? null,
            'car_parking_required' => $this->validInt($data['car_parking_required'] ?? null),
            'car_parking_provided' => $this->validInt($data['car_parking_provided'] ?? null),
            'motorcycle_parking_required' => $this->validInt($data['motorcycle_parking_required'] ?? null),
            'motorcycle_parking_provided' => $this->validInt($data['motorcycle_parking_provided'] ?? null),
            'oku_parking_provided' => $this->validInt($data['oku_parking_provided'] ?? null),
            'evcb_parking_provided' => $this->validInt($data['evcb_parking_provided'] ?? null),
            'developer_company_name' => $this->limitStr($data['developer_company_name'] ?? null, 255),
            'developer_ssm_number' => $this->limitStr($data['developer_ssm_number'] ?? null, 100),
            'developer_registered_address' => $data['developer_registered_address'] ?? null,
            'developer_operating_address' => $data['developer_operating_address'] ?? null,
            'developer_directors' => $data['developer_directors'] ?? null,
            'land_owners_text' => $data['land_owners_text'] ?? null,
            'power_of_attorney_ref' => $this->limitStr($data['power_of_attorney_ref'] ?? null, 255),
            'land_category' => $data['land_category'] ?? null,
            'declared_land_area_text' => $data['declared_land_area_text'] ?? null,
            'site_placement' => $data['site_placement'] ?? null,
            'declared_coordinates_text' => $this->limitStr($data['declared_coordinates_text'] ?? null, 120),
            'declared_parliament' => $this->limitStr($data['declared_parliament'] ?? null, 100),
            'declared_dun' => $this->limitStr($data['declared_dun'] ?? null, 100),
            'site_condition' => $data['site_condition'] ?? null,
            'assessment_tax_note' => $data['assessment_tax_note'] ?? null,
            'structure_plan_zoning' => $data['structure_plan_zoning'] ?? null,
            'local_plan_zoning' => $data['local_plan_zoning'] ?? null,
            'rezoning_notes' => $data['rezoning_notes'] ?? null,
            'road_access' => $data['road_access'] ?? null,
            'drainage_outfall' => $data['drainage_outfall'] ?? null,
            'infra_charge_density_amount' => $this->validDecimal($data['infra_charge_density_amount'] ?? null, 9999999999.99),
            'infra_charge_floor_area_amount' => $this->validDecimal($data['infra_charge_floor_area_amount'] ?? null, 9999999999.99),
            'infra_charge_plot_ratio_amount' => $this->validDecimal($data['infra_charge_plot_ratio_amount'] ?? null, 9999999999.99),
            'infra_charge_details' => json_encode($data['infra_charge_details'] ?? [], JSON_UNESCAPED_UNICODE),
            'sec21_notice_taken' => isset($data['sec21_notice_taken']) ? (bool) $data['sec21_notice_taken'] : null,
            'objection_hearing_meeting' => $this->limitStr($data['objection_hearing_meeting'] ?? null, 120),
            'objection_hearing_date' => $data['objection_hearing_date'] ?? null,
            'objection_summary' => $data['objection_summary'] ?? null,
            'director_opinion' => $data['director_opinion'] ?? null,
            'committee_decision_request' => $data['committee_decision_request'] ?? null,
            'signatory_name' => $this->limitStr($data['signatory_name'] ?? null, 160),
            'signatory_title' => $this->limitStr($data['signatory_title'] ?? null, 160),
            'prepared_by' => $this->limitStr($data['prepared_by'] ?? null, 160),
            'reviewed_by_1' => $this->limitStr($data['reviewed_by_1'] ?? null, 160),
            'reviewed_by_2' => $this->limitStr($data['reviewed_by_2'] ?? null, 160),
            'brief_source_file' => $this->limitStr($sourceFile, 255),
            'brief_source_format' => $this->limitStr($sourceFormat, 20),
            'brief_extracted_at' => $now,
            'brief_extraction_status' => 'extracted',
            'brief_payload' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'updated_at' => $now,
        ];

        if ($meta->density === null && isset($data['density_numeric'])) {
            $updatePkm['density'] = $this->validDecimal($data['density_numeric'], 99999999.99);
        }
        if ($meta->plot_ratio === null && isset($data['plot_ratio_numeric'])) {
            $updatePkm['plot_ratio'] = $this->validDecimal($data['plot_ratio_numeric'], 99999.999);
        }
        if ($meta->number_of_units === null && isset($data['total_units']) && (int) $data['total_units'] > 0) {
            $updatePkm['number_of_units'] = $this->validInt($data['total_units']);
        }
        if ($meta->number_of_storeys === null && isset($data['max_storeys']) && (int) $data['max_storeys'] > 0 && (int) $data['max_storeys'] <= 200) {
            $updatePkm['number_of_storeys'] = (int) $data['max_storeys'];
        }

        DB::table('perancang.app_pkm_applications')->where('application_id', $appId)->update($updatePkm);

        // Child components
        DB::table('perancang.app_pkm_components')->where('application_id', $appId)->delete();
        $compInserts = [];
        foreach (($data['components'] ?? []) as $idx => $r) {
            $name = $this->limitStr($r['name'] ?? null, 255);
            if ($name === null) {
                continue;
            }
            $compInserts[] = [
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'phase' => $this->limitStr($r['phase'] ?? null, 80),
                'block_or_type' => $this->limitStr($r['block_or_type'] ?? null, 100),
                'name' => $name,
                'category' => $this->limitStr($r['category'] ?? null, 100),
                'number_of_units' => $this->validInt($r['number_of_units'] ?? null),
                'number_of_storeys' => $this->validInt($r['number_of_storeys'] ?? null, 200),
                'unit_floor_area_sqft' => $this->validDecimal($r['unit_floor_area_sqft'] ?? null, 99999999.99),
                'unit_floor_area_sqm' => $this->validDecimal($r['unit_floor_area_sqm'] ?? null, 99999999.99),
                'total_floor_area_sqft' => $this->validDecimal($r['total_floor_area_sqft'] ?? null, 9999999999.99),
                'floor_area' => $this->validDecimal($r['floor_area'] ?? null, 9999999999.99),
                'percentage' => $this->validDecimal($r['percentage'] ?? null, 999.99),
                'notes' => $r['notes'] ?? null,
                'sort_order' => (int) ($r['sort_order'] ?? ($idx + 1)),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($compInserts !== []) {
            DB::table('perancang.app_pkm_components')->insert($compInserts);
            $stats['pkm_components_saved'] += count($compInserts);
        }

        // Child facilities
        DB::table('perancang.app_pkm_facilities')->where('application_id', $appId)->delete();
        $facInserts = [];
        foreach (($data['facilities'] ?? []) as $idx => $r) {
            $name = $this->limitStr($r['name'] ?? null, 255);
            if ($name === null) {
                continue;
            }
            $facInserts[] = [
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'phase' => $this->limitStr($r['phase'] ?? null, 80),
                'facility_type' => $this->limitStr($r['facility_type'] ?? 'lain_lain', 80) ?? 'lain_lain',
                'name' => $name,
                'units_required' => $this->validInt($r['units_required'] ?? null),
                'units_provided' => $this->validInt($r['units_provided'] ?? null),
                'units_surplus' => isset($r['units_surplus']) && is_numeric($r['units_surplus']) ? max(-1000000, min(1000000, (int) $r['units_surplus'])) : null,
                'area_text' => $this->limitStr($r['area_text'] ?? null, 160),
                'area_sqm' => $this->validDecimal($r['area_sqm'] ?? null, 99999999.99),
                'percentage' => $this->validDecimal($r['percentage'] ?? null, 999.99),
                'notes' => $r['notes'] ?? null,
                'sort_order' => (int) ($r['sort_order'] ?? ($idx + 1)),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($facInserts !== []) {
            DB::table('perancang.app_pkm_facilities')->insert($facInserts);
        }

        // Child technical reviews
        DB::table('perancang.app_pkm_technical_reviews')->where('application_id', $appId)->delete();
        $trInserts = [];
        foreach (($data['technical_reviews'] ?? []) as $idx => $r) {
            $agencyName = $this->limitStr($r['agency_name'] ?? null, 255);
            if ($agencyName === null) {
                continue;
            }
            $trInserts[] = [
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'item_number' => $this->limitStr($r['item_number'] ?? null, 20),
                'agency_code' => $this->limitStr($r['agency_code'] ?? 'OTHER', 60) ?? 'OTHER',
                'agency_name' => $agencyName,
                'stance' => $this->limitStr($r['stance'] ?? 'makluman', 40) ?? 'makluman',
                'reference_no' => $this->limitStr($r['reference_no'] ?? null, 255),
                'review_date' => $r['review_date'] ?? null,
                'is_osc_online' => (bool) ($r['is_osc_online'] ?? false),
                'comments' => $r['comments'] ?? null,
                'sort_order' => (int) ($r['sort_order'] ?? ($idx + 1)),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($trInserts !== []) {
            DB::table('perancang.app_pkm_technical_reviews')->insert($trInserts);
            $stats['pkm_technical_reviews_saved'] += count($trInserts);
        }

        // Child conditions
        DB::table('perancang.app_pkm_conditions')
            ->where('application_id', $appId)
            ->where('source', 'osc_brief')
            ->delete();
        $condInserts = [];
        foreach (($data['conditions'] ?? []) as $idx => $r) {
            $txt = trim((string) ($r['condition_text'] ?? ''));
            if ($txt === '') {
                continue;
            }
            $condInserts[] = [
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'source' => 'osc_brief',
                'condition_number' => max(1, min(300, (int) ($r['condition_number'] ?? ($idx + 1)))),
                'condition_text' => $txt,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($condInserts !== []) {
            DB::table('perancang.app_pkm_conditions')->insert($condInserts);
            $stats['pkm_conditions_saved'] += count($condInserts);
        }
    }

    /**
     * @param  list<string>  $lots
     */
    private function insertSiteAndLots(
        string $appId,
        string $address,
        ?string $district,
        ?string $mukim,
        array $lots,
        ?float $lat,
        ?float $lon,
        mixed $now,
    ): string {
        $siteId = (string) Str::ulid();
        $distVal = $district ?: 'Tidak direkodkan';
        $mukimVal = $mukim ?: 'Tidak direkodkan';
        $hasValidPoint = $lat !== null && $lon !== null && $lat >= 5.05 && $lat <= 5.65 && $lon >= 100.30 && $lon <= 100.60;

        DB::table('core.sites')->insert([
            'id' => $siteId,
            'development_address' => Str::limit(trim($address), 500, ''),
            'district' => $distVal,
            'mukim' => $mukimVal,
            'state' => 'Pulau Pinang',
            'latitude' => $hasValidPoint ? $lat : null,
            'longitude' => $hasValidPoint ? $lon : null,
            'boundary_status' => 'missing',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($hasValidPoint) {
            DB::statement(
                'UPDATE core.sites SET location = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
                [$lon, $lat, $siteId],
            );
        }

        DB::table('core.application_sites')->insert([
            'application_id' => $appId,
            'site_id' => $siteId,
            'is_primary' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (array_slice($lots, 0, 25) as $lotToken) {
            $cleanLot = trim((string) $lotToken);
            if ($cleanLot === '') {
                continue;
            }
            $lotId = (string) Str::ulid();
            DB::table('core.lots')->insert([
                'id' => $lotId,
                'lot_number' => Str::limit($cleanLot, 100, ''),
                'lot_type' => str_starts_with(strtoupper($cleanLot), 'PT') ? 'PT' : 'Lot',
                'district' => $distVal,
                'mukim' => $mukimVal,
                'state' => 'Pulau Pinang',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('core.application_lots')->insert([
                'application_id' => $appId,
                'lot_id' => $lotId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $siteId;
    }

    private function insertPartyIfPresent(
        string $appId,
        string $role,
        ?string $name,
        ?string $address,
        mixed $now,
        ?string $regNo = null,
    ): void {
        $cleanName = $name !== null ? trim($name) : '';
        if ($cleanName === '' || $cleanName === '-') {
            return;
        }
        $partyId = (string) Str::ulid();
        $partyType = preg_match('/\b(?:SDN\.?\s*BHD|BERHAD|TETUAN|ARKITEK|ARCHITECT|JURUTERA|CONSULT|ENTERPRISE)\b/iu', $cleanName)
            ? 'organisation'
            : 'individual';

        $snapshot = [
            'party_type' => $partyType,
            'name' => Str::limit($cleanName, 255, ''),
            'registration_number' => $this->limitStr($regNo, 100),
            'email' => null,
            'phone' => null,
            'address' => $address ? Str::limit(trim($address), 500, '') : null,
        ];

        DB::table('core.parties')->insert([
            'id' => $partyId,
            ...$snapshot,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('core.application_parties')->insert([
            'application_id' => $appId,
            'party_id' => $partyId,
            'role' => $role,
            'is_primary' => $role === 'applicant',
            'submitted_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $rec
     */
    private function attachLocalPaperDocument(string $appId, int $docTypeId, array $rec, mixed $now): bool
    {
        $rel = str_replace('\\', '/', (string) ($rec['local_attachment_path'] ?? ''));
        if ($rel === '' || ! str_starts_with($rel, 'output/osc-papers/')) {
            return false;
        }
        $abs = base_path($rel);
        if (! is_file($abs)) {
            return false;
        }
        $size = filesize($abs);
        if ($size === false || $size <= 0) {
            return false;
        }

        $storagePath = 'osc-papers://'.substr($rel, strlen('output/osc-papers/'));
        $already = DB::table('core.application_documents')
            ->where('application_id', $appId)
            ->where('storage_path', $storagePath)
            ->exists();
        if ($already) {
            return false;
        }

        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'doc' => 'application/msword',
            'odt' => 'application/vnd.oasis.opendocument.text',
            'zip' => 'application/zip',
            default => 'application/octet-stream',
        };
        $sha = ! empty($rec['sha256']) ? (string) $rec['sha256'] : hash_file('sha256', $abs);
        $codeLabel = preg_replace('/[^A-Za-z0-9_\-]+/', '_', (string) ($rec['paper_code'] ?? 'JKOSC')) ?: 'JKOSC';
        $displayName = sprintf('Kertas_Mesyuarat_%s.%s', $codeLabel, $ext ?: 'docx');

        $nextRev = (int) DB::table('core.application_documents')
            ->where('application_id', $appId)
            ->where('document_type_id', $docTypeId)
            ->max('revision_number') + 1;

        DB::table('core.application_documents')
            ->where('application_id', $appId)
            ->where('document_type_id', $docTypeId)
            ->where('is_current', true)
            ->update(['is_current' => false, 'updated_at' => $now]);

        DB::table('core.application_documents')->insert([
            'id' => (string) Str::ulid(),
            'application_id' => $appId,
            'document_type_id' => $docTypeId,
            'revision_number' => $nextRev,
            'original_name' => Str::limit($displayName, 255, ''),
            'storage_path' => $storagePath,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'checksum_sha256' => $sha,
            'scan_status' => 'clean',
            'scanned_at' => $now,
            'uploaded_by' => null,
            'uploaded_at' => $now,
            'verification_status' => DocumentVerificationStatus::Accepted->value,
            'verification_remarks' => 'Kertas Mesyuarat JKOSC rasmi daripada arkib E-Surat MBSP.',
            'verified_by' => null,
            'verified_at' => $now,
            'is_current' => true,
            'supersedes_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return true;
    }

    private function attachLocalMinuteDocument(string $appId, int $docTypeId, object $dec, mixed $now): bool
    {
        $rel = str_replace('\\', '/', (string) ($dec->local_attachment_path ?? ''));
        if ($rel === '' || ! str_starts_with($rel, 'output/osc-minutes/')) {
            return false;
        }
        $abs = base_path($rel);
        if (! is_file($abs)) {
            return false;
        }
        $size = filesize($abs);
        if ($size === false || $size <= 0) {
            return false;
        }

        $storagePath = 'osc-minutes://'.substr($rel, strlen('output/osc-minutes/'));
        $already = DB::table('core.application_documents')
            ->where('application_id', $appId)
            ->where('storage_path', $storagePath)
            ->exists();
        if ($already) {
            return false;
        }

        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'doc' => 'application/msword',
            default => 'application/octet-stream',
        };
        $sha = ! empty($dec->attachment_sha256) ? (string) $dec->attachment_sha256 : hash_file('sha256', $abs);
        $displayName = sprintf(
            'Minit_Mesyuarat_JKOSC_%s.%s',
            str_replace(['/', ' '], ['-', '_'], (string) ($dec->meeting_number ?? 'OSC')),
            $ext ?: 'pdf',
        );

        DB::table('core.application_documents')->insert([
            'id' => (string) Str::ulid(),
            'application_id' => $appId,
            'document_type_id' => $docTypeId,
            'revision_number' => 1,
            'original_name' => Str::limit($displayName, 255, ''),
            'storage_path' => $storagePath,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'checksum_sha256' => $sha,
            'scan_status' => 'clean',
            'scanned_at' => $now,
            'uploaded_by' => null,
            'uploaded_at' => $now,
            'verification_status' => DocumentVerificationStatus::Accepted->value,
            'verification_remarks' => 'Minit Mesyuarat JKOSC rasmi daripada arkib E-Surat MBSP.',
            'verified_by' => null,
            'verified_at' => $now,
            'is_current' => true,
            'supersedes_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return true;
    }

    private function relinkUnmatchedDecisions(mixed $now): int
    {
        $apps = DB::table('core.applications')
            ->whereNotNull('external_reference')
            ->select('id', 'responsible_department_id', 'external_reference')
            ->get();

        $appByDeptAndRef = [];
        foreach ($apps as $a) {
            $norm = $this->normaliseFileRef($a->external_reference);
            if ($norm !== '') {
                $appByDeptAndRef[$a->responsible_department_id.'|'.$norm] = $a->id;
            }
        }

        $linked = 0;
        $unlinked = DB::table('core.osc_minute_decisions')
            ->whereNull('application_id')
            ->whereIn('department_id', ['JBANG', 'JPBD'])
            ->select('id', 'department_id', 'department_file_ref', 'osc_file_ref')
            ->get();

        foreach ($unlinked as $d) {
            $matchId = null;
            foreach ([$d->department_file_ref, $d->osc_file_ref] as $candRef) {
                $norm = $this->normaliseFileRef($candRef);
                if ($norm !== '' && isset($appByDeptAndRef[$d->department_id.'|'.$norm])) {
                    $matchId = $appByDeptAndRef[$d->department_id.'|'.$norm];
                    break;
                }
            }
            if ($matchId !== null) {
                DB::table('core.osc_minute_decisions')->where('id', $d->id)->update([
                    'application_id' => $matchId,
                    'match_method' => 'phase1_file_ref_match',
                    'updated_at' => $now,
                ]);
                $linked++;
            }
        }

        return $linked;
    }

    private function linkDevelopmentCases(mixed $now): int
    {
        // Link applications sharing an exact parent PKM layout_plan_ref (e.g., PTJ or Bangunan -> parent PKM)
        $pkmByFileRef = [];
        $pkmRows = DB::table('core.applications as a')
            ->join('perancang.app_pkm_applications as p', 'p.application_id', '=', 'a.id')
            ->where('a.application_type_id', 'PKM')
            ->select('a.id', 'a.title', 'a.development_case_id', 'a.external_reference', 'p.legacy_no_fail')
            ->get();

        foreach ($pkmRows as $pr) {
            foreach ([$pr->external_reference, $pr->legacy_no_fail] as $raw) {
                $norm = $this->normaliseFileRef($raw);
                if ($norm !== '') {
                    $pkmByFileRef[$norm] = $pr;
                }
            }
        }

        $linked = 0;
        $ptjChildren = DB::table('core.applications as a')
            ->join('perancang.app_pkm_applications as p', 'p.application_id', '=', 'a.id')
            ->where('p.permission_category', 'Penamaan Taman dan Jalan (PTJ)')
            ->whereNull('a.development_case_id')
            ->whereNotNull('p.layout_plan_ref')
            ->select('a.id', 'p.layout_plan_ref')
            ->get();

        foreach ($ptjChildren as $child) {
            $parentNorm = $this->normaliseFileRef($child->layout_plan_ref);
            $parent = $parentNorm !== '' ? ($pkmByFileRef[$parentNorm] ?? null) : null;
            if ($parent === null || $parent->id === $child->id) {
                continue;
            }

            $caseId = $parent->development_case_id;
            if ($caseId === null) {
                $caseId = (string) Str::ulid();
                $caseRef = 'CASE/PKM/'.substr(md5($parentNorm), 0, 10);
                DB::table('core.development_cases')->insertOrIgnore([
                    'id' => $caseId,
                    'reference' => $caseRef,
                    'title' => Str::limit((string) $parent->title, 250, '…'),
                    'description' => 'Kes pembangunan bersepadu merentasi PKM induk dan Penamaan Taman & Jalan (PTJ).',
                    'overall_status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $caseId = (string) DB::table('core.development_cases')->where('reference', $caseRef)->value('id');
                DB::table('core.applications')->where('id', $parent->id)->update([
                    'development_case_id' => $caseId,
                    'updated_at' => $now,
                ]);
                $parent->development_case_id = $caseId;
                $linked++;
            }

            DB::table('core.applications')->where('id', $child->id)->update([
                'development_case_id' => $caseId,
                'updated_at' => $now,
            ]);
            $linked++;
        }

        return $linked;
    }

    private function syncReferenceSequences(mixed $now): void
    {
        $maxRows = DB::select("
            SELECT application_type_id,
                   submission_year AS year,
                   MAX((regexp_match(application_reference, '/([0-9]{1,7})$'))[1]::integer) AS max_num
            FROM core.applications
            WHERE application_reference ~ '/[0-9]{1,7}$'
            GROUP BY application_type_id, submission_year
        ");

        foreach ($maxRows as $r) {
            if ($r->max_num === null || $r->year === null) {
                continue;
            }
            DB::statement(
                'INSERT INTO core.reference_sequences (application_type_id, year, last_number, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?)
                 ON CONFLICT (application_type_id, year)
                 DO UPDATE SET last_number = GREATEST(core.reference_sequences.last_number, EXCLUDED.last_number),
                               updated_at = EXCLUDED.updated_at',
                [$r->application_type_id, (int) $r->year, (int) $r->max_num, $now, $now],
            );
        }
    }

    private function ensureDocumentType(string $code, string $name, string $exts, int $maxKb, mixed $now): int
    {
        $id = DB::table('core.document_types')->where('code', $code)->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table('core.document_types')->insertGetId([
            'code' => $code,
            'name' => $name,
            'allowed_extensions' => $exts,
            'max_file_size_kb' => $maxKb,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeBgnRecord(?array $existing, array $incoming): array
    {
        if ($existing === null) {
            return $incoming;
        }
        $merged = $existing;
        foreach ($incoming as $k => $v) {
            if ($v !== null && $v !== '' && $v !== [] && ($merged[$k] ?? null) === null) {
                $merged[$k] = $v;
            }
        }
        // Prefer working paper SKP8 block table over minute summary if incoming has blocks
        if (! empty($incoming['blocks']) && empty($existing['blocks'])) {
            $merged['blocks'] = $incoming['blocks'];
            $merged['gross_floor_area_sqm'] = $incoming['gross_floor_area_sqm'] ?? $merged['gross_floor_area_sqm'];
            $merged['number_of_units'] = $incoming['number_of_units'] ?? $merged['number_of_units'];
            $merged['number_of_storeys'] = $incoming['number_of_storeys'] ?? $merged['number_of_storeys'];
        }

        return $merged;
    }

    private function normaliseFileRef(?string $raw): string
    {
        if ($raw === null || trim($raw) === '') {
            return '';
        }
        $s = strtoupper(trim($raw));
        $s = preg_replace('/^(?:BIL\.?\s*\([^)]+\)\s*DL?M\.?\s*|DL?M\.?\s*)/', '', $s) ?? $s;
        $s = str_replace('MPSP/', 'MBSP/', $s);
        $s = preg_replace('/\s+/', '', $s) ?? $s;

        return trim($s, '.:;,-|');
    }

    private function normalisePaperCode(?string $raw): string
    {
        if ($raw === null || trim($raw) === '') {
            return '';
        }
        $s = strtoupper(preg_replace('/\s+/', '', $raw) ?? '');
        // Canonicalize zero-padded numbers: OSC/BGN/076/2024(T) -> OSC/BGN/76/2024(T)
        $s = preg_replace_callback('#^(OSC/[A-Z]+/)0+(\d+)#', fn ($m) => $m[1].$m[2], $s) ?? $s;

        return $s;
    }

    /**
     * @return array{0: ApplicationStage, 1: ApplicationStatus}
     */
    private function resolveStageAndStatusFromDecision(?string $decisionCode): array
    {
        return match (strtoupper((string) $decisionCode)) {
            'LULUS', 'LULUS_BERSYARAT', 'PEMAKLUMAN_LULUS' => [ApplicationStage::ApprovalIssued, ApplicationStatus::Approved],
            'TOLAK' => [ApplicationStage::Decision, ApplicationStatus::Rejected],
            'TANGGUH' => [ApplicationStage::DocumentVerification, ApplicationStatus::ReturnedForAmendment],
            default => [ApplicationStage::DocumentVerification, ApplicationStatus::InReview],
        };
    }

    private function inferBangunanType(string $title): string
    {
        $up = mb_strtoupper($title);
        if (str_contains($up, 'TELEKOMUNIKASI') || str_contains($up, 'MENARA PEMANCAR') || str_contains($up, 'TELCO')) {
            return 'TEL';
        }
        if (str_contains($up, 'PERMIT SEMENTARA')) {
            return 'PBS';
        }
        if (str_contains($up, 'PERMIT KECIL')) {
            return 'PBK';
        }
        if (str_contains($up, 'TUKAR GUNA') || str_contains($up, 'PERTUKARAN KEGUNAAN')) {
            return 'PMT';
        }

        return 'PB';
    }

    private function inferBangunanCategoryLabel(string $type, string $title): string
    {
        $up = mb_strtoupper($title);

        return match ($type) {
            'TEL' => 'TELCO',
            'PBS' => 'PERMIT SEMENTARA',
            'PBK' => 'PERMIT KECIL BANGUNAN',
            'PMT' => 'CADANGAN TUKAR GUNA',
            default => str_contains($up, 'PINDAAN DAN TAMBAHAN') ? 'CADANGAN PINDAAN DAN TAMBAHAN' : 'CADANGAN',
        };
    }

    private function inferBuildingUseFromTitle(string $appType, string $title): ?string
    {
        if ($appType === 'TEL') {
            return 'Struktur Telekomunikasi';
        }
        $up = mb_strtoupper($title);
        $map = [
            'RUMAH TERES' => 'Rumah Teres',
            'RUMAH BERKEMBAR' => 'Rumah Berkembar',
            'RUMAH KEMBAR' => 'Rumah Berkembar',
            'RUMAH SESEBUAH' => 'Rumah Sesebuah / Banglo',
            'BANGLO' => 'Rumah Sesebuah / Banglo',
            'PANGSAPURI' => 'Pangsapuri',
            'KONDOMINIUM' => 'Kondominium',
            'ASRAMA PEKERJA' => 'Penginapan Pekerja',
            'PENGINAPAN PEKERJA' => 'Penginapan Pekerja',
            'KEDAI PEJABAT' => 'Kedai Pejabat',
            'RUMAH KEDAI' => 'Rumah Kedai',
            'KILANG' => 'Kilang Perindustrian',
            'GUDANG' => 'Gudang / Logistik',
            'STESEN MINYAK' => 'Stesen Minyak',
            'RESTORAN' => 'Restoran / Premis Makanan',
            'HOTEL' => 'Hotel',
            'PEJABAT' => 'Pejabat',
            'TASKA' => 'Taska / Tadika',
            'TADIKA' => 'Taska / Tadika',
            'SEKOLAH' => 'Institusi Pendidikan',
            'MASJID' => 'Masjid / Surau',
            'SURAU' => 'Masjid / Surau',
            'DEWAN' => 'Dewan',
            'PENCAWANG' => 'Pencawang Elektrik',
        ];
        $found = [];
        foreach ($map as $kw => $lbl) {
            if (str_contains($up, $kw) && ! in_array($lbl, $found, true)) {
                $found[] = $lbl;
            }
        }

        return $found !== [] ? implode(', ', array_slice($found, 0, 4)) : null;
    }

    private function inferStoreysFromTitle(string $title): ?int
    {
        if (preg_match_all('/\b(\d{1,2})\s*(?:1\/2|½)?\s*TINGKAT\b/iu', $title, $m)) {
            $vals = array_filter(array_map('intval', $m[1]), fn (int $v) => $v >= 1 && $v <= 100);
            if ($vals !== []) {
                return max($vals);
            }
        }
        if (preg_match('/\bSETINGKAT\b/iu', $title)) {
            return 1;
        }

        return null;
    }

    private function inferUnitsFromTitle(string $title): ?int
    {
        if (preg_match_all('/\b(\d{1,4})\s*UNIT\b/iu', $title, $m)) {
            $vals = array_filter(array_map('intval', $m[1]), fn (int $v) => $v >= 1 && $v <= 10000);
            if ($vals !== []) {
                return array_sum($vals);
            }
        }
        if (preg_match('/\bSEBUAH\s+(?:RUMAH|KILANG|BANGUNAN|GUDANG|DEWAN|MASJID|STESEN)\b/iu', $title)) {
            return 1;
        }

        return null;
    }

    private function inferProposedLandUse(string $title): string
    {
        $up = mb_strtoupper($title);
        if (str_contains($up, 'PERUMAHAN') || str_contains($up, 'RUMAH ') || str_contains($up, 'PANGSAPURI') || str_contains($up, 'KONDOMINIUM')) {
            return 'Pembangunan Kediaman / Skim Perumahan';
        }
        if (str_contains($up, 'KILANG') || str_contains($up, 'PERINDUSTRIAN') || str_contains($up, 'GUDANG')) {
            return 'Pembangunan Perindustrian';
        }
        if (str_contains($up, 'PERNIAGAAN') || str_contains($up, 'KEDAI') || str_contains($up, 'KOMERSIAL') || str_contains($up, 'STESEN MINYAK') || str_contains($up, 'HOTEL')) {
            return 'Pembangunan Perniagaan & Komersial';
        }
        if (str_contains($up, 'ASRAMA PEKERJA') || str_contains($up, 'PENGINAPAN PEKERJA')) {
            return 'Penginapan Pekerja Berpusat (CLQ)';
        }

        return 'Pembangunan Mengikut Pelan Susun Atur';
    }

    private function inferDistrictFromPaperCode(?string $paperCode): string
    {
        if ($paperCode !== null && preg_match('/\(([UTS])\)\s*$/i', trim($paperCode), $m)) {
            return match (strtoupper($m[1])) {
                'U' => 'Seberang Perai Utara',
                'T' => 'Seberang Perai Tengah',
                'S' => 'Seberang Perai Selatan',
                default => 'Tidak direkodkan',
            };
        }

        return 'Tidak direkodkan';
    }

    private function extractYearFromPaperOrDate(?string $paperCode, ?string $dateStr): int
    {
        if ($paperCode !== null && preg_match('#/(20\d{2})\b#', $paperCode, $m)) {
            return (int) $m[1];
        }
        if ($dateStr !== null && preg_match('/^(20\d{2})-/', $dateStr, $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    private function limitStr(mixed $val, int $max): ?string
    {
        if ($val === null) {
            return null;
        }
        $s = trim((string) $val);

        return $s === '' ? null : Str::limit($s, $max, '');
    }

    private function validDecimal(mixed $val, float $max): ?float
    {
        if ($val === null || ! is_numeric($val)) {
            return null;
        }
        $f = (float) $val;

        return ($f >= 0 && $f <= $max) ? round($f, 3) : null;
    }

    private function validInt(mixed $val, int $max = 1000000): ?int
    {
        if ($val === null || ! is_numeric($val)) {
            return null;
        }
        $i = (int) $val;

        return ($i >= 0 && $i <= $max) ? $i : null;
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
