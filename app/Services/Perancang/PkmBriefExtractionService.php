<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Enums\DocumentVerificationStatus;
use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class PkmBriefExtractionService
{
    public const DEFAULT_PYTHON_BIN = 'C:\\Python314\\python.exe';

    /**
     * Extract structured information from PKM OSC Brief files (.docx, .pdf, .doc)
     * into perancang.app_pkm_* and core.* tables.
     *
     * @return array{
     *     total_queued: int,
     *     extracted: int,
     *     from_docx: int,
     *     from_pdf: int,
     *     from_doc: int,
     *     unreadable_or_empty: int,
     *     no_file_on_disk: int,
     *     errors: int,
     *     components_saved: int,
     *     facilities_saved: int,
     *     technical_reviews_saved: int,
     *     neighbour_notices_saved: int,
     *     issues_saved: int,
     *     conditions_saved: int,
     *     parties_enriched: int
     * }
     */
    public function extractAll(
        ?string $webDir = null,
        ?string $pythonBin = null,
        int $workers = 6,
        bool $force = false,
        ?string $onlyApplication = null,
        ?int $onlyMjkpId = null,
        ?int $limit = null,
    ): array {
        $resolvedWebDir = rtrim($webDir ?? (string) config('filesystems.disks.mjkp_legacy.root'), '\\/');
        $docDir = $resolvedWebDir.DIRECTORY_SEPARATOR.'doc';
        [$filesByLower, $filesByStem] = $this->indexDocDirectory($docDir);

        $query = DB::table('core.applications as a')
            ->join('perancang.app_pkm_applications as p', 'p.application_id', '=', 'a.id')
            ->leftJoin('core.application_sites as asite', function ($join): void {
                $join->on('asite.application_id', '=', 'a.id')
                    ->where('asite.is_primary', '=', true);
            })
            ->leftJoin('core.sites as s', 's.id', '=', 'asite.site_id')
            ->where('a.application_type_id', 'PKM')
            ->when(! $force, fn ($q) => $q->whereNull('p.brief_extracted_at'))
            ->when($onlyApplication !== null && $onlyApplication !== '', function ($q) use ($onlyApplication): void {
                $q->where(function ($sub) use ($onlyApplication): void {
                    $sub->where('a.id', $onlyApplication)
                        ->orWhere('a.application_reference', $onlyApplication);
                });
            })
            ->when($onlyMjkpId !== null, fn ($q) => $q->where('p.legacy_mjkp_id', $onlyMjkpId))
            ->select([
                'a.id as application_id',
                'a.application_reference',
                'a.external_reference',
                'a.submission_date',
                'p.legacy_mjkp_id',
                'p.legacy_payload',
                'p.legacy_fail_m',
                'p.number_of_units',
                'p.number_of_storeys',
                'p.density',
                'p.plot_ratio',
                's.id as site_id',
                's.site_area',
                's.longitude',
                's.latitude',
                's.boundary_status',
            ])
            ->orderBy('p.legacy_mjkp_id')
            ->orderBy('a.id');

        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        $apps = $query->get();

        $stats = [
            'total_queued' => 0,
            'extracted' => 0,
            'from_docx' => 0,
            'from_pdf' => 0,
            'from_doc' => 0,
            'unreadable_or_empty' => 0,
            'no_file_on_disk' => 0,
            'errors' => 0,
            'components_saved' => 0,
            'facilities_saved' => 0,
            'technical_reviews_saved' => 0,
            'neighbour_notices_saved' => 0,
            'issues_saved' => 0,
            'conditions_saved' => 0,
            'parties_enriched' => 0,
        ];

        if ($apps->isEmpty()) {
            return $stats;
        }

        // Load linked pkm_mjkp_doc / pkm_form documents
        $docTypeIds = DB::table('core.document_types')
            ->whereIn('code', ['pkm_mjkp_doc', 'pkm_form'])
            ->pluck('id', 'code')
            ->all();

        $appMeta = [];
        $inFile = tempnam(sys_get_temp_dir(), 'pkm_brief_in_');
        $outFile = tempnam(sys_get_temp_dir(), 'pkm_brief_out_');
        if ($inFile === false || $outFile === false) {
            throw new RuntimeException('Gagal mencipta fail sementara untuk pengekstrakan brif PKM.');
        }

        try {
            $fh = fopen($inFile, 'wb');
            if ($fh === false) {
                throw new RuntimeException('Gagal membuka fail input sementara.');
            }

            foreach ($apps->chunk(500) as $chunk) {
                $chunkIds = $chunk->pluck('application_id')->all();
                $linkedDocs = DB::table('core.application_documents')
                    ->whereIn('application_id', $chunkIds)
                    ->whereIn('document_type_id', array_values($docTypeIds))
                    ->where('is_current', true)
                    ->get()
                    ->groupBy('application_id');

                foreach ($chunk as $row) {
                    $paths = $this->resolveBriefFilePaths(
                        $row,
                        $linkedDocs->get($row->application_id)?->first(),
                        $docDir,
                        $filesByLower,
                        $filesByStem,
                    );

                    if ($paths['docx_path'] === null && $paths['pdf_path'] === null && $paths['doc_path'] === null) {
                        $stats['no_file_on_disk']++;

                        continue;
                    }

                    fwrite($fh, json_encode([
                        'application_id' => (string) $row->application_id,
                        'docx_path' => $paths['docx_path'],
                        'pdf_path' => $paths['pdf_path'],
                        'doc_path' => $paths['doc_path'],
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");

                    $appMeta[(string) $row->application_id] = $row;
                    $stats['total_queued']++;
                }
            }
            fclose($fh);

            if ($stats['total_queued'] === 0) {
                return $stats;
            }

            $python = $this->resolvePythonBinary($pythonBin);
            $scriptPath = base_path('scripts'.DIRECTORY_SEPARATOR.'perancang'.DIRECTORY_SEPARATOR.'extract_pkm_briefs.py');
            if (! is_file($scriptPath)) {
                throw new RuntimeException("Skrip pengekstrakan brif PKM tidak ditemui: {$scriptPath}");
            }

            $process = new Process([$python, $scriptPath, $inFile, $outFile, (string) max(1, $workers)]);
            $process->setTimeout(1200);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new RuntimeException('Skrip pengekstrakan brif PKM gagal: '.trim($process->getErrorOutput() ?: $process->getOutput()));
            }

            $outHandle = fopen($outFile, 'rb');
            if ($outHandle === false) {
                throw new RuntimeException('Gagal membuka fail output pengekstrakan brif PKM.');
            }

            $batch = [];
            while (($line = fgets($outHandle)) !== false) {
                $decoded = json_decode(trim($line), true);
                if (! is_array($decoded) || ! isset($decoded['application_id'])) {
                    continue;
                }
                $batch[] = $decoded;
                if (count($batch) >= 150) {
                    $this->persistBatch($batch, $appMeta, $stats);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $this->persistBatch($batch, $appMeta, $stats);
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
     * @param  array<string, object>  $appMeta
     * @param  array<string, int>  $stats
     */
    private function persistBatch(array $batch, array $appMeta, array &$stats): void
    {
        DB::transaction(function () use ($batch, $appMeta, &$stats): void {
            $now = now();

            foreach ($batch as $item) {
                $appId = (string) $item['application_id'];
                $meta = $appMeta[$appId] ?? null;
                if ($meta === null) {
                    continue;
                }

                $status = (string) ($item['status'] ?? 'error');
                $sourceFile = isset($item['source_file']) ? Str::limit((string) $item['source_file'], 255, '') : null;
                $sourceFormat = isset($item['source_format']) ? Str::limit((string) $item['source_format'], 20, '') : null;
                $data = is_array($item['data'] ?? null) ? $item['data'] : null;

                if ($status !== 'extracted' || $data === null) {
                    if ($status === 'unreadable_or_empty') {
                        $stats['unreadable_or_empty']++;
                    } else {
                        $stats['errors']++;
                    }
                    DB::table('perancang.app_pkm_applications')
                        ->where('application_id', $appId)
                        ->update([
                            'brief_source_file' => $sourceFile,
                            'brief_source_format' => $sourceFormat,
                            'brief_extracted_at' => $now,
                            'brief_extraction_status' => $status,
                            'updated_at' => $now,
                        ]);

                    continue;
                }

                $stats['extracted']++;
                if ($sourceFormat === 'docx') {
                    $stats['from_docx']++;
                } elseif ($sourceFormat === 'pdf') {
                    $stats['from_pdf']++;
                } elseif ($sourceFormat === 'doc') {
                    $stats['from_doc']++;
                }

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
                    'brief_source_file' => $sourceFile,
                    'brief_source_format' => $sourceFormat,
                    'brief_extracted_at' => $now,
                    'brief_extraction_status' => 'extracted',
                    'brief_payload' => json_encode($data, JSON_UNESCAPED_UNICODE),
                    'updated_at' => $now,
                ];

                if ($meta->density === null && isset($data['density_numeric']) && $data['density_numeric'] !== null) {
                    $updatePkm['density'] = $this->validDecimal($data['density_numeric'], 99999999.99);
                }
                if ($meta->plot_ratio === null && isset($data['plot_ratio_numeric']) && $data['plot_ratio_numeric'] !== null) {
                    $updatePkm['plot_ratio'] = $this->validDecimal($data['plot_ratio_numeric'], 99999.999);
                }
                if ($meta->number_of_units === null && isset($data['total_units']) && (int) $data['total_units'] > 0) {
                    $updatePkm['number_of_units'] = $this->validInt($data['total_units']);
                }
                if ($meta->number_of_storeys === null && isset($data['max_storeys']) && (int) $data['max_storeys'] > 0 && (int) $data['max_storeys'] <= 200) {
                    $updatePkm['number_of_storeys'] = (int) $data['max_storeys'];
                }
                if (! empty($data['site_condition'])) {
                    $updatePkm['existing_land_use'] = Str::limit((string) $data['site_condition'], 255, '');
                }

                DB::table('perancang.app_pkm_applications')
                    ->where('application_id', $appId)
                    ->update($updatePkm);

                // Sync child tables
                $stats['components_saved'] += $this->syncComponents($appId, $data['components'] ?? [], $now);
                $stats['facilities_saved'] += $this->syncFacilities($appId, $data['facilities'] ?? [], $now);
                $stats['technical_reviews_saved'] += $this->syncTechnicalReviews($appId, $data['technical_reviews'] ?? [], $now);
                $stats['neighbour_notices_saved'] += $this->syncNeighbourNotices($appId, $data['neighbour_notices'] ?? [], $now);
                $stats['issues_saved'] += $this->syncIssues($appId, $data['issues'] ?? [], $now);
                $stats['conditions_saved'] += $this->syncConditions($appId, $data['conditions'] ?? [], $now);

                // Enrich core.applications, core.parties, core.sites, core.lots
                $this->enrichCoreApplication($appId, $meta, $data, $now);
                $stats['parties_enriched'] += $this->enrichCoreParties($appId, $data, $now);
                $this->enrichCoreSiteAndLots($appId, $meta, $data, $now);
            }
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function syncComponents(string $appId, array $rows, mixed $now): int
    {
        DB::table('perancang.app_pkm_components')->where('application_id', $appId)->delete();
        if ($rows === []) {
            return 0;
        }

        $inserts = [];
        foreach ($rows as $idx => $r) {
            $name = $this->limitStr($r['name'] ?? null, 255);
            if ($name === null) {
                continue;
            }
            $storeys = $this->validInt($r['number_of_storeys'] ?? null, 200);
            $inserts[] = [
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'phase' => $this->limitStr($r['phase'] ?? null, 80),
                'block_or_type' => $this->limitStr($r['block_or_type'] ?? null, 100),
                'name' => $name,
                'category' => $this->limitStr($r['category'] ?? null, 100),
                'number_of_units' => $this->validInt($r['number_of_units'] ?? null),
                'number_of_storeys' => $storeys,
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

        if ($inserts !== []) {
            DB::table('perancang.app_pkm_components')->insert($inserts);
        }

        return count($inserts);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function syncFacilities(string $appId, array $rows, mixed $now): int
    {
        DB::table('perancang.app_pkm_facilities')->where('application_id', $appId)->delete();
        if ($rows === []) {
            return 0;
        }

        $inserts = [];
        foreach ($rows as $idx => $r) {
            $name = $this->limitStr($r['name'] ?? null, 255);
            if ($name === null) {
                continue;
            }
            $inserts[] = [
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'phase' => $this->limitStr($r['phase'] ?? null, 80),
                'facility_type' => $this->limitStr($r['facility_type'] ?? 'lain_lain', 80) ?? 'lain_lain',
                'name' => $name,
                'units_required' => $this->validInt($r['units_required'] ?? null),
                'units_provided' => $this->validInt($r['units_provided'] ?? null),
                'units_surplus' => $this->validSignedInt($r['units_surplus'] ?? null),
                'area_text' => $this->limitStr($r['area_text'] ?? null, 160),
                'area_sqm' => $this->validDecimal($r['area_sqm'] ?? null, 99999999.99),
                'percentage' => $this->validDecimal($r['percentage'] ?? null, 999.99),
                'notes' => $r['notes'] ?? null,
                'sort_order' => (int) ($r['sort_order'] ?? ($idx + 1)),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($inserts !== []) {
            DB::table('perancang.app_pkm_facilities')->insert($inserts);
        }

        return count($inserts);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function syncTechnicalReviews(string $appId, array $rows, mixed $now): int
    {
        DB::table('perancang.app_pkm_technical_reviews')->where('application_id', $appId)->delete();
        if ($rows === []) {
            return 0;
        }

        $inserts = [];
        foreach ($rows as $idx => $r) {
            $agencyName = $this->limitStr($r['agency_name'] ?? null, 255);
            if ($agencyName === null) {
                continue;
            }
            $inserts[] = [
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

        if ($inserts !== []) {
            DB::table('perancang.app_pkm_technical_reviews')->insert($inserts);
        }

        return count($inserts);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function syncNeighbourNotices(string $appId, array $rows, mixed $now): int
    {
        DB::table('perancang.app_pkm_neighbour_notices')->where('application_id', $appId)->delete();
        if ($rows === []) {
            return 0;
        }

        $inserts = [];
        foreach ($rows as $idx => $r) {
            $lotNumber = $this->limitStr($r['lot_number'] ?? null, 120);
            if ($lotNumber === null) {
                continue;
            }
            $inserts[] = [
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'lot_number' => $lotNumber,
                'notice_date' => $r['notice_date'] ?? null,
                'has_objection' => (bool) ($r['has_objection'] ?? false),
                'objection_status_text' => $this->limitStr($r['objection_status_text'] ?? null, 120),
                'objector_name' => $this->limitStr($r['objector_name'] ?? null, 255),
                'objection_letter_date' => $r['objection_letter_date'] ?? null,
                'objection_reasons' => $r['objection_reasons'] ?? null,
                'sort_order' => (int) ($r['sort_order'] ?? ($idx + 1)),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($inserts !== []) {
            DB::table('perancang.app_pkm_neighbour_notices')->insert($inserts);
        }

        return count($inserts);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function syncIssues(string $appId, array $rows, mixed $now): int
    {
        DB::table('perancang.app_pkm_issues')->where('application_id', $appId)->delete();
        if ($rows === []) {
            return 0;
        }

        $inserts = [];
        foreach ($rows as $idx => $r) {
            $desc = isset($r['description']) ? trim((string) $r['description']) : '';
            if ($desc === '') {
                continue;
            }
            $inserts[] = [
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'issue_category' => $this->limitStr($r['issue_category'] ?? 'technical_agency', 60) ?? 'technical_agency',
                'subject_or_agency' => $this->limitStr($r['subject_or_agency'] ?? 'Isu Perancangan', 255) ?? 'Isu Perancangan',
                'description' => $desc,
                'charge_amount' => $this->validDecimal($r['charge_amount'] ?? null, 9999999999.99),
                'developer_response' => $r['developer_response'] ?? null,
                'department_remarks' => $r['department_remarks'] ?? null,
                'sort_order' => (int) ($r['sort_order'] ?? ($idx + 1)),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($inserts !== []) {
            DB::table('perancang.app_pkm_issues')->insert($inserts);
        }

        return count($inserts);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function syncConditions(string $appId, array $rows, mixed $now): int
    {
        DB::table('perancang.app_pkm_conditions')
            ->where('application_id', $appId)
            ->where('source', 'osc_brief')
            ->delete();

        if ($rows === []) {
            return 0;
        }

        $inserts = [];
        foreach ($rows as $idx => $r) {
            $text = isset($r['condition_text']) ? trim((string) $r['condition_text']) : '';
            if ($text === '') {
                continue;
            }
            $inserts[] = [
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'source' => 'osc_brief',
                'condition_number' => max(1, min(300, (int) ($r['condition_number'] ?? ($idx + 1)))),
                'condition_text' => $text,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($inserts !== []) {
            DB::table('perancang.app_pkm_conditions')->insert($inserts);
        }

        return count($inserts);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function enrichCoreApplication(string $appId, object $meta, array $data, mixed $now): void
    {
        $updates = [];
        $oscRef = $this->limitStr($data['osc_reference'] ?? null, 255);
        $fileRef = $this->limitStr($data['file_reference'] ?? null, 255);

        $currentExt = (string) ($meta->external_reference ?? '');
        if ($oscRef !== null && ($currentExt === '' || str_starts_with($currentExt, 'MJKP/'))) {
            $updates['external_reference'] = $oscRef;
        } elseif ($fileRef !== null && ($currentExt === '' || str_starts_with($currentExt, 'MJKP/'))) {
            $updates['external_reference'] = $fileRef;
        }

        $initialSub = $data['initial_submitted_at'] ?? null;
        $currentSub = (string) ($meta->submission_date ?? '');
        if (is_string($initialSub) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $initialSub) && str_ends_with($currentSub, '-01')) {
            $updates['submission_date'] = $initialSub;
            $updates['submission_year'] = (int) substr($initialSub, 0, 4);
        }

        if ($updates !== []) {
            $updates['updated_at'] = $now;
            DB::table('core.applications')->where('id', $appId)->update($updates);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function enrichCoreParties(string $appId, array $data, mixed $now): int
    {
        $partiesToSync = [];

        $applicantName = $this->limitStr($data['applicant_name'] ?? null, 255);
        if ($applicantName !== null) {
            $partiesToSync[] = [
                'role' => 'applicant',
                'is_primary' => true,
                'snapshot' => [
                    'party_type' => 'organisation',
                    'name' => $applicantName,
                    'registration_number' => $this->limitStr($data['developer_ssm_number'] ?? null, 100),
                    'email' => null,
                    'phone' => null,
                    'address' => $data['applicant_address'] ?? null,
                ],
            ];
        }

        $architectName = $this->limitStr($data['architect_name'] ?? null, 255);
        if ($architectName !== null) {
            $partiesToSync[] = [
                'role' => 'consultant',
                'is_primary' => $applicantName === null,
                'snapshot' => [
                    'party_type' => 'organisation',
                    'name' => $architectName,
                    'registration_number' => null,
                    'email' => null,
                    'phone' => null,
                    'address' => $data['architect_address'] ?? null,
                ],
            ];
        }

        $devName = $this->limitStr($data['developer_company_name'] ?? null, 255);
        if ($devName !== null) {
            $partiesToSync[] = [
                'role' => 'developer',
                'is_primary' => false,
                'snapshot' => [
                    'party_type' => 'organisation',
                    'name' => $devName,
                    'registration_number' => $this->limitStr($data['developer_ssm_number'] ?? null, 100),
                    'email' => null,
                    'phone' => null,
                    'address' => $data['developer_operating_address'] ?? ($data['developer_registered_address'] ?? null),
                ],
            ];
        }

        $owners = is_array($data['land_owners_list'] ?? null) ? $data['land_owners_list'] : [];
        foreach (array_slice($owners, 0, 10) as $ownerRaw) {
            $ownerName = $this->limitStr($ownerRaw, 255);
            if ($ownerName === null) {
                continue;
            }
            $partiesToSync[] = [
                'role' => 'owner',
                'is_primary' => false,
                'snapshot' => [
                    'party_type' => (str_contains(strtoupper($ownerName), 'SDN') || str_contains(strtoupper($ownerName), 'BHD')) ? 'organisation' : 'individual',
                    'name' => $ownerName,
                    'registration_number' => null,
                    'email' => null,
                    'phone' => null,
                    'address' => null,
                ],
            ];
        }

        if ($partiesToSync === []) {
            return 0;
        }

        $rolesBeingUpdated = array_values(array_unique(array_column($partiesToSync, 'role')));
        DB::table('core.application_parties')
            ->where('application_id', $appId)
            ->whereIn('role', $rolesBeingUpdated)
            ->delete();

        foreach ($partiesToSync as $p) {
            $partyId = (string) Str::ulid();
            $snap = $p['snapshot'];
            DB::table('core.parties')->insert([
                'id' => $partyId,
                'party_type' => $snap['party_type'],
                'name' => $snap['name'],
                'registration_number' => $snap['registration_number'],
                'email' => $snap['email'],
                'phone' => $snap['phone'],
                'address' => $snap['address'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('core.application_parties')->insert([
                'application_id' => $appId,
                'party_id' => $partyId,
                'role' => $p['role'],
                'is_primary' => $p['is_primary'],
                'submitted_snapshot' => json_encode($snap, JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return count($partiesToSync);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function enrichCoreSiteAndLots(string $appId, object $meta, array $data, mixed $now): void
    {
        $siteId = $meta->site_id ?? null;
        if ($siteId === null) {
            return;
        }

        $areaSqm = $this->validDecimal($data['declared_land_area_sqm'] ?? null, 999999999.99);
        if ($meta->site_area === null && $areaSqm !== null && $areaSqm > 0) {
            DB::table('core.sites')
                ->where('id', $siteId)
                ->update([
                    'site_area' => $areaSqm,
                    'site_area_unit' => 'm²',
                    'updated_at' => $now,
                ]);
        }

        // Only populate site point from brief DMS coordinates if site does NOT already have valid coordinates or officer/auto-verified boundary
        $lat = isset($data['latitude']) ? (float) $data['latitude'] : null;
        $lon = isset($data['longitude']) ? (float) $data['longitude'] : null;
        $hasExistingCoords = $meta->longitude !== null && $meta->latitude !== null && (float) $meta->longitude > 99.0;
        $isVerifiedBoundary = in_array($meta->boundary_status, [Site::BOUNDARY_STATUS_AUTO_VERIFIED, Site::BOUNDARY_STATUS_OFFICER_VERIFIED], true);

        if (! $hasExistingCoords && ! $isVerifiedBoundary && $lat !== null && $lon !== null && $lat >= 4.5 && $lat <= 6.5 && $lon >= 99.5 && $lon <= 101.5) {
            DB::statement(
                'UPDATE core.sites
                 SET location = ST_SetSRID(ST_MakePoint(?, ?), 4326),
                     longitude = ?,
                     latitude = ?,
                     updated_at = ?
                 WHERE id = ?',
                [$lon, $lat, $lon, $lat, $now, $siteId],
            );
        }

        $lotAreas = is_array($data['lot_areas'] ?? null) ? $data['lot_areas'] : [];
        foreach ($lotAreas as $la) {
            $lotNum = isset($la['lot_number']) ? trim((string) $la['lot_number']) : '';
            $lotSqm = $this->validDecimal($la['area_sqm'] ?? null, 999999999.99);
            if ($lotNum === '' || $lotSqm === null) {
                continue;
            }
            DB::table('core.lots')
                ->join('core.application_lots', 'core.application_lots.lot_id', '=', 'core.lots.id')
                ->where('core.application_lots.application_id', $appId)
                ->where('core.lots.lot_number', $lotNum)
                ->whereNull('core.lots.land_area')
                ->update([
                    'core.lots.land_area' => $lotSqm,
                    'core.lots.land_area_unit' => 'm²',
                    'core.lots.updated_at' => $now,
                ]);
        }
    }

    /**
     * @param  array<string, string>  $filesByLower
     * @param  array<string, array<string, string>>  $filesByStem
     * @return array{docx_path: ?string, pdf_path: ?string, doc_path: ?string}
     */
    private function resolveBriefFilePaths(
        object $row,
        ?object $linkedDoc,
        string $docDir,
        array $filesByLower,
        array $filesByStem,
    ): array {
        $candidates = [];
        if ($linkedDoc !== null && ! empty($linkedDoc->original_name)) {
            $candidates[] = (string) $linkedDoc->original_name;
        }

        $payload = is_string($row->legacy_payload ?? null)
            ? (json_decode($row->legacy_payload, true) ?: [])
            : [];

        if (! empty($payload['doc'])) {
            $candidates[] = (string) $payload['doc'];
        }
        if (! empty($payload['fail_m'])) {
            $candidates[] = (string) $payload['fail_m'];
        }
        if (! empty($row->legacy_fail_m)) {
            $candidates[] = (string) $row->legacy_fail_m;
        }

        $docxPath = null;
        $pdfPath = null;
        $docPath = null;

        foreach ($candidates as $cand) {
            $base = basename(str_replace('\\', '/', trim($cand)));
            if ($base === '' || $base === '-') {
                continue;
            }
            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            $stem = strtolower($ext !== '' ? pathinfo($base, PATHINFO_FILENAME) : $base);

            $stemMap = $filesByStem[$stem] ?? [];
            if ($docxPath === null && isset($stemMap['docx'])) {
                $docxPath = $docDir.DIRECTORY_SEPARATOR.$stemMap['docx'];
            }
            if ($pdfPath === null && isset($stemMap['pdf'])) {
                $pdfPath = $docDir.DIRECTORY_SEPARATOR.$stemMap['pdf'];
            }
            if ($docPath === null && isset($stemMap['doc'])) {
                $docPath = $docDir.DIRECTORY_SEPARATOR.$stemMap['doc'];
            }

            $exact = $filesByLower[strtolower($base)] ?? null;
            if ($exact !== null) {
                $exactExt = strtolower(pathinfo($exact, PATHINFO_EXTENSION));
                if ($exactExt === 'docx' && $docxPath === null) {
                    $docxPath = $docDir.DIRECTORY_SEPARATOR.$exact;
                } elseif ($exactExt === 'pdf' && $pdfPath === null) {
                    $pdfPath = $docDir.DIRECTORY_SEPARATOR.$exact;
                } elseif ($exactExt === 'doc' && $docPath === null) {
                    $docPath = $docDir.DIRECTORY_SEPARATOR.$exact;
                }
            }
        }

        return [
            'docx_path' => $docxPath,
            'pdf_path' => $pdfPath,
            'doc_path' => $docPath,
        ];
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, array<string, string>>}
     */
    private function indexDocDirectory(string $docDir): array
    {
        if (! is_dir($docDir) || ! is_readable($docDir)) {
            return [[], []];
        }

        $entries = @scandir($docDir);
        if ($entries === false) {
            return [[], []];
        }

        $byLower = [];
        $byStem = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $lower = strtolower($entry);
            $byLower[$lower] = $entry;
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            $stem = strtolower(pathinfo($entry, PATHINFO_FILENAME));
            if ($stem !== '' && in_array($ext, ['docx', 'pdf', 'doc'], true)) {
                $byStem[$stem][$ext] = $entry;
            }
        }

        return [$byLower, $byStem];
    }

    private function resolvePythonBinary(?string $override): string
    {
        $candidates = array_filter([
            $override,
            self::DEFAULT_PYTHON_BIN,
            'C:\\Program Files\\ArcGIS\\Pro\\bin\\Python\\envs\\arcgispro-py3\\python.exe',
            'python',
        ]);

        foreach ($candidates as $bin) {
            if ($bin === 'python' || is_file($bin)) {
                return $bin;
            }
        }

        return 'python';
    }

    private function limitStr(mixed $val, int $max): ?string
    {
        if ($val === null) {
            return null;
        }
        $trimmed = trim((string) $val);
        if ($trimmed === '') {
            return null;
        }

        return Str::limit($trimmed, $max, '');
    }

    private function validDecimal(mixed $val, float $max): ?float
    {
        if ($val === null || ! is_numeric($val)) {
            return null;
        }
        $f = (float) $val;
        if (! is_finite($f) || $f < 0.0 || $f > $max) {
            return null;
        }

        return round($f, 2);
    }

    private function validInt(mixed $val, int $max = 1000000): ?int
    {
        if ($val === null || ! is_numeric($val)) {
            return null;
        }
        $i = (int) $val;
        if ($i < 0 || $i > $max) {
            return null;
        }

        return $i;
    }

    private function validSignedInt(mixed $val, int $max = 1000000): ?int
    {
        if ($val === null || ! is_numeric($val)) {
            return null;
        }
        $i = (int) $val;
        if (abs($i) > $max) {
            return null;
        }

        return $i;
    }
}
