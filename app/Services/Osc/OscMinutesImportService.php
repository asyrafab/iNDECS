<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Services\ApplicationReferenceGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\EngineeringRegistrationSeeder;
use Database\Seeders\LandskapWorkflowSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class OscMinutesImportService
{
    /** Formal departmental types created from JKOSC minutes (LJUP stays on its ADR-413 paid applicant journey). */
    public const FORMAL_APPLICATION_TYPES = ['PKT', 'PKP', 'PL'];

    public function __construct(private readonly ApplicationReferenceGenerator $references) {}

    /**
     * @return array<string, int>
     */
    public function import(string $oscMinutesDir): array
    {
        $baseDir = rtrim($oscMinutesDir, '\\/');
        $manifestPath = $baseDir.DIRECTORY_SEPARATOR.'manifest.jsonl';
        $meetingsPath = $baseDir.DIRECTORY_SEPARATOR.'meetings_parsed.jsonl';
        $decisionsPath = $baseDir.DIRECTORY_SEPARATOR.'decisions.jsonl';
        $candidatesPath = $baseDir.DIRECTORY_SEPARATOR.'kejuruteraan_landskap_candidates.jsonl';

        foreach ([$manifestPath, $meetingsPath, $decisionsPath, $candidatesPath] as $required) {
            if (! is_file($required)) {
                throw new RuntimeException("Fail ekstraksi JKOSC tidak ditemui: {$required}");
            }
        }

        if (! DB::selectOne('SELECT pg_try_advisory_lock(416425) AS acquired')->acquired) {
            throw new RuntimeException('Import Minit Mesyuarat JKOSC sedang berjalan.');
        }

        try {
            // Ensure PKT, PKP, and PL types/permissions/templates are active
            (new EngineeringRegistrationSeeder)->run();
            (new LandskapWorkflowSeeder)->run();

            $shaByLocalPath = [];
            foreach ($this->readJsonl($manifestPath) as $mRow) {
                if (! empty($mRow['local_path']) && ! empty($mRow['sha256'])) {
                    $shaByLocalPath[(string) $mRow['local_path']] = (string) $mRow['sha256'];
                }
            }

            $stats = [
                'meetings_imported' => 0,
                'formal_pkt_created' => 0,
                'formal_pkp_created' => 0,
                'formal_pl_created' => 0,
                'formal_existing_skipped' => 0,
                'ljup_archived_decisions_only' => 0,
                'decisions_imported' => 0,
                'decisions_linked_formal_kej_land' => 0,
                'decisions_crosswalked_pkm' => 0,
                'decisions_crosswalked_bangunan' => 0,
            ];

            // 1. Upsert canonical JKOSC meetings
            $meetingIdByKey = DB::table('core.osc_minute_meetings')
                ->pluck('id', 'canonical_meeting_key')
                ->all();

            $now = now();
            foreach (array_chunk($this->readJsonl($meetingsPath), 100) as $chunk) {
                DB::transaction(function () use ($chunk, &$meetingIdByKey, $shaByLocalPath, $now, &$stats): void {
                    foreach ($chunk as $m) {
                        $key = (string) $m['canonical_meeting_key'];
                        $id = $meetingIdByKey[$key] ?? (string) Str::ulid();
                        $localPath = isset($m['local_path']) ? (string) $m['local_path'] : null;

                        $payload = [
                            'meeting_number' => Str::limit((string) ($m['meeting_number'] ?? $key), 50, ''),
                            'meeting_year' => isset($m['year']) ? (int) $m['year'] : null,
                            'meeting_date' => $m['meeting_date'] ?: null,
                            'is_special' => (bool) ($m['is_special'] ?? false),
                            'venue' => isset($m['venue']) ? Str::limit((string) $m['venue'], 500, '') : null,
                            'chairperson' => isset($m['chairperson']) ? Str::limit((string) $m['chairperson'], 255, '') : null,
                            'esurat_source' => Str::limit((string) $m['source'], 30, ''),
                            'esurat_record_id' => (int) $m['source_record_id'],
                            'source_title' => isset($m['source_title']) ? Str::limit((string) $m['source_title'], 500, '') : null,
                            'local_attachment_path' => $localPath !== null ? Str::limit($localPath, 500, '') : null,
                            'attachment_sha256' => $localPath !== null ? ($shaByLocalPath[$localPath] ?? null) : null,
                            'extract_status' => Str::limit((string) ($m['extract_status'] ?? 'ok'), 40, ''),
                            'paper_decisions_count' => (int) ($m['paper_decisions_count'] ?? 0),
                            'table_decisions_count' => (int) ($m['table_decisions_count'] ?? 0),
                            'updated_at' => $now,
                        ];

                        if (! isset($meetingIdByKey[$key])) {
                            DB::table('core.osc_minute_meetings')->insert(['id' => $id, 'canonical_meeting_key' => $key, 'created_at' => $now] + $payload);
                            $meetingIdByKey[$key] = $id;
                        } else {
                            DB::table('core.osc_minute_meetings')->where('id', $id)->update($payload);
                        }
                        $stats['meetings_imported']++;
                    }
                });
            }

            // 2. Import formal Kejuruteraan (PKT, PKP) and Landskap (PL) applications idempotently
            $existingAppBySourceKey = DB::table('core.osc_minute_decisions')
                ->whereNotNull('canonical_source_key')
                ->whereNotNull('application_id')
                ->whereIn('application_type_id', self::FORMAL_APPLICATION_TYPES)
                ->pluck('application_id', 'canonical_source_key')
                ->all();

            // Also check audit_logs for previously created osc_minutes applications in case decisions table was empty
            $auditMapped = DB::table('core.audit_logs')
                ->where('event', 'jkosc_minutes_imported')
                ->select(['auditable_id', 'after_values'])
                ->get();
            foreach ($auditMapped as $aRow) {
                $decoded = is_string($aRow->after_values) ? json_decode($aRow->after_values, true) : (array) $aRow->after_values;
                if (! empty($decoded['canonical_source_key'])) {
                    $existingAppBySourceKey[(string) $decoded['canonical_source_key']] = (string) $aRow->auditable_id;
                }
            }

            $candidates = $this->readJsonl($candidatesPath);
            foreach (array_chunk($candidates, 100) as $chunk) {
                DB::transaction(function () use ($chunk, &$existingAppBySourceKey, $now, &$stats): void {
                    foreach ($chunk as $cand) {
                        $type = (string) $cand['application_type_id'];
                        if ($type === 'LJUP') {
                            $stats['ljup_archived_decisions_only']++;

                            continue;
                        }
                        if (! in_array($type, self::FORMAL_APPLICATION_TYPES, true)) {
                            continue;
                        }

                        $sourceKey = (string) $cand['canonical_source_key'];
                        if (isset($existingAppBySourceKey[$sourceKey])) {
                            $stats['formal_existing_skipped']++;

                            continue;
                        }

                        $appId = $this->createFormalApplication($cand, $now);
                        $existingAppBySourceKey[$sourceKey] = $appId;

                        match ($type) {
                            'PKT' => $stats['formal_pkt_created']++,
                            'PKP' => $stats['formal_pkp_created']++,
                            'PL' => $stats['formal_pl_created']++,
                        };
                    }
                });
            }

            // 3. Build read-only unambiguous 1:1 crosswalk maps for existing PKM & Bangunan applications
            [$pkmCrosswalk, $bangunanCrosswalk] = $this->buildExistingApplicationCrosswalk();

            // 4. Upsert all 16,448 JKOSC item decisions into core.osc_minute_decisions
            $decisionsByMeeting = [];
            foreach ($this->readJsonl($decisionsPath) as $d) {
                $decisionsByMeeting[(string) $d['canonical_meeting_key']][] = $d;
            }

            foreach (array_chunk($decisionsByMeeting, 25, true) as $meetingGroup) {
                DB::transaction(function () use ($meetingGroup, $meetingIdByKey, $existingAppBySourceKey, $pkmCrosswalk, $bangunanCrosswalk, $now, &$stats): void {
                    foreach ($meetingGroup as $mKey => $items) {
                        $meetingId = $meetingIdByKey[$mKey] ?? null;
                        if ($meetingId === null) {
                            continue;
                        }

                        $existingSeqs = DB::table('core.osc_minute_decisions')
                            ->where('minute_meeting_id', $meetingId)
                            ->pluck('id', 'item_sequence')
                            ->all();

                        $inserts = [];
                        foreach (array_values($items) as $idx => $d) {
                            $seq = $idx + 1;
                            $appType = (string) $d['application_type_id'];
                            $deptId = (string) $d['department_id'];

                            $sourceKey = null;
                            $linkedAppId = null;
                            $matchMethod = null;

                            if (in_array($deptId, ['JKEJ', 'JLAND'], true) && in_array($appType, ['PKT', 'PKP', 'PL', 'LJUP'], true)) {
                                $refPart = $this->normaliseRefKey($d['department_file_ref'] ?? null)
                                    ?: $this->normaliseRefKey($d['osc_file_ref'] ?? null)
                                    ?: ($d['paper_code'] ?? null)
                                    ?: ($d['canonical_meeting_key'].'-'.($d['applicant_name'] ?? '').'-'.implode(',', $d['lots'] ?? []));
                                $sourceKey = $appType.':'.$refPart;
                                if (isset($existingAppBySourceKey[$sourceKey])) {
                                    $linkedAppId = $existingAppBySourceKey[$sourceKey];
                                    $matchMethod = 'formal_jkosc_application';
                                    $stats['decisions_linked_formal_kej_land']++;
                                }
                            } elseif ($deptId === 'JPBD') {
                                foreach ([$d['department_file_ref'] ?? null, $d['osc_file_ref'] ?? null, $d['paper_code'] ?? null] as $candRef) {
                                    $nk = $this->normaliseRefKey($candRef);
                                    if ($nk !== '' && isset($pkmCrosswalk[$nk])) {
                                        $linkedAppId = $pkmCrosswalk[$nk];
                                        $matchMethod = 'exact_unique_reference';
                                        $stats['decisions_crosswalked_pkm']++;
                                        break;
                                    }
                                }
                            } elseif ($deptId === 'JBANG') {
                                foreach ([$d['department_file_ref'] ?? null, $d['osc_file_ref'] ?? null] as $candRef) {
                                    $nk = $this->normaliseRefKey($candRef);
                                    if ($nk !== '' && isset($bangunanCrosswalk[$nk])) {
                                        $linkedAppId = $bangunanCrosswalk[$nk];
                                        $matchMethod = 'exact_unique_reference';
                                        $stats['decisions_crosswalked_bangunan']++;
                                        break;
                                    }
                                }
                            }

                            $rowPayload = [
                                'application_id' => $linkedAppId,
                                'canonical_source_key' => $sourceKey !== null ? Str::limit($sourceKey, 255, '') : null,
                                'item_kind' => Str::limit((string) $d['item_kind'], 30, ''),
                                'department_id' => Str::limit($deptId, 20, ''),
                                'application_type_id' => Str::limit($appType, 20, ''),
                                'sub_type' => isset($d['sub_type']) ? Str::limit((string) $d['sub_type'], 40, '') : null,
                                'section_no' => isset($d['section_no']) ? Str::limit((string) $d['section_no'], 30, '') : null,
                                'paper_code' => isset($d['paper_code']) ? Str::limit((string) $d['paper_code'], 100, '') : null,
                                'department_file_ref' => isset($d['department_file_ref']) ? Str::limit((string) $d['department_file_ref'], 255, '') : null,
                                'osc_file_ref' => isset($d['osc_file_ref']) ? Str::limit((string) $d['osc_file_ref'], 255, '') : null,
                                'title' => (string) ($d['title'] ?: 'Tanpa tajuk'),
                                'applicant_name' => isset($d['applicant_name']) ? Str::limit((string) $d['applicant_name'], 500, '') : null,
                                'consultant_name' => isset($d['consultant_name']) ? Str::limit((string) $d['consultant_name'], 500, '') : null,
                                'district' => isset($d['district']) ? Str::limit((string) $d['district'], 100, '') : null,
                                'mukim' => isset($d['mukim']) ? Str::limit((string) $d['mukim'], 100, '') : null,
                                'lots' => json_encode($d['lots'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                'decision_code' => Str::limit((string) $d['decision_code'], 40, ''),
                                'decision_date' => $d['decision_date'] ?: null,
                                'decision_text' => $d['decision_text'] ?? null,
                                'conditions_text' => $d['conditions_text'] ?? null,
                                'match_method' => $matchMethod,
                                'updated_at' => $now,
                            ];

                            if (isset($existingSeqs[$seq])) {
                                DB::table('core.osc_minute_decisions')->where('id', $existingSeqs[$seq])->update($rowPayload);
                            } else {
                                $inserts[] = [
                                    'id' => (string) Str::ulid(),
                                    'minute_meeting_id' => $meetingId,
                                    'item_sequence' => $seq,
                                    'created_at' => $now,
                                ] + $rowPayload;
                            }
                            $stats['decisions_imported']++;
                        }

                        foreach (array_chunk($inserts, 200) as $insBatch) {
                            DB::table('core.osc_minute_decisions')->insert($insBatch);
                        }
                    }
                });
            }

            return $stats;
        } finally {
            DB::select('SELECT pg_advisory_unlock(416425)');
        }
    }

    /**
     * @param  array<string, mixed>  $cand
     */
    private function createFormalApplication(array $cand, mixed $now): string
    {
        $id = (string) Str::ulid();
        $type = (string) $cand['application_type_id'];
        $dept = (string) $cand['department_id'];
        $submissionDate = $this->resolveSubmissionDate($cand);
        $reference = $this->references->next($type, $submissionDate);

        $latestDecisionCode = (string) ($cand['latest_decision_code'] ?? 'LAIN_LAIN');
        [$stage, $status] = $this->mapDecisionToStageAndStatus($latestDecisionCode);

        $externalRef = $cand['osc_file_ref'] ?? $cand['department_file_ref'] ?? $cand['paper_code'] ?? null;
        $rawTitle = (string) ($cand['title'] ?? 'Permohonan '.$type);
        $relatedProject = isset($cand['related_project_title']) ? trim((string) $cand['related_project_title']) : '';

        $descParts = ['Diekstrak daripada Minit Mesyuarat JKOSC '.$cand['latest_meeting_number']];
        if (! empty($cand['department_file_ref'])) {
            $descParts[] = 'No. Fail Jabatan: '.$cand['department_file_ref'];
        }
        if (! empty($cand['osc_file_ref'])) {
            $descParts[] = 'No. Fail OSC: '.$cand['osc_file_ref'];
        }
        $descParts[] = 'Keputusan JKOSC: '.$latestDecisionCode;
        if ($relatedProject !== '' && $relatedProject !== $rawTitle) {
            $descParts[] = 'Projek Berkaitan: '.$relatedProject;
        }

        DB::table('core.applications')->insert([
            'id' => $id,
            'application_type_id' => $type,
            'application_reference' => $reference,
            'external_reference' => $externalRef !== null ? Str::limit((string) $externalRef, 255, '') : null,
            'title' => Str::limit($rawTitle, 250, '…'),
            'description' => implode(' · ', $descParts),
            'submission_date' => $submissionDate->toDateString(),
            'submission_year' => $submissionDate->year,
            'responsible_department_id' => $dept,
            'workflow_template_id' => null,
            'current_stage' => $stage->value,
            'current_status' => $status->value,
            'priority' => 'normal',
            'row_version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // core.initialise_department_extension() trigger already inserted the extension row; update technical notes/category.
        $techNotes = $this->buildTechnicalNotes($cand);
        if ($type === 'PKT') {
            DB::table('kejuruteraan.app_pkt_applications')->where('application_id', $id)->update([
                'technical_notes' => $techNotes,
                'updated_at' => $now,
            ]);
        } elseif ($type === 'PKP') {
            DB::table('kejuruteraan.app_pkp_applications')->where('application_id', $id)->update([
                'technical_notes' => $techNotes,
                'updated_at' => $now,
            ]);
        } elseif ($type === 'PL') {
            DB::table('landskap.app_pl_applications')->where('application_id', $id)->update([
                'landscape_category' => 'Pelan Landskap Pembangunan (JKOSC)',
                'replacement_conditions' => $techNotes,
                'updated_at' => $now,
            ]);
        }

        // Parties (applicant & consultant)
        foreach (['applicant' => $cand['applicant_name'] ?? null, 'consultant' => $cand['consultant_name'] ?? null] as $role => $partyName) {
            $cleanName = trim((string) ($partyName ?? ''));
            if ($cleanName === '' || $cleanName === '-') {
                continue;
            }
            $partyId = (string) Str::ulid();
            $partyRow = [
                'party_type' => 'organisation',
                'name' => Str::limit($cleanName, 250, ''),
                'registration_number' => null,
                'email' => null,
                'phone' => null,
                'address' => null,
            ];
            DB::table('core.parties')->insert(['id' => $partyId, ...$partyRow, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('core.application_parties')->insert([
                'application_id' => $id,
                'party_id' => $partyId,
                'role' => $role,
                'is_primary' => $role === 'applicant',
                'submitted_snapshot' => json_encode($partyRow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Site & Lots
        $district = ! empty($cand['district']) ? Str::limit((string) $cand['district'], 100, '') : 'Tidak direkodkan';
        $mukim = ! empty($cand['mukim']) ? Str::limit((string) $cand['mukim'], 100, '') : 'Tidak direkodkan';
        $address = ! empty($cand['location']) ? (string) $cand['location'] : $rawTitle;

        $siteId = (string) Str::ulid();
        DB::table('core.sites')->insert([
            'id' => $siteId,
            'development_address' => $address,
            'district' => $district,
            'mukim' => $mukim,
            'state' => 'Pulau Pinang',
            'boundary_status' => 'missing',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('core.application_sites')->insert([
            'application_id' => $id,
            'site_id' => $siteId,
            'is_primary' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (($cand['lots'] ?? []) as $lotToken) {
            $lotStr = trim((string) $lotToken);
            if ($lotStr === '') {
                continue;
            }
            $lotId = (string) Str::ulid();
            DB::table('core.lots')->insert([
                'id' => $lotId,
                'lot_number' => Str::limit($lotStr, 100, ''),
                'lot_type' => null,
                'mukim' => $mukim,
                'district' => $district,
                'state' => 'Pulau Pinang',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('core.application_lots')->insert([
                'application_id' => $id,
                'lot_id' => $lotId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Append-only stage history for each JKOSC meeting presentation/decision
        $prevStage = null;
        $prevStatus = null;
        foreach (($cand['osc_events'] ?? []) as $ev) {
            [$evStage, $evStatus] = $this->mapDecisionToStageAndStatus((string) ($ev['decision_code'] ?? 'LAIN_LAIN'));
            $evDate = ! empty($ev['decision_date']) ? $ev['decision_date'].' 09:30:00' : $now;
            $remarks = sprintf(
                'Mesyuarat JKOSC %s (%s): %s%s',
                $ev['meeting_number'] ?? '-',
                $ev['decision_date'] ?? '-',
                $ev['decision_code'] ?? '-',
                ! empty($ev['decision_text']) ? ' — '.Str::limit((string) $ev['decision_text'], 500, '…') : '',
            );
            DB::table('core.stage_histories')->insert([
                'application_id' => $id,
                'previous_stage' => $prevStage,
                'new_stage' => $evStage->value,
                'previous_status' => $prevStatus,
                'new_status' => $evStatus->value,
                'action' => 'jkosc_minutes_imported',
                'actor_id' => null,
                'remarks' => $remarks,
                'created_at' => $evDate,
                'updated_at' => $evDate,
            ]);
            $prevStage = $evStage->value;
            $prevStatus = $evStatus->value;
        }

        DB::table('core.audit_logs')->insert([
            'auditable_type' => Application::class,
            'auditable_id' => $id,
            'event' => 'jkosc_minutes_imported',
            'actor_id' => null,
            'after_values' => json_encode([
                'canonical_source_key' => $cand['canonical_source_key'],
                'application_reference' => $reference,
                'department_file_ref' => $cand['department_file_ref'] ?? null,
                'osc_file_ref' => $cand['osc_file_ref'] ?? null,
                'latest_meeting_number' => $cand['latest_meeting_number'] ?? null,
                'latest_decision_code' => $latestDecisionCode,
                'current_stage' => $stage->value,
                'current_status' => $status->value,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => $now,
        ]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $cand
     */
    private function resolveSubmissionDate(array $cand): CarbonImmutable
    {
        $meetingDate = ! empty($cand['first_meeting_date'])
            ? CarbonImmutable::parse((string) $cand['first_meeting_date'])
            : CarbonImmutable::parse('2024-01-01');

        $oscRef = (string) ($cand['osc_file_ref'] ?? '');
        if (preg_match('/15\/[UTS]\d{1,3}-(\d{2})(0[1-9]|1[0-2])\//i', $oscRef, $m)) {
            $yr = 2000 + (int) $m[1];
            $mo = (int) $m[2];
            if ($yr >= 2007 && $yr <= 2026) {
                $inferred = CarbonImmutable::create($yr, $mo, 1, 0, 0, 0);
                if ($inferred !== null && $inferred->lte($meetingDate)) {
                    return $inferred;
                }
            }
        }

        return $meetingDate;
    }

    /**
     * @return array{0: ApplicationStage, 1: ApplicationStatus}
     */
    private function mapDecisionToStageAndStatus(string $decisionCode): array
    {
        return match ($decisionCode) {
            'LULUS', 'LULUS_BERSYARAT' => [ApplicationStage::ApprovalIssued, ApplicationStatus::Approved],
            'TOLAK' => [ApplicationStage::Decision, ApplicationStatus::Rejected],
            'TANGGUH' => [ApplicationStage::DocumentVerification, ApplicationStatus::ReturnedForAmendment],
            'BATAL' => [ApplicationStage::Closed, ApplicationStatus::Closed],
            'TARIK_BALIK' => [ApplicationStage::Decision, ApplicationStatus::Withdrawn],
            default => [ApplicationStage::CommitteeMeeting, ApplicationStatus::InReview],
        };
    }

    /**
     * @param  array<string, mixed>  $cand
     */
    private function buildTechnicalNotes(array $cand): string
    {
        $lines = [];
        if (! empty($cand['department_file_ref'])) {
            $lines[] = 'No. Fail Jabatan: '.$cand['department_file_ref'];
        }
        if (! empty($cand['osc_file_ref'])) {
            $lines[] = 'No. Rujukan OSC: '.$cand['osc_file_ref'];
        }
        foreach (($cand['osc_events'] ?? []) as $ev) {
            $lines[] = sprintf(
                '[JKOSC %s · %s] Keputusan: %s%s',
                $ev['meeting_number'] ?? '-',
                $ev['decision_date'] ?? '-',
                $ev['decision_code'] ?? '-',
                ! empty($ev['decision_text']) ? ' ('.$ev['decision_text'].')' : '',
            );
            if (! empty($ev['conditions_text'])) {
                $lines[] = 'Syarat / Alasan: '.$ev['conditions_text'];
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Build unambiguous 1:1 reference crosswalks to existing PKM and Bangunan applications.
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function buildExistingApplicationCrosswalk(): array
    {
        $pkmCandidates = [];
        $pkmRows = DB::select(<<<'SQL'
            SELECT a.id, a.external_reference, p.legacy_no_fail, p.legacy_fail_m
            FROM core.applications a
            LEFT JOIN perancang.app_pkm_applications p ON p.application_id = a.id
            WHERE a.application_type_id = 'PKM'
        SQL);
        foreach ($pkmRows as $r) {
            foreach ([$r->external_reference, $r->legacy_no_fail, $r->legacy_fail_m] as $ref) {
                $nk = $this->normaliseRefKey($ref);
                if ($nk !== '') {
                    $pkmCandidates[$nk][$r->id] = true;
                }
            }
        }
        $pkmUnique = [];
        foreach ($pkmCandidates as $nk => $idMap) {
            if (count($idMap) === 1) {
                $pkmUnique[$nk] = (string) array_key_first($idMap);
            }
        }

        $bgnCandidates = [];
        $bgnRows = DB::select(<<<'SQL'
            SELECT a.id, a.external_reference, b.file_reference
            FROM core.applications a
            LEFT JOIN bangunan.app_pb_legacy_records b ON b.application_id = a.id
            WHERE a.responsible_department_id = 'JBANG'
        SQL);
        foreach ($bgnRows as $r) {
            foreach ([$r->external_reference, $r->file_reference] as $ref) {
                $nk = $this->normaliseRefKey($ref);
                if ($nk !== '') {
                    $bgnCandidates[$nk][$r->id] = true;
                }
            }
        }
        $bgnUnique = [];
        foreach ($bgnCandidates as $nk => $idMap) {
            if (count($idMap) === 1) {
                $bgnUnique[$nk] = (string) array_key_first($idMap);
            }
        }

        return [$pkmUnique, $bgnUnique];
    }

    private function normaliseRefKey(?string $ref): string
    {
        if ($ref === null) {
            return '';
        }
        $s = str_replace(["\u{2013}", "\u{2014}"], '-', $ref);
        $s = preg_replace('/\s+/u', '', mb_strtoupper(trim($s))) ?? '';
        // Strip leading plan sheet prefix e.g. (39A)DLM. or BIL.(8A)DLM.
        $s = preg_replace('/^(?:BIL\.?)?\([0-9A-Z\-]+\)(?:DLM\.?)?/u', '', $s) ?? $s;
        $s = preg_replace('/^(?:MBSP|MPSP)\//u', '', $s) ?? $s;

        return trim($s, '.,; ');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readJsonl(string $path): array
    {
        $out = [];
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RuntimeException("Gagal membuka fail: {$path}");
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $trimmed = trim($line);
                if ($trimmed !== '') {
                    $out[] = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
                }
            }
        } finally {
            fclose($fh);
        }

        return $out;
    }
}
