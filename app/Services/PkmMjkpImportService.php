<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Enums\DocumentVerificationStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class PkmMjkpImportService
{
    /**
     * Allowed attachment extensions (PDF and images only; Word/CAD/world files excluded).
     *
     * @var list<string>
     */
    public const ALLOWED_EXTENSIONS = [
        'pdf', 'jpg', 'jpeg', 'png', 'gif', 'tif', 'tiff', 'webp', 'bmp',
    ];

    /**
     * Map of Kertas_kerja columns to [subdir, document_type_code].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const ATTACHMENT_SLOTS = [
        'doc' => ['doc', 'pkm_mjkp_doc'],
        'plan' => ['plan', 'pkm_mjkp_plan'],
        'pelan_tapak_scan' => ['plan', 'pkm_mjkp_pelan_tapak_scan'],
        'pecah_semp_scan' => ['plan', 'pkm_mjkp_pecah_semp_scan'],
        'kerja_tanah_scan' => ['plan', 'pkm_mjkp_kerja_tanah_scan'],
        'bangunan_scan' => ['plan', 'pkm_mjkp_bangunan_scan'],
        'gambar1' => ['gambar', 'pkm_mjkp_gambar_1'],
        'gambar2' => ['gambar', 'pkm_mjkp_gambar_2'],
        'gambar3' => ['gambar', 'pkm_mjkp_gambar_3'],
        'gambar4' => ['gambar', 'pkm_mjkp_gambar_4'],
        'gambar5' => ['gambar', 'pkm_mjkp_gambar_5'],
    ];

    /**
     * Import Kertas_kerja rows from an Access .mdb file into iNDECS Planning (PKM).
     *
     * @return array{
     *     total_mdb_rows: int,
     *     imported_applications: int,
     *     created_applications: int,
     *     updated_applications: int,
     *     skipped_empty_rows: int,
     *     linked_attachments: int,
     *     skipped_word_or_other_files: int,
     *     missing_attachment_files: int
     * }
     */
    public function importFromMdb(
        string $mdbPath = 'O:\\Projects\\mjkp\\DB\\mpsp_mjkp.mdb',
        ?string $webDir = null,
        bool $includeEmpty = false,
    ): array {
        if (! is_file($mdbPath)) {
            throw new RuntimeException("Fail pangkalan data MJKP tidak ditemui: {$mdbPath}");
        }

        $tempJsonl = tempnam(sys_get_temp_dir(), 'mjkp_kertas_kerja_');
        if ($tempJsonl === false) {
            throw new RuntimeException('Gagal mencipta fail sementara untuk eksport Kertas_kerja.');
        }

        try {
            $this->exportKertasKerjaToJsonl($mdbPath, $tempJsonl);
            $rows = $this->readJsonlRows($tempJsonl);

            return $this->importRows($rows, $webDir ?? (string) config('filesystems.disks.mjkp_legacy.root'), $includeEmpty);
        } finally {
            @unlink($tempJsonl);
        }
    }

    /**
     * Import an iterable of associative Kertas_kerja rows into iNDECS Planning (PKM).
     *
     * @param  iterable<array<string, mixed>>  $rows
     * @return array{
     *     total_mdb_rows: int,
     *     imported_applications: int,
     *     created_applications: int,
     *     updated_applications: int,
     *     skipped_empty_rows: int,
     *     linked_attachments: int,
     *     skipped_word_or_other_files: int,
     *     missing_attachment_files: int
     * }
     */
    public function importRows(
        iterable $rows,
        ?string $webDir = null,
        bool $includeEmpty = false,
    ): array {
        $resolvedWebDir = rtrim($webDir ?? (string) config('filesystems.disks.mjkp_legacy.root'), '\\/');
        $dirIndexes = [
            'doc' => $this->indexDirectory($resolvedWebDir.DIRECTORY_SEPARATOR.'doc'),
            'plan' => $this->indexDirectory($resolvedWebDir.DIRECTORY_SEPARATOR.'plan'),
            'gambar' => $this->indexDirectory($resolvedWebDir.DIRECTORY_SEPARATOR.'gambar'),
        ];

        $docTypeIds = DB::table('core.document_types')
            ->whereIn('code', array_column(self::ATTACHMENT_SLOTS, 1))
            ->pluck('id', 'code')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $existingByMjkpId = DB::table('perancang.app_pkm_applications')
            ->whereNotNull('legacy_mjkp_id')
            ->pluck('application_id', 'legacy_mjkp_id')
            ->all();

        $usedReferences = DB::table('core.applications')
            ->pluck('id', 'application_reference')
            ->all();

        $stats = [
            'total_mdb_rows' => 0,
            'imported_applications' => 0,
            'created_applications' => 0,
            'updated_applications' => 0,
            'skipped_empty_rows' => 0,
            'linked_attachments' => 0,
            'skipped_word_or_other_files' => 0,
            'missing_attachment_files' => 0,
        ];

        $maxIdByYear = [];
        $batch = [];

        foreach ($rows as $rawRow) {
            $stats['total_mdb_rows']++;
            $row = $this->normaliseRow($rawRow);
            $id = (int) ($row['ID'] ?? 0);
            if ($id <= 0) {
                $stats['skipped_empty_rows']++;

                continue;
            }

            if (! $includeEmpty && $this->isRowEmpty($row)) {
                $stats['skipped_empty_rows']++;

                continue;
            }

            $batch[] = $row;
            if (count($batch) >= 250) {
                $this->flushBatch($batch, $existingByMjkpId, $usedReferences, $dirIndexes, $docTypeIds, $maxIdByYear, $stats);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->flushBatch($batch, $existingByMjkpId, $usedReferences, $dirIndexes, $docTypeIds, $maxIdByYear, $stats);
        }

        $now = now();
        foreach ($maxIdByYear as $year => $maxId) {
            DB::statement(
                'INSERT INTO core.reference_sequences (application_type_id, year, last_number, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?)
                 ON CONFLICT (application_type_id, year)
                 DO UPDATE SET last_number = GREATEST(core.reference_sequences.last_number, EXCLUDED.last_number),
                               updated_at = EXCLUDED.updated_at',
                ['PKM', $year, $maxId, $now, $now],
            );
        }

        return $stats;
    }

    /**
     * @param  list<array<string, mixed>>  $batch
     * @param  array<int, string>  $existingByMjkpId
     * @param  array<string, string>  $usedReferences
     * @param  array<string, array<string, array{name: string, size: int, mtime: int}>>  $dirIndexes
     * @param  array<string, int>  $docTypeIds
     * @param  array<int, int>  $maxIdByYear
     * @param  array<string, int>  $stats
     */
    private function flushBatch(
        array $batch,
        array &$existingByMjkpId,
        array &$usedReferences,
        array $dirIndexes,
        array $docTypeIds,
        array &$maxIdByYear,
        array &$stats,
    ): void {
        DB::transaction(function () use ($batch, &$existingByMjkpId, &$usedReferences, $dirIndexes, $docTypeIds, &$maxIdByYear, &$stats): void {
            $now = now();

            foreach ($batch as $row) {
                $mjkpId = (int) $row['ID'];
                $year = $this->resolveYear($row['tahun'] ?? null);
                $month = $this->resolveMonth($row['bulan'] ?? null);
                $submissionDate = sprintf('%04d-%02d-01', $year, $month);
                $maxIdByYear[$year] = max($maxIdByYear[$year] ?? 0, $mjkpId);

                $existingAppId = $existingByMjkpId[$mjkpId] ?? null;
                $appId = $existingAppId ?? (string) Str::ulid();

                $preferredRef = sprintf('PKM/%04d/%05d', $year, $mjkpId);
                if (isset($usedReferences[$preferredRef]) && $usedReferences[$preferredRef] !== $appId) {
                    $preferredRef = sprintf('PKM/%04d/MJKP-%05d', $year, $mjkpId);
                }
                $usedReferences[$preferredRef] = $appId;

                $rujukan = $this->cleanString($row['rujukan'] ?? null);
                $noFail = $this->cleanString($row['no_fail'] ?? null);
                $failM = $this->cleanString($row['fail_m'] ?? null);
                $externalReference = $rujukan ?? $noFail ?? sprintf('MJKP/%04d/%d', $year, $mjkpId);

                $title = $this->cleanString($row['tajuk'] ?? null)
                    ?? $rujukan
                    ?? $noFail
                    ?? $failM
                    ?? "Kertas Kerja MJKP #{$mjkpId}";

                $kategori = $this->cleanString($row['kategori'] ?? null);
                $statusCode = $this->cleanString($row['status'] ?? null);
                $statusKini = $this->cleanString($row['status_kini'] ?? null);
                $keluasan = $this->cleanString($row['keluasan'] ?? null);
                $komen = $this->cleanString($row['komen'] ?? null);
                $akitek = $this->cleanString($row['akitek'] ?? null);

                [$stage, $status] = $this->resolveStageAndStatus($statusCode);
                $description = $this->buildDescription($mjkpId, $kategori, $rujukan, $noFail, $keluasan);

                if ($existingAppId === null) {
                    DB::table('core.applications')->insert([
                        'id' => $appId,
                        'application_type_id' => 'PKM',
                        'application_reference' => $preferredRef,
                        'external_reference' => Str::limit($externalReference, 255, ''),
                        'title' => $title,
                        'description' => $description,
                        'submission_date' => $submissionDate,
                        'submission_year' => $year,
                        'responsible_department_id' => 'JPBD',
                        'current_stage' => $stage->value,
                        'current_status' => $status->value,
                        'priority' => 'normal',
                        'row_version' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $existingByMjkpId[$mjkpId] = $appId;
                    $stats['created_applications']++;
                } else {
                    DB::table('core.applications')
                        ->where('id', $appId)
                        ->update([
                            'application_reference' => $preferredRef,
                            'external_reference' => Str::limit($externalReference, 255, ''),
                            'title' => $title,
                            'description' => $description,
                            'submission_date' => $submissionDate,
                            'submission_year' => $year,
                            'current_stage' => $stage->value,
                            'current_status' => $status->value,
                            'updated_at' => $now,
                        ]);
                    $stats['updated_applications']++;
                }

                $stats['imported_applications']++;

                [$units, $storeys] = $this->extractUnitsAndStoreys($title);
                $pkmData = [
                    'permission_category' => $this->resolvePermissionCategory($kategori, $title),
                    'permission_type' => $this->resolvePermissionType($kategori, $statusCode),
                    'existing_land_use' => 'Rujuk pelan / kertas kerja MJKP',
                    'proposed_land_use' => $this->inferProposedLandUse($kategori, $title),
                    'number_of_units' => $units,
                    'number_of_storeys' => $storeys,
                    'planning_standards' => $this->buildPlanningStandards($keluasan, $statusKini),
                    'technical_conditions' => $komen,
                    'legacy_mjkp_id' => $mjkpId,
                    'legacy_status_code' => $statusCode !== null ? Str::limit($statusCode, 20, '') : null,
                    'legacy_status_kini' => $statusKini,
                    'legacy_kategori' => $kategori !== null ? Str::limit($kategori, 50, '') : null,
                    'legacy_keluasan' => $keluasan !== null ? Str::limit($keluasan, 100, '') : null,
                    'legacy_no_fail' => $noFail !== null ? Str::limit($noFail, 100, '') : null,
                    'legacy_fail_m' => $failM !== null ? Str::limit($failM, 255, '') : null,
                    'legacy_xid' => $this->parseFloat($row['XID'] ?? null),
                    'legacy_yid' => $this->parseFloat($row['YID'] ?? null),
                    'legacy_payload' => json_encode($row, JSON_UNESCAPED_UNICODE),
                    'updated_at' => $now,
                ];

                if ($existingAppId === null) {
                    DB::table('perancang.app_pkm_applications')->insert([
                        'application_id' => $appId,
                        ...$pkmData,
                        'created_at' => $now,
                    ]);
                } else {
                    DB::table('perancang.app_pkm_applications')
                        ->where('application_id', $appId)
                        ->update($pkmData);
                }

                $this->syncSiteAndLot($appId, $mjkpId, $row, $title, $keluasan, $now);
                $this->syncParties($appId, $statusKini, $akitek, $now);
                $this->ensureStageHistory($appId, $mjkpId, $stage, $status, $komen, $now);
                $this->syncAttachments($appId, $row, $dirIndexes, $docTypeIds, $now, $stats);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function syncSiteAndLot(
        string $appId,
        int $mjkpId,
        array $row,
        string $title,
        ?string $keluasan,
        mixed $now,
    ): void {
        $district = $this->resolveDistrict($this->cleanString($row['daerah'] ?? null), $title);
        $mukim = $this->resolveMukim(
            $this->cleanString($row['mukim'] ?? null),
            $this->cleanString($row['seksyen'] ?? null),
            $title,
            $district,
        );
        [$siteArea, $siteAreaUnit] = $this->parseArea($keluasan);

        $existingSiteId = DB::table('core.application_sites')
            ->where('application_id', $appId)
            ->value('site_id');

        $xid = $this->parseFloat($row['XID'] ?? null);
        $yid = $this->parseFloat($row['YID'] ?? null);
        $hasValidXY = $xid !== null && $yid !== null && ($xid != 0.0 || $yid != 0.0);

        if ($existingSiteId === null) {
            $siteId = (string) Str::ulid();
            DB::table('core.sites')->insert([
                'id' => $siteId,
                'development_address' => $title,
                'district' => $district,
                'mukim' => $mukim,
                'state' => 'Pulau Pinang',
                'site_area' => $siteArea,
                'site_area_unit' => $siteAreaUnit,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('core.application_sites')->insert([
                'application_id' => $appId,
                'site_id' => $siteId,
                'is_primary' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $siteId = (string) $existingSiteId;
            DB::table('core.sites')
                ->where('id', $siteId)
                ->update([
                    'development_address' => $title,
                    'district' => $district,
                    'mukim' => $mukim,
                    'site_area' => $siteArea,
                    'site_area_unit' => $siteAreaUnit,
                    'updated_at' => $now,
                ]);
        }

        if ($hasValidXY) {
            DB::statement(
                'WITH pt AS (
                    SELECT ST_Transform(ST_SetSRID(ST_MakePoint(?, ?), 990001), 4326) AS g
                )
                UPDATE core.sites
                SET location = pt.g,
                    longitude = ROUND(ST_X(pt.g)::numeric, 7),
                    latitude = ROUND(ST_Y(pt.g)::numeric, 7)
                FROM pt
                WHERE core.sites.id = ?',
                [$xid, $yid, $siteId],
            );
        }

        $hasLots = DB::table('core.application_lots')
            ->where('application_id', $appId)
            ->exists();

        if (! $hasLots) {
            $seksyenRaw = $this->cleanString($row['seksyen'] ?? null);
            $section = ($seksyenRaw !== null && $seksyenRaw !== '-' && $seksyenRaw !== '000')
                ? 'Seksyen '.ltrim($seksyenRaw, '0')
                : null;
            [$lotType, $lotNumber] = $this->extractLotFromTitle($title, $mjkpId);

            $lotId = (string) Str::ulid();
            DB::table('core.lots')->insert([
                'id' => $lotId,
                'lot_number' => $lotNumber,
                'lot_type' => $lotType,
                'section' => $section,
                'mukim' => $mukim,
                'district' => $district,
                'state' => 'Pulau Pinang',
                'land_area' => $siteArea,
                'land_area_unit' => $siteAreaUnit,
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

    private function syncParties(string $appId, ?string $statusKini, ?string $akitek, mixed $now): void
    {
        DB::table('core.application_parties')->where('application_id', $appId)->delete();

        $applicantName = ($statusKini !== null && ! in_array($statusKini, ['-', '1', '2'], true))
            ? Str::limit($statusKini, 255, '')
            : null;

        if ($applicantName !== null) {
            $partyId = (string) Str::ulid();
            $snapshot = [
                'party_type' => 'organisation',
                'name' => $applicantName,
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
                'role' => 'applicant',
                'is_primary' => true,
                'submitted_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $consultantName = ($akitek !== null && $akitek !== '-')
            ? Str::limit($akitek, 255, '')
            : null;

        if ($consultantName !== null) {
            $partyId = (string) Str::ulid();
            $snapshot = [
                'party_type' => 'organisation',
                'name' => $consultantName,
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
                'role' => 'consultant',
                'is_primary' => $applicantName === null,
                'submitted_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function ensureStageHistory(
        string $appId,
        int $mjkpId,
        ApplicationStage $stage,
        ApplicationStatus $status,
        ?string $komen,
        mixed $now,
    ): void {
        $exists = DB::table('core.stage_histories')
            ->where('application_id', $appId)
            ->exists();

        if ($exists) {
            return;
        }

        $remarks = "Diimport daripada pangkalan data MJKP (Kertas_kerja ID #{$mjkpId}).";
        if ($komen !== null) {
            $remarks .= ' Catatan: '.$komen;
        }

        DB::table('core.stage_histories')->insert([
            'application_id' => $appId,
            'previous_stage' => null,
            'new_stage' => $stage->value,
            'previous_status' => null,
            'new_status' => $status->value,
            'action' => 'mjkp_legacy_imported',
            'actor_id' => null,
            'remarks' => $remarks,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, array{name: string, size: int, mtime: int}>>  $dirIndexes
     * @param  array<string, int>  $docTypeIds
     * @param  array<string, int>  $stats
     */
    private function syncAttachments(
        string $appId,
        array $row,
        array $dirIndexes,
        array $docTypeIds,
        mixed $now,
        array &$stats,
    ): void {
        foreach (self::ATTACHMENT_SLOTS as $column => [$subdir, $docCode]) {
            $docTypeId = $docTypeIds[$docCode] ?? null;
            if ($docTypeId === null) {
                continue;
            }

            $rawName = $this->cleanString($row[$column] ?? null);
            if ($column === 'doc' && $rawName === null) {
                $failM = $this->cleanString($row['fail_m'] ?? null);
                if ($failM !== null && pathinfo($failM, PATHINFO_EXTENSION) !== '') {
                    $rawName = $failM;
                }
            }

            if ($rawName === null) {
                continue;
            }

            $basename = basename(str_replace('\\', '/', $rawName));
            $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));

            if ($ext === '' || ! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
                $stats['skipped_word_or_other_files']++;

                continue;
            }

            $fileMeta = $dirIndexes[$subdir][strtolower($basename)] ?? null;
            if ($fileMeta === null) {
                $stats['missing_attachment_files']++;

                continue;
            }

            $actualName = $fileMeta['name'];
            $storagePath = "mjkp://{$subdir}/{$actualName}";
            $mimeType = $this->mimeTypeForExtension($ext);
            $sizeBytes = max(1, $fileMeta['size']);
            $checksum = hash('sha256', "mjkp:{$subdir}/".strtolower($actualName).":{$fileMeta['size']}:{$fileMeta['mtime']}");

            $existingDocId = DB::table('core.application_documents')
                ->where('application_id', $appId)
                ->where('document_type_id', $docTypeId)
                ->where('revision_number', 1)
                ->value('id');

            if ($existingDocId === null) {
                DB::table('core.application_documents')->insert([
                    'id' => (string) Str::ulid(),
                    'application_id' => $appId,
                    'document_type_id' => $docTypeId,
                    'revision_number' => 1,
                    'original_name' => Str::limit($actualName, 255, ''),
                    'storage_path' => $storagePath,
                    'mime_type' => $mimeType,
                    'size_bytes' => $sizeBytes,
                    'checksum_sha256' => $checksum,
                    'uploaded_by' => null,
                    'uploaded_at' => $now,
                    'verification_status' => DocumentVerificationStatus::Accepted->value,
                    'verification_remarks' => "Rujukan terus ke lokasi asal MJKP ({$subdir}/{$actualName}).",
                    'verified_by' => null,
                    'verified_at' => $now,
                    'is_current' => true,
                    'supersedes_id' => null,
                    'scan_status' => 'clean',
                    'scanned_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('core.application_documents')
                    ->where('id', $existingDocId)
                    ->update([
                        'original_name' => Str::limit($actualName, 255, ''),
                        'storage_path' => $storagePath,
                        'mime_type' => $mimeType,
                        'size_bytes' => $sizeBytes,
                        'checksum_sha256' => $checksum,
                        'is_current' => true,
                        'scan_status' => 'clean',
                        'updated_at' => $now,
                    ]);
            }

            $stats['linked_attachments']++;
        }
    }

    /**
     * @return array<string, array{name: string, size: int, mtime: int}>
     */
    private function indexDirectory(string $dir): array
    {
        if (! is_dir($dir) || ! is_readable($dir)) {
            return [];
        }

        $entries = @scandir($dir);
        if ($entries === false) {
            return [];
        }

        $index = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir.DIRECTORY_SEPARATOR.$entry;
            if (! is_file($full)) {
                continue;
            }
            $key = strtolower($entry);
            if (! isset($index[$key])) {
                $index[$key] = [
                    'name' => $entry,
                    'size' => (int) (@filesize($full) ?: 0),
                    'mtime' => (int) (@filemtime($full) ?: 0),
                ];
            }
        }

        return $index;
    }

    private function exportKertasKerjaToJsonl(string $mdbPath, string $outputPath): void
    {
        $script = <<<'PS1'
$ErrorActionPreference = 'Stop'
$MdbPath = $env:MJKP_MDB_PATH
$OutPath = $env:MJKP_OUT_PATH
$providers = @('Microsoft.ACE.OLEDB.16.0', 'Microsoft.ACE.OLEDB.12.0', 'Microsoft.Jet.OLEDB.4.0')
$conn = $null
foreach ($p in $providers) {
    try {
        $c = New-Object System.Data.OleDb.OleDbConnection("Provider=$p;Data Source=$MdbPath;Persist Security Info=False;")
        $c.Open()
        $conn = $c
        break
    } catch {}
}
if ($null -eq $conn) {
    throw "Tidak dapat membuka sambungan OLEDB untuk $MdbPath"
}
try {
    $cmd = $conn.CreateCommand()
    $cmd.CommandText = 'SELECT * FROM [Kertas_kerja] ORDER BY ID ASC'
    $reader = $cmd.ExecuteReader()
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    $writer = New-Object System.IO.StreamWriter($OutPath, $false, $utf8NoBom)
    try {
        $fieldCount = $reader.FieldCount
        $names = New-Object string[] $fieldCount
        for ($i = 0; $i -lt $fieldCount; $i++) {
            $names[$i] = $reader.GetName($i)
        }
        while ($reader.Read()) {
            $obj = [ordered]@{}
            for ($i = 0; $i -lt $fieldCount; $i++) {
                $val = $reader.GetValue($i)
                if ($val -is [System.DBNull]) {
                    $obj[$names[$i]] = $null
                } else {
                    $obj[$names[$i]] = $val
                }
            }
            $writer.WriteLine(($obj | ConvertTo-Json -Compress -Depth 3))
        }
    } finally {
        $writer.Close()
        $reader.Close()
    }
} finally {
    $conn.Close()
}
PS1;

        $process = new Process(
            ['powershell', '-NoProfile', '-NonInteractive', '-Command', $script],
            null,
            ['MJKP_MDB_PATH' => $mdbPath, 'MJKP_OUT_PATH' => $outputPath],
        );
        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Gagal membaca jadual Kertas_kerja daripada MDB: '.trim($process->getErrorOutput() ?: $process->getOutput()));
        }
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function readJsonlRows(string $jsonlPath): \Generator
    {
        $handle = fopen($jsonlPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Gagal membuka fail eksport sementara: {$jsonlPath}");
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    yield $decoded;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normaliseRow(array $row): array
    {
        $normalised = [];
        foreach ($row as $key => $value) {
            $normalised[$key] = is_string($value) ? trim($value) : $value;
        }

        return $normalised;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isRowEmpty(array $row): bool
    {
        foreach ($row as $key => $value) {
            if (in_array($key, ['ID', 'no_susun', 'MapGuideKey'], true)) {
                continue;
            }
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function cleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function parseFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private function resolveYear(mixed $rawYear): int
    {
        $year = is_numeric($rawYear) ? (int) $rawYear : 0;

        return ($year >= 1990 && $year <= 2100) ? $year : 2006;
    }

    private function resolveMonth(mixed $rawMonth): int
    {
        $month = is_numeric($rawMonth) ? (int) $rawMonth : 0;

        return ($month >= 1 && $month <= 12) ? $month : 1;
    }

    /**
     * @return array{0: ApplicationStage, 1: ApplicationStatus}
     */
    private function resolveStageAndStatus(?string $statusCode): array
    {
        return match ($statusCode) {
            '1', '2' => [ApplicationStage::ApprovalIssued, ApplicationStatus::Approved],
            '3' => [ApplicationStage::CommitteeMeeting, ApplicationStatus::ReturnedForAmendment],
            '4' => [ApplicationStage::Decision, ApplicationStatus::Rejected],
            default => [ApplicationStage::PlanningAssessment, ApplicationStatus::InReview],
        };
    }

    private function resolvePermissionCategory(?string $kategori, string $title): string
    {
        if ($kategori === 'Taman') {
            return 'Penamaan Taman dan Jalan';
        }
        if ($kategori === 'Bantahan') {
            return 'Bantahan Awam';
        }
        if (stripos($title, 'pindaan') !== false) {
            return 'Pindaan';
        }

        return 'Pembangunan Baharu';
    }

    private function resolvePermissionType(?string $kategori, ?string $statusCode): string
    {
        $decision = match ($statusCode) {
            '1' => 'Lulus Dengan Syarat Tambahan',
            '2' => 'Lulus Dengan Syarat Teknikal',
            '3' => 'Tangguh',
            '4' => 'Tolak',
            default => 'Dalam Semakan',
        };

        $prefix = match ($kategori) {
            'Taman' => 'Cadangan Nama Taman / Jalan',
            'Bantahan' => 'Pendengaran Bantahan',
            default => 'Kebenaran Merancang (OSC)',
        };

        return Str::limit("{$prefix} · {$decision}", 100, '');
    }

    private function inferProposedLandUse(?string $kategori, string $title): string
    {
        if ($kategori === 'Taman') {
            return 'Penamaan Taman / Jalan';
        }

        $lower = mb_strtolower($title);
        if (str_contains($lower, 'bercampur')) {
            return 'Pembangunan Bercampur';
        }
        if (str_contains($lower, 'kilang') || str_contains($lower, 'industri') || str_contains($lower, 'perindustrian') || str_contains($lower, 'gudang')) {
            return 'Perindustrian';
        }
        if (str_contains($lower, 'kedai') || str_contains($lower, 'pejabat') || str_contains($lower, 'komersial') || str_contains($lower, 'perniagaan') || str_contains($lower, 'hotel') || str_contains($lower, 'stesen minyak') || str_contains($lower, 'pasaraya')) {
            return 'Perniagaan dan Komersial';
        }
        if (str_contains($lower, 'rumah') || str_contains($lower, 'perumahan') || str_contains($lower, 'pangsapuri') || str_contains($lower, 'kondominium') || str_contains($lower, 'apartmen') || str_contains($lower, 'kediaman')) {
            return 'Perumahan';
        }
        if (str_contains($lower, 'sekolah') || str_contains($lower, 'masjid') || str_contains($lower, 'surau') || str_contains($lower, 'kuil') || str_contains($lower, 'gereja') || str_contains($lower, 'tokong') || str_contains($lower, 'dewan') || str_contains($lower, 'klinik') || str_contains($lower, 'hospital')) {
            return 'Institusi dan Kemudahan Masyarakat';
        }

        return 'Mengikut Kertas Kerja MJKP';
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function extractUnitsAndStoreys(string $title): array
    {
        $units = null;
        if (preg_match_all('/\b(\d{1,5})\s*unit\b/iu', $title, $unitMatches)) {
            $sum = array_sum(array_map('intval', $unitMatches[1]));
            if ($sum > 0 && $sum <= 100000) {
                $units = $sum;
            }
        }

        $storeys = null;
        if (preg_match_all('/\b(\d{1,3})\s*tingkat\b/iu', $title, $storeyMatches)) {
            $max = max(array_map('intval', $storeyMatches[1]));
            if ($max > 0 && $max <= 200) {
                $storeys = $max;
            }
        }

        return [$units, $storeys];
    }

    private function buildPlanningStandards(?string $keluasan, ?string $statusKini): ?string
    {
        $parts = [];
        if ($keluasan !== null) {
            $parts[] = "Keluasan tapak: {$keluasan}";
        }
        if ($statusKini === '1') {
            $parts[] = 'Status syarat: Syarat Telah Ditunai';
        } elseif ($statusKini === '2') {
            $parts[] = 'Status syarat: Syarat Belum Ditunai';
        } elseif ($statusKini !== null && $statusKini !== '-') {
            $parts[] = "Pemohon / Pemaju: {$statusKini}";
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    private function buildDescription(
        int $mjkpId,
        ?string $kategori,
        ?string $rujukan,
        ?string $noFail,
        ?string $keluasan,
    ): string {
        $parts = ["Rekod Kertas Kerja MJKP #{$mjkpId}"];
        if ($kategori !== null) {
            $parts[] = "Kategori: {$kategori}";
        }
        if ($rujukan !== null) {
            $parts[] = "No. Rujukan: {$rujukan}";
        }
        if ($noFail !== null && $noFail !== $rujukan) {
            $parts[] = "No. Fail: {$noFail}";
        }
        if ($keluasan !== null) {
            $parts[] = "Keluasan: {$keluasan}";
        }

        return implode(' · ', $parts);
    }

    private function resolveDistrict(?string $daerahCode, string $title): string
    {
        return match ($daerahCode) {
            '01' => 'Seberang Perai Tengah',
            '02' => 'Seberang Perai Utara',
            '03' => 'Seberang Perai Selatan',
            default => str_contains(mb_strtolower($title), 'utara') || str_contains(mb_strtolower($title), 'spu')
                ? 'Seberang Perai Utara'
                : (str_contains(mb_strtolower($title), 'selatan') || str_contains(mb_strtolower($title), 'sps')
                    ? 'Seberang Perai Selatan'
                    : 'Seberang Perai Tengah'),
        };
    }

    private function resolveMukim(?string $mukimCode, ?string $seksyenCode, string $title, string $district): string
    {
        if ($mukimCode !== null && $mukimCode !== '-' && $mukimCode !== '00') {
            $clean = ltrim($mukimCode, '0');

            return 'Mukim '.($clean !== '' ? $clean : $mukimCode);
        }

        if (preg_match('/\b(?:mukim|mk\.?)\s*([0-9]{1,2}[a-z]?)\b/iu', $title, $m)) {
            return 'Mukim '.strtoupper($m[1]);
        }

        if ($seksyenCode !== null && $seksyenCode !== '-' && $seksyenCode !== '000') {
            $clean = ltrim($seksyenCode, '0');

            return 'Seksyen '.($clean !== '' ? $clean : $seksyenCode);
        }

        if (preg_match('/\b(?:seksyen|sek\.?)\s*([0-9]{1,2}[a-z]?)\b/iu', $title, $m)) {
            return 'Seksyen '.strtoupper($m[1]);
        }

        return $district;
    }

    /**
     * @return array{0: float|null, 1: string}
     */
    private function parseArea(?string $keluasan): array
    {
        if ($keluasan === null) {
            return [null, 'hectare'];
        }

        if (preg_match('/([0-9]+(?:,[0-9]{3})*(?:\.[0-9]+)?)\s*(hektar|ha|ekar|acre|mp|m2|meter\s*persegi)/iu', $keluasan, $m)) {
            $val = (float) str_replace(',', '', $m[1]);
            $unitRaw = strtolower($m[2]);

            if ($val <= 0 || $val > 99999999) {
                return [null, 'hectare'];
            }

            if (in_array($unitRaw, ['ekar', 'acre'], true)) {
                return [round($val * 0.40468564224, 4), 'hectare'];
            }

            if (in_array($unitRaw, ['hektar', 'ha'], true)) {
                return [round($val, 4), 'hectare'];
            }

            return [round($val, 4), 'sqm'];
        }

        return [null, 'hectare'];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function extractLotFromTitle(string $title, int $mjkpId): array
    {
        if (preg_match('/\b(Lot|PT|Plot)\s+([0-9A-Za-z\/\-,\s&]+?)(?=\s+(?:Mukim|Mk\b|Seksyen|Sek\b|Seberang|Di\s+Atas|Dalam|Jalan|,|\.|\())/iu', $title, $m)) {
            $type = ucfirst(strtolower($m[1]));
            $number = trim($m[2], ' ,.-');
            if ($number !== '') {
                return [$type, Str::limit($type.' '.$number, 100, '')];
            }
        }

        if (preg_match('/\b(Lot|PT)\s*([0-9]{1,8})\b/iu', $title, $m)) {
            $type = strtoupper($m[1]) === 'PT' ? 'PT' : 'Lot';

            return [$type, "{$type} {$m[2]}"];
        }

        return ['Lot', "Rekod MJKP #{$mjkpId}"];
    }

    private function mimeTypeForExtension(string $ext): string
    {
        return match ($ext) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'tif', 'tiff' => 'image/tiff',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
            default => 'application/octet-stream',
        };
    }
}
