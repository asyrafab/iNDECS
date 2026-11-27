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

final class OscPhase2JkpppLandskapService
{
    public const JKPPP_DOC_TYPE_CODE = 'jkppp_landscape_paper';

    /**
     * Import and enrich Jabatan Landskap (PL) applications from JKPPP tree-felling,
     * landscape beautification, and open-space papers & minutes idempotently.
     *
     * @return array<string, int>
     */
    public function importAndEnrich(?string $jkpppDir = null): array
    {
        $dir = rtrim($jkpppDir ?? base_path('output/jkppp-landskap'), '\\/');
        $casesPath = $dir.DIRECTORY_SEPARATOR.'phase2_landskap_cases.jsonl';

        if (! is_file($casesPath)) {
            throw new RuntimeException("Fail kes JKPPP Landskap tidak ditemui: {$casesPath}");
        }

        $now = now();
        $docTypeId = $this->ensureDocumentType($now);
        $this->syncPlReferenceSequences($now);

        $cases = $this->readJsonl($casesPath);

        // Index all existing JLAND / PL applications to enrich matches and prevent duplicates
        $existingApps = DB::table('core.applications as a')
            ->join('landskap.app_pl_applications as pl', 'pl.application_id', '=', 'a.id')
            ->where('a.responsible_department_id', 'JLAND')
            ->where('a.application_type_id', 'PL')
            ->select([
                'a.id',
                'a.external_reference',
                'a.title',
                'a.submission_year',
                'pl.landscape_category',
                'pl.open_space_area',
                'pl.existing_trees',
                'pl.retained_trees',
                'pl.proposed_trees',
                'pl.proposed_species',
                'pl.recreation_facilities',
                'pl.replacement_conditions',
            ])
            ->get();

        $byRef = [];
        $byYearAndTitle = [];
        $metaById = [];

        foreach ($existingApps as $app) {
            $metaById[$app->id] = $app;
            $rNorm = $this->normaliseRef($app->external_reference);
            if ($rNorm !== '') {
                $byRef[$rNorm] = $app->id;
            }
            $tKey = $app->submission_year.'|'.$this->normaliseTitle($app->title);
            $byYearAndTitle[$tKey] = $app->id;
        }

        $stats = [
            'cases_processed' => count($cases),
            'existing_pl_enriched' => 0,
            'new_pl_registered' => 0,
            'tree_felling_cases' => 0,
            'beautification_and_park_cases' => 0,
            'records_with_tree_counts' => 0,
            'records_with_species' => 0,
            'documents_attached' => 0,
        ];

        foreach (array_chunk($cases, 100) as $chunk) {
            DB::transaction(function () use ($chunk, &$byRef, &$byYearAndTitle, &$metaById, $docTypeId, $now, &$stats): void {
                foreach ($chunk as $c) {
                    $title = trim((string) ($c['title'] ?? ''));
                    if (mb_strlen($title) < 15) {
                        continue;
                    }

                    $subDateStr = $c['submitted_at'] ?? $c['meeting_date'] ?? '2024-01-01';
                    try {
                        $subDate = CarbonImmutable::parse($subDateStr);
                    } catch (\Throwable) {
                        $subDate = CarbonImmutable::parse('2024-01-01');
                    }

                    $extRef = $c['file_reference'] ?? $c['paper_code'] ?? sprintf('JKPPP/%d/%d', $subDate->year, (int) ($c['source_id'] ?? 0));
                    $rNorm = $this->normaliseRef($extRef);
                    $tKey = $subDate->year.'|'.$this->normaliseTitle($title);

                    $matchedId = ($rNorm !== '' && isset($byRef[$rNorm]))
                        ? $byRef[$rNorm]
                        : ($byYearAndTitle[$tKey] ?? null);

                    if ($matchedId !== null) {
                        $meta = $metaById[$matchedId] ?? null;
                        if ($meta !== null) {
                            $upd = [];
                            if ($meta->existing_trees === null && isset($c['existing_trees'])) {
                                $upd['existing_trees'] = (int) $c['existing_trees'];
                            }
                            if ($meta->retained_trees === null && isset($c['retained_trees'])) {
                                $upd['retained_trees'] = (int) $c['retained_trees'];
                            }
                            if ($meta->proposed_trees === null && isset($c['proposed_trees'])) {
                                $upd['proposed_trees'] = (int) $c['proposed_trees'];
                            }
                            if (empty($meta->proposed_species) && ! empty($c['proposed_species'])) {
                                $upd['proposed_species'] = Str::limit((string) $c['proposed_species'], 255, '');
                            }
                            if ($meta->open_space_area === null && isset($c['open_space_area']) && (float) $c['open_space_area'] > 0) {
                                $upd['open_space_area'] = round((float) $c['open_space_area'], 4);
                            }
                            if (empty($meta->recreation_facilities) && ! empty($c['recreation_facilities'])) {
                                $upd['recreation_facilities'] = (string) $c['recreation_facilities'];
                            }
                            if (empty($meta->replacement_conditions) && ! empty($c['replacement_conditions'])) {
                                $upd['replacement_conditions'] = (string) $c['replacement_conditions'];
                            }
                            if ($upd !== []) {
                                $upd['updated_at'] = $now;
                                DB::table('landskap.app_pl_applications')->where('application_id', $matchedId)->update($upd);
                                $stats['existing_pl_enriched']++;
                            }
                        }
                        if (! empty($c['local_attachment_path'])) {
                            if ($this->attachJkpppDocument((string) $matchedId, $docTypeId, $c, $now)) {
                                $stats['documents_attached']++;
                            }
                        }

                        continue;
                    }

                    // Register new standalone JKPPP Landscape (PL) application
                    $appId = (string) Str::ulid();
                    $appRef = app(ApplicationReferenceGenerator::class)->next('PL', $subDate);
                    [$stage, $status] = $this->resolveStageAndStatus($c['decision_code'] ?? null);
                    $cat = (string) ($c['landscape_category'] ?? 'Pembangunan Landskap & Kawasan Lapang (JKPPP)');

                    $descParts = ['Rekod Mesyuarat JKPPP MBSP'];
                    if (! empty($c['meeting_number'])) {
                        $descParts[] = 'Bil. '.$c['meeting_number'];
                    }
                    if (! empty($c['paper_code'])) {
                        $descParts[] = (string) $c['paper_code'];
                    }
                    if (! empty($c['file_reference'])) {
                        $descParts[] = 'Ruj. Fail: '.$c['file_reference'];
                    }

                    // Note: core.initialise_department_extension() trigger automatically creates the row in landskap.app_pl_applications!
                    DB::table('core.applications')->insert([
                        'id' => $appId,
                        'application_type_id' => 'PL',
                        'application_reference' => $appRef,
                        'external_reference' => Str::limit((string) $extRef, 255, ''),
                        'title' => Str::limit($title, 500, ''),
                        'description' => implode(' · ', $descParts),
                        'submission_date' => $subDate->toDateString(),
                        'submission_year' => $subDate->year,
                        'responsible_department_id' => 'JLAND',
                        'workflow_template_id' => null,
                        'current_stage' => $stage->value,
                        'current_status' => $status->value,
                        'priority' => 'normal',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $existingTrees = isset($c['existing_trees']) ? max(0, min(100000, (int) $c['existing_trees'])) : null;
                    $retainedTrees = isset($c['retained_trees']) ? max(0, min(100000, (int) $c['retained_trees'])) : null;
                    $proposedTrees = isset($c['proposed_trees']) ? max(0, min(100000, (int) $c['proposed_trees'])) : null;
                    $species = ! empty($c['proposed_species']) ? Str::limit((string) $c['proposed_species'], 255, '') : null;
                    $openSpace = isset($c['open_space_area']) && (float) $c['open_space_area'] > 0 ? round((float) $c['open_space_area'], 4) : null;

                    $bufferPlanting = $cat === 'Kebenaran Menebang Pokok Teduhan'
                        ? 'Pengurusan & penggantian pokok teduhan seliaan Majlis mengikut garis panduan Jabatan Landskap MBSP.'
                        : 'Penyediaan tanaman teduhan dan pengindahan landskap mengikut spesifikasi Jabatan Landskap MBSP.';

                    DB::table('landskap.app_pl_applications')
                        ->where('application_id', $appId)
                        ->update([
                            'landscape_category' => Str::limit($cat, 120, ''),
                            'open_space_area' => $openSpace,
                            'existing_trees' => $existingTrees,
                            'retained_trees' => $retainedTrees,
                            'proposed_trees' => $proposedTrees,
                            'proposed_species' => $species,
                            'buffer_planting' => $bufferPlanting,
                            'recreation_facilities' => $c['recreation_facilities'] ?? null,
                            'replacement_conditions' => $c['replacement_conditions'] ?? null,
                            'updated_at' => $now,
                        ]);

                    $this->insertSiteAndLots(
                        $appId,
                        (string) ($c['address'] ?? $title),
                        $c['district'] ?? 'Tidak direkodkan',
                        $c['mukim'] ?? 'Tidak direkodkan',
                        is_array($c['lots'] ?? null) ? $c['lots'] : [],
                        isset($c['latitude']) ? (float) $c['latitude'] : null,
                        isset($c['longitude']) ? (float) $c['longitude'] : null,
                        $now,
                    );

                    $applicantName = ! empty($c['applicant_name'])
                        ? (string) $c['applicant_name']
                        : 'Jabatan Landskap / Permohonan Awam MBSP';
                    $this->insertParty($appId, 'applicant', $applicantName, $now);

                    DB::table('core.stage_histories')->insert([
                        'application_id' => $appId,
                        'new_stage' => $stage->value,
                        'new_status' => $status->value,
                        'action' => 'jkppp_landskap_imported',
                        'actor_id' => null,
                        'remarks' => sprintf(
                            'Didaftarkan daripada rekod Mesyuarat JKPPP%s (Status: %s).',
                            ! empty($c['meeting_number']) ? ' Bil. '.$c['meeting_number'] : '',
                            $c['decision_code'] ?? 'DALAM_SEMAKAN',
                        ),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    DB::table('core.audit_logs')->insert([
                        'auditable_type' => Application::class,
                        'auditable_id' => $appId,
                        'event' => 'jkppp_landskap_imported',
                        'actor_id' => null,
                        'after_values' => json_encode([
                            'source' => $c['source_kind'] ?? 'jkppp',
                            'phase' => $c['phase'] ?? null,
                            'external_reference' => $extRef,
                            'application_reference' => $appRef,
                            'landscape_category' => $cat,
                        ], JSON_UNESCAPED_UNICODE),
                        'created_at' => $now,
                    ]);

                    if (! empty($c['local_attachment_path'])) {
                        if ($this->attachJkpppDocument($appId, $docTypeId, $c, $now)) {
                            $stats['documents_attached']++;
                        }
                    }

                    if ($rNorm !== '') {
                        $byRef[$rNorm] = $appId;
                    }
                    $byYearAndTitle[$tKey] = $appId;

                    $stats['new_pl_registered']++;
                    if ($cat === 'Kebenaran Menebang Pokok Teduhan') {
                        $stats['tree_felling_cases']++;
                    } else {
                        $stats['beautification_and_park_cases']++;
                    }
                    if ($existingTrees !== null) {
                        $stats['records_with_tree_counts']++;
                    }
                    if ($species !== null) {
                        $stats['records_with_species']++;
                    }
                }
            });
        }

        return $stats;
    }

    /**
     * @param  list<string>  $lots
     */
    private function insertSiteAndLots(
        string $appId,
        string $address,
        string $district,
        string $mukim,
        array $lots,
        ?float $lat,
        ?float $lon,
        mixed $now,
    ): void {
        $siteId = (string) Str::ulid();
        $hasValidPoint = $lat !== null && $lon !== null && $lat >= 5.05 && $lat <= 5.65 && $lon >= 100.30 && $lon <= 100.60;

        DB::table('core.sites')->insert([
            'id' => $siteId,
            'development_address' => Str::limit(trim($address), 500, ''),
            'district' => $district ?: 'Tidak direkodkan',
            'mukim' => $mukim ?: 'Tidak direkodkan',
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

        foreach (array_slice($lots, 0, 15) as $lotTok) {
            $clean = trim((string) $lotTok);
            if ($clean === '') {
                continue;
            }
            $lotId = (string) Str::ulid();
            DB::table('core.lots')->insert([
                'id' => $lotId,
                'lot_number' => Str::limit($clean, 100, ''),
                'lot_type' => str_starts_with(strtoupper($clean), 'PT') ? 'PT' : 'Lot',
                'district' => $district ?: 'Tidak direkodkan',
                'mukim' => $mukim ?: 'Tidak direkodkan',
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
    }

    private function insertParty(string $appId, string $role, string $name, mixed $now): void
    {
        $clean = trim($name);
        if ($clean === '') {
            return;
        }
        $partyId = (string) Str::ulid();
        $partyType = preg_match('/\b(?:JABATAN|MAJLIS|SDN\.?\s*BHD|BERHAD|TETUAN|SEKOLAH|PERSATUAN|JKKK|MPKK)\b/iu', $clean)
            ? 'organisation'
            : 'individual';
        $snapshot = [
            'party_type' => $partyType,
            'name' => Str::limit($clean, 255, ''),
            'registration_number' => null,
            'email' => null,
            'phone' => null,
            'address' => null,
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
            'is_primary' => true,
            'submitted_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $rec
     */
    private function attachJkpppDocument(string $appId, int $docTypeId, array $rec, mixed $now): bool
    {
        $rel = str_replace('\\', '/', (string) ($rec['local_attachment_path'] ?? ''));
        if ($rel === '' || ! str_starts_with($rel, 'output/jkppp-landskap/')) {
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

        $storagePath = 'jkppp://'.substr($rel, strlen('output/jkppp-landskap/'));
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
        $sha = ! empty($rec['sha256']) ? (string) $rec['sha256'] : hash_file('sha256', $abs);
        $codeLabel = preg_replace('/[^A-Za-z0-9_\-]+/', '_', (string) ($rec['paper_code'] ?? $rec['meeting_number'] ?? 'JKPPP')) ?: 'JKPPP';
        $displayName = sprintf('Rekod_JKPPP_Landskap_%s.%s', $codeLabel, $ext ?: 'pdf');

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
            'verification_remarks' => 'Kertas / Minit Mesyuarat JKPPP rasmi daripada arkib E-Surat MBSP.',
            'verified_by' => null,
            'verified_at' => $now,
            'is_current' => true,
            'supersedes_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return true;
    }

    /**
     * @return array{0: ApplicationStage, 1: ApplicationStatus}
     */
    private function resolveStageAndStatus(?string $decisionCode): array
    {
        return match (strtoupper((string) $decisionCode)) {
            'LULUS' => [ApplicationStage::ApprovalIssued, ApplicationStatus::Approved],
            'TOLAK' => [ApplicationStage::Decision, ApplicationStatus::Rejected],
            'TANGGUH' => [ApplicationStage::DocumentVerification, ApplicationStatus::ReturnedForAmendment],
            default => [ApplicationStage::DocumentVerification, ApplicationStatus::InReview],
        };
    }

    private function syncPlReferenceSequences(mixed $now): void
    {
        $maxRows = DB::select("
            SELECT submission_year AS year,
                   MAX((regexp_match(application_reference, '/([0-9]{1,7})$'))[1]::integer) AS max_num
            FROM core.applications
            WHERE application_type_id = 'PL' AND application_reference ~ '/[0-9]{1,7}$'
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
                ['PL', (int) $r->year, (int) $r->max_num, $now, $now],
            );
        }
    }

    private function ensureDocumentType(mixed $now): int
    {
        $id = DB::table('core.document_types')->where('code', self::JKPPP_DOC_TYPE_CODE)->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table('core.document_types')->insertGetId([
            'code' => self::JKPPP_DOC_TYPE_CODE,
            'name' => 'Kertas / Minit Mesyuarat JKPPP (Landskap)',
            'allowed_extensions' => 'pdf,docx,doc,odt',
            'max_file_size_kb' => 35840,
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
        $s = str_replace('MPSP/', 'MBSP/', $s);
        $s = preg_replace('/\s+/', '', $s) ?? $s;

        return trim($s, '.:;,-|');
    }

    private function normaliseTitle(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }
        $s = preg_replace('/[^A-Z0-9]+/', '', strtoupper($raw)) ?? '';

        return substr($s, 0, 100);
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
