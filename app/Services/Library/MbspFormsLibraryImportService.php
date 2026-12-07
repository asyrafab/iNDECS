<?php

declare(strict_types=1);

namespace App\Services\Library;

use App\Jobs\IndexLibraryVersion;
use App\Models\ApplicationType;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\LibraryDocument;
use App\Models\LibraryDocumentVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Imports curated official MBSP development-control forms, checklists, guidelines,
 * standards, flowcharts, and fee schedules from docs/mbsp-forms/manifest.json into
 * the Department Library (ADR-362 & ADR-369).
 *
 * Invariants:
 *  - PDF-only (skips .xls spreadsheets such as MARRIS / JP 14 templates).
 *  - Visibility is 'public' ('Awam') as official public MBSP website documents,
 *    making them downloadable on Portal Awam by application type and searchable
 *    by staff, AIRS, and AMIRA.
 *  - Idempotent: checks deterministic version marker and (department_id, title),
 *    never mutating or deleting rows in core.library_document_versions.
 */
final class MbspFormsLibraryImportService
{
    private const DOC_TYPE_MAP = [
        '01-borang-permohonan' => 'borang_permohonan',
        '02-senarai-semak' => 'senarai_semak',
        '03-garis-panduan-dan-syarat' => 'garis_panduan',
        '04-piawaian-dan-rekabentuk' => 'piawaian',
        '05-carta-alir' => 'carta_alir',
        '06-fi-bayaran-dan-cagaran' => 'fi_bayaran',
        '07-contoh-dan-set-lengkap' => 'contoh',
    ];

    private const FOLDER_TO_DEPARTMENT = [
        'perancang' => 'JPBD',
        'bangunan' => 'JBANG',
        'kejuruteraan' => 'JKEJ',
        'landskap' => 'JLAND',
    ];

    /**
     * @return array{
     *     manifest_total: int,
     *     skipped_non_pdf: int,
     *     documents_created: int,
     *     skipped_existing: int,
     *     versions_indexed: int,
     *     dept_jpbd: int,
     *     dept_jbang: int,
     *     dept_jkej: int,
     *     dept_jland: int
     * }
     */
    public function import(?string $baseDir = null, bool $indexNow = false): array
    {
        $dir = rtrim($baseDir ?? base_path('docs/mbsp-forms'), '/\\');
        $manifestPath = $dir.DIRECTORY_SEPARATOR.'manifest.json';

        if (! is_file($manifestPath)) {
            throw new RuntimeException("Fail manifest borang MBSP tidak dijumpai: {$manifestPath}");
        }

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode((string) file_get_contents($manifestPath), true);
        $entries = is_array($payload['documents'] ?? null) ? $payload['documents'] : null;
        if ($entries === null) {
            throw new RuntimeException("Format manifest tidak sah: {$manifestPath}");
        }

        $validDepartments = Department::query()->pluck('id')->flip()->all();
        $validAppTypes = ApplicationType::query()->pluck('id')->flip()->all();
        $actorsByDept = [];

        $stats = [
            'manifest_total' => count($entries),
            'skipped_non_pdf' => 0,
            'documents_created' => 0,
            'skipped_existing' => 0,
            'versions_indexed' => 0,
            'dept_jpbd' => 0,
            'dept_jbang' => 0,
            'dept_jkej' => 0,
            'dept_jland' => 0,
        ];

        foreach ($entries as $row) {
            if (! is_array($row)) {
                continue;
            }

            $relPath = trim((string) ($row['rel_path'] ?? ''));
            $formalFilename = trim((string) ($row['formal_filename'] ?? basename($relPath)));
            if ($relPath === '' || ! str_ends_with(strtolower($formalFilename), '.pdf')) {
                $stats['skipped_non_pdf']++;

                continue;
            }

            $sourcePath = $dir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relPath);
            if (! is_file($sourcePath)) {
                throw new RuntimeException("Fail PDF sumber tidak dijumpai: {$sourcePath}");
            }

            $pdfBytes = (string) file_get_contents($sourcePath);
            if (! str_starts_with($pdfBytes, '%PDF') || strlen($pdfBytes) > LibraryService::MAX_KB * 1024) {
                $stats['skipped_non_pdf']++;

                continue;
            }

            $appCodeRaw = trim((string) ($row['app_code'] ?? ''));
            $deptFolder = trim((string) ($row['department_folder'] ?? ''));
            $deptId = $this->resolveDepartmentId($deptFolder, $appCodeRaw, $formalFilename, $validDepartments);
            $category = self::DOC_TYPE_MAP[(string) ($row['document_type'] ?? '')] ?? 'lain';
            $appTypeIds = $this->resolveApplicationTypes($deptId, $appCodeRaw, $formalFilename, $validAppTypes);

            $rawTitle = trim((string) ($row['title'] ?? pathinfo($formalFilename, PATHINFO_FILENAME)));
            $title = $this->formatDisplayTitle($deptFolder, $rawTitle, $formalFilename);

            $sha256 = hash('sha256', $pdfBytes);
            $marker = mb_substr('[MBSP-BORANG:'.substr($sha256, 0, 16)."|{$formalFilename}]", 0, 250);

            $existingVersion = LibraryDocumentVersion::query()->where('notes', $marker)->first();
            $existingDoc = $existingVersion?->document
                ?? LibraryDocument::query()->where('department_id', $deptId)->where('title', $title)->first();

            if ($existingDoc !== null) {
                $version = $existingVersion ?? $existingDoc->currentVersion();
                if ($version !== null && ! Storage::disk('local')->exists($version->path)) {
                    Storage::disk('local')->put($version->path, $pdfBytes);
                }
                $existingDoc->applicationTypes()->syncWithoutDetaching($appTypeIds);
                if ($indexNow && $version !== null && ! DB::table('core.library_chunks')->where('version_id', $version->id)->exists()) {
                    (new IndexLibraryVersion($version->id))->handle();
                    $stats['versions_indexed']++;
                }
                $stats['skipped_existing']++;
                $this->incrementDeptCounter($stats, $existingDoc->department_id);

                continue;
            }

            $actor = $actorsByDept[$deptId] ??= $this->resolveDepartmentActor($deptId);
            $docId = (string) Str::ulid();
            $storagePath = "library/{$deptId}/{$docId}/v1.pdf";

            if (! Storage::disk('local')->put($storagePath, $pdfBytes)) {
                throw new RuntimeException("Gagal menyimpan PDF perpustakaan ke storan tempatan: {$storagePath}");
            }

            $sourceUrl = trim((string) ($row['url'] ?? ''));
            $docTypeLabel = trim((string) ($row['document_type_label'] ?? LibraryDocument::CATEGORIES[$category] ?? ''));
            $description = mb_substr(implode(' | ', array_filter([
                $docTypeLabel !== '' ? "Jenis: {$docTypeLabel}" : null,
                $appCodeRaw !== '' ? "Skop: {$appCodeRaw}" : null,
                "Fail rasmi: {$formalFilename}",
                $sourceUrl !== '' ? "Sumber rasmi MBSP: {$sourceUrl}" : null,
            ])), 0, 2000);

            try {
                $versionId = DB::transaction(function () use (
                    $docId,
                    $deptId,
                    $title,
                    $category,
                    $description,
                    $actor,
                    $appTypeIds,
                    $formalFilename,
                    $storagePath,
                    $pdfBytes,
                    $sha256,
                    $marker
                ): int {
                    $document = new LibraryDocument;
                    $document->forceFill([
                        'id' => $docId,
                        'department_id' => $deptId,
                        'title' => $title,
                        'category' => $category,
                        'description' => $description,
                        'visibility' => 'public',
                        'status' => 'active',
                        'current_version' => 1,
                        'created_by' => $actor->id,
                    ])->save();

                    $document->applicationTypes()->sync($appTypeIds);

                    $version = new LibraryDocumentVersion;
                    $version->forceFill([
                        'document_id' => $document->id,
                        'version' => 1,
                        'original_name' => mb_substr($formalFilename, 0, 255),
                        'path' => $storagePath,
                        'size_bytes' => strlen($pdfBytes),
                        'sha256' => $sha256,
                        'notes' => $marker,
                        'uploaded_by' => $actor->id,
                        'created_at' => now(),
                    ])->save();

                    AuditLog::query()->create([
                        'auditable_type' => LibraryDocument::class,
                        'auditable_id' => $document->id,
                        'event' => 'library_document_created',
                        'actor_id' => $actor->id,
                        'before_values' => null,
                        'after_values' => [
                            'title' => $title,
                            'category' => $category,
                            'visibility' => 'public',
                            'current_version' => 1,
                            'application_type_ids' => $appTypeIds,
                            'formal_filename' => $formalFilename,
                        ],
                    ]);

                    if (! app()->runningUnitTests()) {
                        IndexLibraryVersion::dispatch($version->id)->afterCommit();
                    }

                    return (int) $version->id;
                });
            } catch (Throwable $e) {
                Storage::disk('local')->delete($storagePath);
                throw $e;
            }

            if ($indexNow) {
                (new IndexLibraryVersion($versionId))->handle();
                $stats['versions_indexed']++;
            }

            $stats['documents_created']++;
            $this->incrementDeptCounter($stats, $deptId);
        }

        return $stats;
    }

    /**
     * @param  array<string, int>  $validDepartments
     */
    private function resolveDepartmentId(string $deptFolder, string $appCodeRaw, string $formalFilename, array $validDepartments): string
    {
        if (isset(self::FOLDER_TO_DEPARTMENT[$deptFolder], $validDepartments[self::FOLDER_TO_DEPARTMENT[$deptFolder]])) {
            return self::FOLDER_TO_DEPARTMENT[$deptFolder];
        }

        // Route OSC documents to their primary owning department in core.departments
        $tokens = array_map('trim', explode('/', strtoupper($appCodeRaw)));
        if (in_array('PKT', $tokens, true) || in_array('PKP', $tokens, true) || in_array('LJUP', $tokens, true)) {
            return isset($validDepartments['JKEJ']) ? 'JKEJ' : 'JPBD';
        }
        if (in_array('PL', $tokens, true)) {
            return isset($validDepartments['JLAND']) ? 'JLAND' : 'JPBD';
        }
        if (in_array('PKM', $tokens, true) && ! str_contains($formalFilename, 'Audit-Aksesibiliti')) {
            return 'JPBD';
        }
        if (in_array('PB', $tokens, true) || in_array('CCC', $tokens, true) || in_array('TEL', $tokens, true)) {
            return isset($validDepartments['JBANG']) ? 'JBANG' : 'JPBD';
        }

        return 'JPBD';
    }

    /**
     * @param  array<string, int>  $validAppTypes
     * @return list<string>
     */
    private function resolveApplicationTypes(string $deptId, string $appCodeRaw, string $formalFilename, array $validAppTypes): array
    {
        $tokens = array_filter(array_map('trim', explode('/', strtoupper($appCodeRaw))));
        $mapped = [];

        foreach ($tokens as $token) {
            if (isset($validAppTypes[$token])) {
                $mapped[] = $token;

                continue;
            }
            match ($token) {
                'CCC' => array_push($mapped, 'PB', 'PBK'),
                'SKM' => $mapped[] = 'PB',
                'LIUP' => array_push($mapped, 'LJUP', 'PKP'),
                'SSP' => $mapped[] = 'TEL',
                default => null,
            };
        }

        if ($mapped === []) {
            if (str_contains($formalFilename, 'MBSP-JBANG-UMUM-')) {
                $mapped = ['PB', 'PBK', 'PBS', 'PMT', 'TEL'];
            } elseif (str_contains($formalFilename, 'MBSP-JKEJ-UMUM-')) {
                $mapped = ['PKT', 'PKP', 'LJUP'];
            } else {
                $mapped = match ($deptId) {
                    'JPBD' => ['PKM'],
                    'JBANG' => ['PB'],
                    'JKEJ' => ['PKT', 'PKP'],
                    'JLAND' => ['PL'],
                    default => [],
                };
            }
        }

        return array_values(array_unique(array_filter(
            $mapped,
            static fn (string $id): bool => isset($validAppTypes[$id]),
        )));
    }

    private function formatDisplayTitle(string $deptFolder, string $rawTitle, string $formalFilename): string
    {
        $prefix = $deptFolder === 'osc' && ! str_contains(strtoupper($rawTitle), 'OSC') ? '[OSC] ' : '';

        // Disambiguate generic titles such as "Carta Alir Permohonan" using context if needed
        return mb_substr($prefix.$rawTitle, 0, 255);
    }

    private function resolveDepartmentActor(string $departmentId): User
    {
        $existing = User::query()
            ->where('account_type', 'staff')
            ->where('is_active', true)
            ->where('department_id', $departmentId)
            ->where('role', 'penolong_pengarah')
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $slug = strtolower($departmentId);
        $email = "arkib.{$slug}@mbsp.gov.my";
        $actor = User::query()->where('email', $email)->first();
        if ($actor !== null) {
            return $actor;
        }

        $created = new User;
        $created->forceFill([
            'name' => "Penolong Pengarah Arkib ({$departmentId})",
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'account_type' => 'staff',
            'department_id' => $departmentId,
            'role' => 'penolong_pengarah',
            'is_active' => true,
            'has_password' => false,
        ])->save();

        return $created;
    }

    /**
     * @param  array<string, int>  $stats
     */
    private function incrementDeptCounter(array &$stats, string $deptId): void
    {
        $key = 'dept_'.strtolower($deptId);
        if (array_key_exists($key, $stats)) {
            $stats[$key]++;
        }
    }
}
