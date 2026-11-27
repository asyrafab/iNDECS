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

final class OscPhase3BantahanService
{
    public const BANTAHAN_DOC_TYPE_CODE = 'pkm_bantahan_hearing';

    /**
     * Link and import Section 21(6) JK Mendengar Bantahan hearing records
     * into perancang.app_pkm_applications, app_pkm_neighbour_notices, and app_pkm_issues.
     *
     * @return array<string, int>
     */
    public function importAndLink(
        ?string $bantahanDir = null,
        bool $registerUnmatchedModern = true,
    ): array {
        $dir = rtrim($bantahanDir ?? base_path('output/bantahan-hearings'), '\\/');
        $hearingsPath = $dir.DIRECTORY_SEPARATOR.'phase3_hearings.jsonl';

        if (! is_file($hearingsPath)) {
            throw new RuntimeException("Fail ekstraksi JK Mendengar Bantahan tidak ditemui: {$hearingsPath}");
        }

        $now = now();
        $docTypeId = $this->ensureDocumentType($now);
        $this->syncPkmReferenceSequences($now);

        $hearings = $this->readJsonl($hearingsPath);

        [$byExactRef, $byBaseRef, $byLotKey, $siteByApp] = $this->buildPkmLookupIndexes();

        $stats = [
            'hearings_processed' => count($hearings),
            'matched_by_file_or_osc_ref' => 0,
            'matched_by_lot_mukim' => 0,
            'new_modern_pkm_registered' => 0,
            'unmatched_legacy_skipped' => 0,
            'pkm_headers_updated' => 0,
            'neighbour_notices_upserted' => 0,
            'hearing_issues_saved' => 0,
            'coordinates_enriched' => 0,
            'documents_attached' => 0,
        ];

        foreach (array_chunk($hearings, 100) as $chunk) {
            DB::transaction(function () use (
                $chunk,
                &$byExactRef,
                &$byBaseRef,
                $byLotKey,
                &$siteByApp,
                $docTypeId,
                $registerUnmatchedModern,
                $now,
                &$stats,
            ): void {
                foreach ($chunk as $h) {
                    $appId = null;

                    // Tier 1 & 2: Exact or base MBSP/70/... or MBSP/15/... match
                    foreach ([$h['pkm_file_ref'] ?? null, $h['osc_file_ref'] ?? null] as $rawRef) {
                        $norm = $this->normaliseRef($rawRef);
                        if ($norm !== '' && isset($byExactRef[$norm])) {
                            $appId = $byExactRef[$norm];
                            $stats['matched_by_file_or_osc_ref']++;
                            break;
                        }
                        $base = $this->baseFileRef($rawRef);
                        if ($base !== '' && isset($byBaseRef[$base])) {
                            $appId = $byBaseRef[$base];
                            $stats['matched_by_file_or_osc_ref']++;
                            break;
                        }
                    }

                    // Tier 3: Lot + Mukim + Year proximity (±2 years)
                    if ($appId === null) {
                        $year = $this->extractYear($h['hearing_date'] ?? null, $h['mb_paper_code'] ?? null);
                        $appId = $this->matchByLotAndMukim(
                            $h['district'] ?? null,
                            $h['mukim'] ?? null,
                            is_array($h['lots'] ?? null) ? $h['lots'] : [],
                            $year,
                            $byLotKey,
                        );
                        if ($appId !== null) {
                            $stats['matched_by_lot_mukim']++;
                        }
                    }

                    // Tier 4: Register genuinely active 2024-2026 PKM 2 applications not yet tabled at JKOSC
                    if ($appId === null) {
                        $isModern = ($h['phase'] ?? '') === '3A';
                        $hasPkmRef = ! empty($h['pkm_file_ref']) || ! empty($h['osc_file_ref']);
                        $title = trim((string) ($h['title'] ?? ''));

                        if ($registerUnmatchedModern && $isModern && $hasPkmRef && mb_strlen($title) >= 20) {
                            $appId = $this->registerModernHearingPkm($h, $now, $byExactRef, $byBaseRef, $siteByApp);
                            $stats['new_modern_pkm_registered']++;
                        } else {
                            $stats['unmatched_legacy_skipped']++;

                            continue;
                        }
                    }

                    // Persist Section 21(6) hearing metadata, neighbour notices, and hearing issue on $appId
                    $this->applyHearingToPkm($appId, $h, $siteByApp[$appId] ?? null, $docTypeId, $now, $stats);
                }
            });
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $h
     * @param  array<string, int>  $stats
     */
    private function applyHearingToPkm(
        string $appId,
        array $h,
        ?object $siteInfo,
        int $docTypeId,
        mixed $now,
        array &$stats,
    ): void {
        $meetingLabel = trim((string) ($h['hearing_meeting'] ?? 'JK Mendengar Bantahan'));
        if (! empty($h['mb_paper_code']) && ! str_contains($meetingLabel, (string) $h['mb_paper_code'])) {
            $meetingLabel .= ' ('.$h['mb_paper_code'].')';
        }

        $stanceLabel = match ((string) ($h['decision_stance'] ?? 'didengar')) {
            'bantahan_tidak_berkaitan' => 'Bantahan Tidak Berkaitan',
            'bantahan_berkaitan' => 'Bantahan Berkaitan / Diterima',
            'ditangguhkan' => 'Pendengaran Ditangguhkan',
            default => 'Didengar JK Bantahan',
        };

        $summary = ! empty($h['decision_summary'])
            ? (string) $h['decision_summary']
            : (! empty($h['objection_reasons'])
                ? 'Dibentangkan dalam '.$meetingLabel.': '.Str::limit((string) $h['objection_reasons'], 600, '…')
                : 'Dibentangkan dalam '.$meetingLabel.'.');

        $updHeader = [
            'sec21_notice_taken' => true,
            'objection_hearing_meeting' => Str::limit($meetingLabel, 120, ''),
            'objection_summary' => $summary,
            'updated_at' => $now,
        ];
        if (! empty($h['hearing_date'])) {
            $updHeader['objection_hearing_date'] = $h['hearing_date'];
        }

        DB::table('perancang.app_pkm_applications')
            ->where('application_id', $appId)
            ->update($updHeader);
        $stats['pkm_headers_updated']++;

        // Upsert neighbour notices without losing existing non-objector lots from PKM 4
        $existingNotices = DB::table('perancang.app_pkm_neighbour_notices')
            ->where('application_id', $appId)
            ->get()
            ->keyBy(fn ($row) => strtoupper(preg_replace('/\s+/', '', (string) $row->lot_number) ?? ''));

        $maxSort = (int) ($existingNotices->max('sort_order') ?? 0);
        $objectors = is_array($h['objectors'] ?? null) ? $h['objectors'] : [];

        // If the hearing had objection reasons/decision but no individual lot parsed, ensure at least 1 summary notice row exists so #ulasan-teknikal displays the hearing card
        if ($objectors === [] && (! empty($h['objection_reasons']) || ! empty($h['decision_summary'])) && $existingNotices->isEmpty()) {
            $objectors[] = [
                'lot_number' => 'Lot Berjiran (Sek. 21(6))',
                'objector_name' => null,
                'has_objection' => true,
                'objection_letter_date' => $h['hearing_date'] ?? null,
                'objection_reasons' => ! empty($h['objection_reasons']) ? Str::limit((string) $h['objection_reasons'], 500, '…') : null,
            ];
        }

        foreach ($objectors as $obj) {
            $lotNum = Str::limit(trim((string) ($obj['lot_number'] ?? '')), 120, '');
            if ($lotNum === '') {
                continue;
            }
            $normKey = strtoupper(preg_replace('/\s+/', '', $lotNum) ?? '');
            $objName = ! empty($obj['objector_name']) ? Str::limit(trim((string) $obj['objector_name']), 255, '') : null;
            $reasons = ! empty($obj['objection_reasons']) ? (string) $obj['objection_reasons'] : null;
            $letterDate = $obj['objection_letter_date'] ?? null;

            if ($existingNotices->has($normKey)) {
                $existing = $existingNotices->get($normKey);
                DB::table('perancang.app_pkm_neighbour_notices')
                    ->where('id', $existing->id)
                    ->update([
                        'has_objection' => true,
                        'objection_status_text' => Str::limit($stanceLabel, 120, ''),
                        'objector_name' => $objName ?? $existing->objector_name,
                        'objection_letter_date' => $letterDate ?? $existing->objection_letter_date,
                        'objection_reasons' => $reasons ?? $existing->objection_reasons,
                        'updated_at' => $now,
                    ]);
            } else {
                $maxSort++;
                $newId = (string) Str::ulid();
                DB::table('perancang.app_pkm_neighbour_notices')->insert([
                    'id' => $newId,
                    'application_id' => $appId,
                    'lot_number' => $lotNum,
                    'notice_date' => $letterDate ?? ($h['hearing_date'] ?? null),
                    'has_objection' => true,
                    'objection_status_text' => Str::limit($stanceLabel, 120, ''),
                    'objector_name' => $objName,
                    'objection_letter_date' => $letterDate,
                    'objection_reasons' => $reasons,
                    'sort_order' => $maxSort,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $existingNotices->put($normKey, (object) [
                    'id' => $newId,
                    'objector_name' => $objName,
                    'objection_letter_date' => $letterDate,
                    'objection_reasons' => $reasons,
                ]);
            }
            $stats['neighbour_notices_upserted']++;
        }

        // Idempotently replace Phase 3 objection_hearing issue row
        DB::table('perancang.app_pkm_issues')
            ->where('application_id', $appId)
            ->where('issue_category', 'objection_hearing')
            ->where('subject_or_agency', 'like', 'Sek. 21(6)%')
            ->delete();

        $issueDesc = ! empty($h['objection_reasons'])
            ? (string) $h['objection_reasons']
            : $summary;

        if (trim($issueDesc) !== '') {
            $nextIssueSort = (int) DB::table('perancang.app_pkm_issues')
                ->where('application_id', $appId)
                ->max('sort_order') + 1;

            DB::table('perancang.app_pkm_issues')->insert([
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'issue_category' => 'objection_hearing',
                'subject_or_agency' => Str::limit('Sek. 21(6) · '.$meetingLabel.' — '.$stanceLabel, 255, ''),
                'description' => Str::limit($issueDesc, 3500, '…'),
                'charge_amount' => null,
                'developer_response' => ! empty($h['developer_response']) ? Str::limit((string) $h['developer_response'], 3000, '…') : null,
                'department_remarks' => ! empty($h['decision_summary']) ? Str::limit((string) $h['decision_summary'], 2000, '…') : null,
                'sort_order' => $nextIssueSort,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $stats['hearing_issues_saved']++;
        }

        // Enrich site coordinates if missing
        if ($siteInfo !== null && $siteInfo->latitude === null && isset($h['latitude'], $h['longitude'])) {
            $lat = (float) $h['latitude'];
            $lon = (float) $h['longitude'];
            if ($lat >= 5.05 && $lat <= 5.65 && $lon >= 100.30 && $lon <= 100.60) {
                DB::statement(
                    'UPDATE core.sites SET latitude = ?, longitude = ?, location = ST_SetSRID(ST_MakePoint(?, ?), 4326), updated_at = ? WHERE id = ? AND latitude IS NULL',
                    [$lat, $lon, $lon, $lat, $now, $siteInfo->site_id],
                );
                $siteInfo->latitude = $lat;
                $stats['coordinates_enriched']++;
            }
        }

        if (! empty($h['local_attachment_path'])) {
            if ($this->attachBantahanDocument($appId, $docTypeId, $h, $now)) {
                $stats['documents_attached']++;
            }
        }
    }

    /**
     * Register an active 2024-2026 PKM application discovered at the Section 21(6) hearing stage
     * before JKOSC presentation.
     *
     * @param  array<string, mixed>  $h
     * @param  array<string, string>  $byExactRef
     * @param  array<string, string>  $byBaseRef
     * @param  array<string, object>  $siteByApp
     */
    private function registerModernHearingPkm(
        array $h,
        mixed $now,
        array &$byExactRef,
        array &$byBaseRef,
        array &$siteByApp,
    ): string {
        $subDateStr = $h['hearing_date'] ?? '2024-01-01';
        try {
            $subDate = CarbonImmutable::parse($subDateStr);
        } catch (\Throwable) {
            $subDate = CarbonImmutable::parse('2024-01-01');
        }

        $appId = (string) Str::ulid();
        $appRef = app(ApplicationReferenceGenerator::class)->next('PKM', $subDate);
        $extRef = $h['osc_file_ref'] ?? $h['pkm_file_ref'] ?? $h['mb_paper_code'];
        $title = Str::limit(trim((string) $h['title']), 500, '');

        DB::table('core.applications')->insert([
            'id' => $appId,
            'application_type_id' => 'PKM',
            'application_reference' => $appRef,
            'external_reference' => $extRef ? Str::limit((string) $extRef, 255, '') : null,
            'title' => $title,
            'description' => sprintf(
                'Didaftarkan daripada Brif / Minit JK Mendengar Bantahan Seksyen 21(6) (%s)%s.',
                $h['mb_paper_code'] ?? ($h['hearing_meeting'] ?? 'PKM 2'),
                ! empty($h['pkm_file_ref']) ? ' · No. Fail: '.$h['pkm_file_ref'] : '',
            ),
            'submission_date' => $subDate->toDateString(),
            'submission_year' => $subDate->year,
            'responsible_department_id' => 'JPBD',
            'workflow_template_id' => null,
            'current_stage' => ApplicationStage::PlanningAssessment->value,
            'current_status' => ApplicationStatus::InReview->value,
            'priority' => 'normal',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('perancang.app_pkm_applications')->insert([
            'application_id' => $appId,
            'permission_category' => 'Kebenaran Merancang (Peringkat Pendengaran Bantahan)',
            'permission_type' => 'Pembangunan Tanah / Bangunan',
            'existing_land_use' => 'Mengikut brif pendengaran bantahan (PKM 2)',
            'proposed_land_use' => 'Pembangunan Mengikut Pelan Susun Atur',
            'legacy_no_fail' => ! empty($h['pkm_file_ref']) ? Str::limit((string) $h['pkm_file_ref'], 120, '') : null,
            'osc_reference' => ! empty($h['osc_file_ref']) ? Str::limit((string) $h['osc_file_ref'], 160, '') : null,
            'brief_form_code' => 'PKM 2',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $siteId = (string) Str::ulid();
        $dist = $h['district'] ?? 'Tidak direkodkan';
        $mukim = $h['mukim'] ?? 'Tidak direkodkan';
        $lat = isset($h['latitude']) ? (float) $h['latitude'] : null;
        $lon = isset($h['longitude']) ? (float) $h['longitude'] : null;
        $hasPt = $lat !== null && $lon !== null && $lat >= 5.05 && $lat <= 5.65 && $lon >= 100.30 && $lon <= 100.60;

        DB::table('core.sites')->insert([
            'id' => $siteId,
            'development_address' => $title,
            'district' => $dist,
            'mukim' => $mukim,
            'state' => 'Pulau Pinang',
            'latitude' => $hasPt ? $lat : null,
            'longitude' => $hasPt ? $lon : null,
            'boundary_status' => 'missing',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($hasPt) {
            DB::statement('UPDATE core.sites SET location = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?', [$lon, $lat, $siteId]);
        }
        DB::table('core.application_sites')->insert([
            'application_id' => $appId,
            'site_id' => $siteId,
            'is_primary' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (array_slice(is_array($h['lots'] ?? null) ? $h['lots'] : [], 0, 20) as $lt) {
            $cleanLt = trim((string) $lt);
            if ($cleanLt === '') {
                continue;
            }
            $lotId = (string) Str::ulid();
            DB::table('core.lots')->insert([
                'id' => $lotId,
                'lot_number' => Str::limit($cleanLt, 100, ''),
                'lot_type' => str_starts_with(strtoupper($cleanLt), 'PT') ? 'PT' : 'Lot',
                'district' => $dist,
                'mukim' => $mukim,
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

        DB::table('core.stage_histories')->insert([
            'application_id' => $appId,
            'new_stage' => ApplicationStage::PlanningAssessment->value,
            'new_status' => ApplicationStatus::InReview->value,
            'action' => 'bantahan_hearing_imported',
            'actor_id' => null,
            'remarks' => 'Didaftarkan daripada rekod Jawatankuasa Mendengar Bantahan Seksyen 21(6) Akta 172.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('core.audit_logs')->insert([
            'auditable_type' => Application::class,
            'auditable_id' => $appId,
            'event' => 'bantahan_hearing_imported',
            'actor_id' => null,
            'after_values' => json_encode([
                'mb_paper_code' => $h['mb_paper_code'] ?? null,
                'pkm_file_ref' => $h['pkm_file_ref'] ?? null,
                'osc_file_ref' => $h['osc_file_ref'] ?? null,
                'application_reference' => $appRef,
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
        ]);

        foreach ([$h['pkm_file_ref'] ?? null, $h['osc_file_ref'] ?? null] as $r) {
            $n = $this->normaliseRef($r);
            if ($n !== '') {
                $byExactRef[$n] = $appId;
            }
            $b = $this->baseFileRef($r);
            if ($b !== '') {
                $byBaseRef[$b] = $appId;
            }
        }
        $siteByApp[$appId] = (object) ['site_id' => $siteId, 'latitude' => $hasPt ? $lat : null];

        return $appId;
    }

    /**
     * @return array{
     *     0: array<string, string>,
     *     1: array<string, string>,
     *     2: array<string, list<array{app_id: string, year: int}>>,
     *     3: array<string, object>
     * }
     */
    private function buildPkmLookupIndexes(): array
    {
        $byExactRef = [];
        $baseCandidates = [];
        $byLotKey = [];
        $siteByApp = [];

        $rows = DB::table('core.applications as a')
            ->join('perancang.app_pkm_applications as p', 'p.application_id', '=', 'a.id')
            ->leftJoin('core.application_sites as asite', function ($join): void {
                $join->on('asite.application_id', '=', 'a.id')->where('asite.is_primary', '=', true);
            })
            ->leftJoin('core.sites as s', 's.id', '=', 'asite.site_id')
            ->where('a.application_type_id', 'PKM')
            ->select([
                'a.id',
                'a.submission_year',
                'a.external_reference',
                'p.legacy_no_fail',
                'p.osc_reference',
                's.id as site_id',
                's.district',
                's.mukim',
                's.latitude',
            ])
            ->get();

        foreach ($rows as $r) {
            if ($r->site_id !== null) {
                $siteByApp[$r->id] = (object) ['site_id' => $r->site_id, 'latitude' => $r->latitude];
            }
            foreach ([$r->external_reference, $r->legacy_no_fail, $r->osc_reference] as $raw) {
                $norm = $this->normaliseRef($raw);
                if ($norm !== '') {
                    $byExactRef[$norm] = $r->id;
                }
                $base = $this->baseFileRef($raw);
                if ($base !== '') {
                    $baseCandidates[$base][$r->id] = true;
                }
            }
        }

        // Only use baseRef when it resolves unambiguously (or prefer latest)
        $byBaseRef = [];
        foreach ($baseCandidates as $base => $idSet) {
            if (count($idSet) === 1) {
                $byBaseRef[$base] = (string) array_key_first($idSet);
            }
        }

        // Build lot + mukim + district index forPKM applications
        $lotRows = DB::table('core.application_lots as al')
            ->join('core.lots as l', 'l.id', '=', 'al.lot_id')
            ->join('core.applications as a', 'a.id', '=', 'al.application_id')
            ->where('a.application_type_id', 'PKM')
            ->select('a.id as app_id', 'a.submission_year', 'l.district', 'l.mukim', 'l.lot_number')
            ->get();

        foreach ($lotRows as $lr) {
            $lk = $this->makeLotKey($lr->district, $lr->mukim, $lr->lot_number);
            if ($lk !== null) {
                $byLotKey[$lk][] = ['app_id' => (string) $lr->app_id, 'year' => (int) $lr->submission_year];
            }
        }

        return [$byExactRef, $byBaseRef, $byLotKey, $siteByApp];
    }

    /**
     * @param  list<string>  $lots
     * @param  array<string, list<array{app_id: string, year: int}>>  $byLotKey
     */
    private function matchByLotAndMukim(?string $district, ?string $mukim, array $lots, int $year, array $byLotKey): ?string
    {
        if ($year <= 0 || $lots === []) {
            return null;
        }
        foreach ($lots as $lt) {
            $lk = $this->makeLotKey($district, $mukim, $lt);
            if ($lk === null || ! isset($byLotKey[$lk])) {
                continue;
            }
            $cands = $byLotKey[$lk];
            usort($cands, fn ($a, $b) => abs($a['year'] - $year) <=> abs($b['year'] - $year));
            if (abs($cands[0]['year'] - $year) <= 2) {
                return $cands[0]['app_id'];
            }
        }

        return null;
    }

    private function makeLotKey(?string $district, ?string $mukim, string $lotRaw): ?string
    {
        if (blank($district) || $district === 'Tidak direkodkan') {
            return null;
        }
        if (preg_match('/\b(?:PT|PLOT)\b/iu', $lotRaw)) {
            return null;
        }
        if (! preg_match('/\b(\d{1,6})\b/', $lotRaw, $m)) {
            return null;
        }
        $lotNo = ltrim($m[1], '0') ?: '0';
        $mKey = 'ANY';
        if (! blank($mukim) && preg_match('/(Mukim|Seksyen)\s*(\d{1,2})/iu', (string) $mukim, $mm)) {
            $mKey = strtoupper($mm[1][0]).((int) $mm[2]);
        }

        return strtoupper(trim($district)).'|'.$mKey.'|'.$lotNo;
    }

    /**
     * @param  array<string, mixed>  $h
     */
    private function attachBantahanDocument(string $appId, int $docTypeId, array $h, mixed $now): bool
    {
        $rel = str_replace('\\', '/', (string) ($h['local_attachment_path'] ?? ''));
        if ($rel === '' || ! str_starts_with($rel, 'output/bantahan-hearings/')) {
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

        $storagePath = 'bantahan://'.substr($rel, strlen('output/bantahan-hearings/'));
        $exists = DB::table('core.application_documents')
            ->where('application_id', $appId)
            ->where('storage_path', $storagePath)
            ->exists();
        if ($exists) {
            return false;
        }

        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'doc' => 'application/msword',
            'odt' => 'application/vnd.oasis.opendocument.text',
            default => 'application/octet-stream',
        };
        $sha = ! empty($h['sha256']) ? (string) $h['sha256'] : hash_file('sha256', $abs);
        $label = preg_replace('/[^A-Za-z0-9_\-]+/', '_', (string) ($h['mb_paper_code'] ?? $h['hearing_number'] ?? 'Sek21_6')) ?: 'Sek21_6';
        $displayName = sprintf('Rekod_Pendengaran_Bantahan_%s.%s', $label, $ext ?: 'docx');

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
            'verification_remarks' => 'Brif PKM 2 / Minit Mesyuarat JK Mendengar Bantahan Seksyen 21(6) rasmi daripada E-Surat MBSP.',
            'verified_by' => null,
            'verified_at' => $now,
            'is_current' => true,
            'supersedes_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return true;
    }

    private function syncPkmReferenceSequences(mixed $now): void
    {
        $maxRows = DB::select("
            SELECT submission_year AS year,
                   MAX((regexp_match(application_reference, '/([0-9]{1,7})$'))[1]::integer) AS max_num
            FROM core.applications
            WHERE application_type_id = 'PKM' AND application_reference ~ '/[0-9]{1,7}$'
            GROUP BY submission_year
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
                ['PKM', (int) $r->year, (int) $r->max_num, $now, $now],
            );
        }
    }

    private function ensureDocumentType(mixed $now): int
    {
        $id = DB::table('core.document_types')->where('code', self::BANTAHAN_DOC_TYPE_CODE)->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table('core.document_types')->insertGetId([
            'code' => self::BANTAHAN_DOC_TYPE_CODE,
            'name' => 'Brif PKM 2 / Minit JK Mendengar Bantahan Sek. 21(6)',
            'allowed_extensions' => 'pdf,docx,doc,odt',
            'max_file_size_kb' => 25600,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function normaliseRef(?string $raw): string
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

    private function baseFileRef(?string $raw): string
    {
        $norm = $this->normaliseRef($raw);
        if ($norm === '') {
            return '';
        }
        if (preg_match('#^(MBSP/7[01]/[0-9]+-[0-9]+/[0-9]+)#', $norm, $m)) {
            return $m[1];
        }

        return '';
    }

    private function extractYear(?string $dateStr, ?string $mbCode): int
    {
        if ($dateStr !== null && preg_match('/^(\d{4})-/', $dateStr, $m)) {
            return (int) $m[1];
        }
        if ($mbCode !== null && preg_match('#/(\d{2,4})(?:\(|$)#', $mbCode, $m)) {
            $y = (int) $m[1];

            return $y < 100 ? ($y < 70 ? 2000 + $y : 1900 + $y) : $y;
        }

        return 0;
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
