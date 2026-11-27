<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Enums\DocumentVerificationStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Phase 6: Links verified external technical agency clearance letters from SYSSURAT.SURAT
 * (JKR, JPS, JBPM, TNB, IWK, PBAPP, PTG, PTD, JAS, PLANMalaysia, SKMM, LPNPP, PDC, MAINPP,
 * JMG, LLM, CAAM, JKKP) to matching iNDECS applications across JPBD, JBANG, JKEJ, and JLAND.
 */
final class OscPhase6AgencyClearancesService
{
    /**
     * Canonical agency names keyed by agency_code.
     *
     * @var array<string, string>
     */
    public const AGENCIES = [
        'JKR' => 'Jabatan Kerja Raya (JKR)',
        'JPS' => 'Jabatan Pengairan dan Saliran (JPS)',
        'JBPM' => 'Jabatan Bomba dan Penyelamat Malaysia (JBPM)',
        'TNB' => 'Tenaga Nasional Berhad (TNB)',
        'IWK' => 'Indah Water Konsortium (IWK)',
        'PBAPP' => 'Perbadanan Bekalan Air Pulau Pinang (PBAPP)',
        'PTG' => 'Pejabat Tanah dan Galian Pulau Pinang (PTG)',
        'PTD' => 'Pejabat Daerah dan Tanah (PDT)',
        'JAS' => 'Jabatan Alam Sekitar (JAS)',
        'PLANMALAYSIA' => 'PLANMalaysia Pulau Pinang',
        'SKMM' => 'Suruhanjaya Komunikasi dan Multimedia Malaysia (SKMM)',
        'LPNPP' => 'Lembaga Perumahan Negeri Pulau Pinang (LPNPP)',
        'PDC' => 'Perbadanan Pembangunan Pulau Pinang (PDC)',
        'MAINPP' => 'Majlis Agama Islam Negeri Pulau Pinang (MAINPP)',
        'JMG' => 'Jabatan Mineral dan Geosains (JMG)',
        'LLM' => 'Lembaga Lebuhraya Malaysia (LLM)',
        'CAAM' => 'Pihak Berkuasa Penerbangan Awam Malaysia (CAAM)',
        'JKKP' => 'Jabatan Keselamatan dan Kesihatan Pekerjaan (JKKP)',
    ];

    /**
     * Export a compact JSON lookup index of all iNDECS applications, file/OSC references,
     * and cadastral lot keys so scripts/osc/extract_phase6_agency_surat.py matches strictly
     * against authoritative records before copying PDFs over SMB.
     */
    public function exportApplicationLookupIndex(string $outputPath): int
    {
        $apps = [];

        foreach (DB::table('core.applications')
            ->select([
                'id',
                'application_type_id',
                'responsible_department_id',
                'application_reference',
                'external_reference',
                'submission_year',
                'development_case_id',
            ])
            ->orderBy('id')
            ->cursor() as $row) {
            $apps[$row->id] = [
                'id' => $row->id,
                'type' => $row->application_type_id,
                'dept' => $row->responsible_department_id,
                'year' => (int) ($row->submission_year ?: 0),
                'case_id' => $row->development_case_id,
                'refs' => array_values(array_filter([
                    $row->application_reference,
                    $row->external_reference,
                ])),
            ];
        }

        foreach (DB::table('perancang.app_pkm_applications')
            ->whereNotNull('osc_reference')
            ->orWhereNotNull('meeting_paper_ref')
            ->select(['application_id', 'osc_reference', 'meeting_paper_ref'])
            ->cursor() as $row) {
            if (! isset($apps[$row->application_id])) {
                continue;
            }
            if ($row->osc_reference) {
                $apps[$row->application_id]['refs'][] = $row->osc_reference;
            }
            if ($row->meeting_paper_ref) {
                $apps[$row->application_id]['refs'][] = $row->meeting_paper_ref;
            }
        }

        foreach (DB::table('core.osc_minute_decisions')
            ->whereNotNull('application_id')
            ->select(['application_id', 'department_file_ref', 'osc_file_ref', 'paper_code'])
            ->cursor() as $row) {
            if (! isset($apps[$row->application_id])) {
                continue;
            }
            foreach ([$row->department_file_ref, $row->osc_file_ref, $row->paper_code] as $ref) {
                if ($ref) {
                    $apps[$row->application_id]['refs'][] = $ref;
                }
            }
        }

        foreach (DB::table('bangunan.app_pb_legacy_records')
            ->select([
                'application_id',
                'serial',
                'file_reference',
                DB::raw("source_payload->>'pmn_ruj_osc' as osc_ref"),
            ])
            ->cursor() as $row) {
            if (! isset($apps[$row->application_id])) {
                continue;
            }
            foreach ([$row->serial, $row->file_reference, $row->osc_ref] as $ref) {
                if ($ref) {
                    $apps[$row->application_id]['refs'][] = $ref;
                }
            }
        }

        foreach ($apps as $id => $entry) {
            $apps[$id]['refs'] = array_values(array_unique($entry['refs']));
        }

        $lots = [];
        foreach (DB::table('core.application_lots as al')
            ->join('core.lots as l', 'l.id', '=', 'al.lot_id')
            ->select(['al.application_id', 'l.district', 'l.mukim', 'l.lot_number'])
            ->cursor() as $row) {
            if (! isset($apps[$row->application_id])) {
                continue;
            }
            $lots[] = [
                'app_id' => $row->application_id,
                'd' => $row->district,
                'm' => $row->mukim,
                'lot' => $row->lot_number,
            ];
        }

        $dir = dirname($outputPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $written = file_put_contents(
            $outputPath,
            json_encode(['apps' => array_values($apps), 'lots' => $lots], JSON_UNESCAPED_UNICODE),
        );

        if ($written === false) {
            throw new RuntimeException("Gagal menulis fail indeks permohonan: {$outputPath}");
        }

        return count($apps);
    }

    /**
     * Import extracted external agency clearances into core.application_documents
     * (across JPBD, JBANG, JKEJ, JLAND) and perancang.app_pkm_technical_reviews.
     *
     * @return array{
     *     clearances_processed: int,
     *     documents_attached: int,
     *     skipped_existing: int,
     *     pkm_technical_reviews_upserted: int,
     *     dept_jpbd: int,
     *     dept_jbang: int,
     *     dept_jkej: int,
     *     dept_jland: int
     * }
     */
    public function importAndLink(?string $baseDir = null): array
    {
        $dir = rtrim($baseDir ?? base_path('output/agency-clearances'), '/\\');
        $jsonlPath = $dir.DIRECTORY_SEPARATOR.'phase6_clearances.jsonl';

        if (! is_file($jsonlPath)) {
            throw new RuntimeException("Fail ekstraksi surat ulasan agensi Fasa 6 tidak dijumpai: {$jsonlPath}");
        }

        $now = now();
        $docTypesByAgency = $this->ensureAgencyDocumentTypes($now);
        $records = $this->readJsonl($jsonlPath);

        $stats = [
            'clearances_processed' => 0,
            'documents_attached' => 0,
            'skipped_existing' => 0,
            'pkm_technical_reviews_upserted' => 0,
            'dept_jpbd' => 0,
            'dept_jbang' => 0,
            'dept_jkej' => 0,
            'dept_jland' => 0,
        ];

        $validApps = DB::table('core.applications')
            ->select(['id', 'application_type_id', 'responsible_department_id'])
            ->get()
            ->keyBy('id');

        $pkmExists = DB::table('perancang.app_pkm_applications')
            ->pluck('application_id')
            ->flip()
            ->all();

        foreach (array_chunk($records, 100) as $batch) {
            DB::transaction(function () use (
                $batch,
                $dir,
                $docTypesByAgency,
                $validApps,
                $pkmExists,
                $now,
                &$stats,
            ): void {
                foreach ($batch as $rec) {
                    $appId = trim((string) ($rec['application_id'] ?? ''));
                    if ($appId === '' || ! $validApps->has($appId)) {
                        continue;
                    }

                    $agencyCode = strtoupper(trim((string) ($rec['agency_code'] ?? 'JKR')));
                    if (! isset(self::AGENCIES[$agencyCode])) {
                        $agencyCode = 'JKR';
                    }

                    $relPdf = ltrim(str_replace('\\', '/', trim((string) ($rec['local_pdf_rel'] ?? ''))), '/');
                    if ($relPdf === '') {
                        continue;
                    }

                    $absPdf = $this->resolveLocalPdf($dir, $relPdf);
                    if ($absPdf === null || ! is_file($absPdf)) {
                        continue;
                    }

                    $stats['clearances_processed']++;
                    $appMeta = $validApps->get($appId);
                    $docTypeId = $docTypesByAgency[$agencyCode];
                    $storageUri = 'surat-agensi://'.$relPdf;
                    $sha = trim((string) ($rec['pdf_sha256'] ?? '')) ?: hash_file('sha256', $absPdf);
                    $sizeBytes = (int) (($rec['pdf_size_bytes'] ?? 0) ?: filesize($absPdf));

                    $alreadyAttached = DB::table('core.application_documents')
                        ->where('application_id', $appId)
                        ->where(function ($q) use ($storageUri, $sha): void {
                            $q->where('storage_path', $storageUri)
                                ->orWhere('checksum_sha256', $sha);
                        })
                        ->exists();

                    $agencyName = trim((string) ($rec['agency_name'] ?? self::AGENCIES[$agencyCode]));
                    $refNo = trim((string) ($rec['agency_ref_no'] ?? ''));
                    $letterDate = $this->validDate($rec['letter_date'] ?? null);
                    $stance = $this->normaliseStance((string) ($rec['stance'] ?? 'bersyarat'));
                    $summary = trim((string) ($rec['summary'] ?? ''));

                    if ($alreadyAttached) {
                        $stats['skipped_existing']++;
                    } else {
                        $nextRev = ((int) DB::table('core.application_documents')
                            ->where('application_id', $appId)
                            ->where('document_type_id', $docTypeId)
                            ->max('revision_number')) + 1;

                        DB::table('core.application_documents')
                            ->where('application_id', $appId)
                            ->where('document_type_id', $docTypeId)
                            ->where('is_current', true)
                            ->update(['is_current' => false, 'updated_at' => $now]);

                        $displayRef = $refNo !== '' ? preg_replace('/[^A-Za-z0-9._-]+/', '_', $refNo) : ($rec['esurat_code'] ?? 'surat');
                        $originalName = Str::limit("Ulasan_{$agencyCode}_{$displayRef}.pdf", 250, '').(str_ends_with("Ulasan_{$agencyCode}_{$displayRef}.pdf", '.pdf') ? '' : '.pdf');
                        $remarks = "Surat ulasan teknikal rasmi {$agencyName}"
                            .($refNo !== '' ? " (Ruj: {$refNo})" : '')
                            .($letterDate !== null ? " bertarikh {$letterDate}" : '')
                            .' daripada E-Surat MBSP.';

                        DB::table('core.application_documents')->insert([
                            'id' => (string) Str::ulid(),
                            'application_id' => $appId,
                            'document_type_id' => $docTypeId,
                            'revision_number' => $nextRev,
                            'original_name' => $originalName,
                            'storage_path' => $storageUri,
                            'mime_type' => 'application/pdf',
                            'size_bytes' => $sizeBytes,
                            'checksum_sha256' => $sha,
                            'scan_status' => 'clean',
                            'scanned_at' => $now,
                            'uploaded_by' => null,
                            'uploaded_at' => $now,
                            'verification_status' => DocumentVerificationStatus::Accepted->value,
                            'verification_remarks' => Str::limit($remarks, 1900, '…'),
                            'verified_by' => null,
                            'verified_at' => $now,
                            'is_current' => true,
                            'supersedes_id' => null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                        $stats['documents_attached']++;
                    }

                    // Upsert structured agency review on PKM records
                    if ($appMeta->application_type_id === 'PKM' && isset($pkmExists[$appId])) {
                        if ($this->upsertPkmTechnicalReview(
                            $appId,
                            $agencyCode,
                            $agencyName,
                            $stance,
                            $refNo,
                            $letterDate,
                            $summary !== '' ? $summary : trim((string) ($rec['subject'] ?? '')),
                            $now,
                        )) {
                            $stats['pkm_technical_reviews_upserted']++;
                        }
                    }

                    $deptKey = 'dept_'.strtolower((string) $appMeta->responsible_department_id);
                    if (array_key_exists($deptKey, $stats)) {
                        $stats[$deptKey]++;
                    }
                }
            });
        }

        return $stats;
    }

    private function upsertPkmTechnicalReview(
        string $appId,
        string $agencyCode,
        string $agencyName,
        string $stance,
        string $refNo,
        ?string $reviewDate,
        string $comments,
        mixed $now,
    ): bool {
        $existingQuery = DB::table('perancang.app_pkm_technical_reviews')
            ->where('application_id', $appId)
            ->where('agency_code', $agencyCode);

        if ($refNo !== '') {
            $existing = (clone $existingQuery)->where('reference_no', $refNo)->first();
        } else {
            $existing = $existingQuery->first();
        }

        if ($existing !== null) {
            return false;
        }

        $nextOrder = ((int) DB::table('perancang.app_pkm_technical_reviews')
            ->where('application_id', $appId)
            ->max('sort_order')) + 1;

        DB::table('perancang.app_pkm_technical_reviews')->insert([
            'id' => (string) Str::ulid(),
            'application_id' => $appId,
            'item_number' => null,
            'agency_code' => $agencyCode,
            'agency_name' => Str::limit($agencyName, 250, ''),
            'stance' => $stance,
            'reference_no' => $refNo !== '' ? Str::limit($refNo, 250, '') : null,
            'review_date' => $reviewDate,
            'is_osc_online' => false,
            'comments' => Str::limit($comments, 2000, '…'),
            'sort_order' => $nextOrder,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return true;
    }

    /**
     * @return array<string, int>
     */
    private function ensureAgencyDocumentTypes(mixed $now): array
    {
        $map = [];
        foreach (self::AGENCIES as $code => $label) {
            $docCode = 'surat_agensi_'.strtolower($code);
            $id = DB::table('core.document_types')->where('code', $docCode)->value('id');
            if ($id === null) {
                $id = DB::table('core.document_types')->insertGetId([
                    'code' => $docCode,
                    'name' => "Surat Ulasan Teknikal — {$label}",
                    'description' => "Surat ulasan / kelulusan agensi teknikal luaran ({$code}) daripada E-Surat MBSP.",
                    'allowed_extensions' => 'pdf',
                    'max_file_size_kb' => 25600,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $map[$code] = (int) $id;
        }

        return $map;
    }

    private function resolveLocalPdf(string $baseDir, string $relPdf): ?string
    {
        $candidate1 = $baseDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relPdf);
        if (is_file($candidate1)) {
            return $candidate1;
        }

        $candidate2 = base_path('output/agency-clearances/'.ltrim($relPdf, '/'));
        if (is_file($candidate2)) {
            return $candidate2;
        }

        return null;
    }

    private function normaliseStance(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            'tiada_halangan', 'disokong', 'lulus' => 'tiada_halangan',
            'tidak_menyokong', 'tidak_disokong', 'tolak', 'bantahan' => 'tidak_menyokong',
            'belum_diperolehi' => 'belum_diperolehi',
            'tidak_berkaitan' => 'tidak_berkaitan',
            default => 'bersyarat',
        };
    }

    private function validDate(mixed $val): ?string
    {
        $s = trim((string) ($val ?? ''));
        if ($s !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return $s;
        }

        return null;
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
        try {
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
        } finally {
            fclose($fh);
        }

        return $rows;
    }
}
