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
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Imports authoritative departmental reference PDFs collected from the Bengkel URS
 * Google Drive folder (tools/bengkel-urs/data/drive) into the Department Library (ADR-362).
 *
 * Security & Immutability Invariants:
 *  - Strictly excludes `04 Contoh Pelan dan Dokumen Permohonan` so real applicant/landowner
 *    submissions, land titles, and SSM records never enter the reference library.
 *  - Imports with visibility = 'internal' ('Dalaman') so internal circulars and memos are
 *    available to MBSP officers, AIRS, and AMIRA staff guidance without public leakage.
 *  - Deduplicates identical SHA-256 files per department (e.g. duplicate fee schedules across
 *    03 and 07 folders) and respects the append-only core.library_document_versions trigger.
 */
final class BengkelUrsLibraryImportService
{
    private const DEPARTMENT_FOLDERS = [
        '01 Jabatan Perancang Bandar' => 'JPBD',
        '02 Jabatan Bangunan' => 'JBANG',
        '03 Jabatan Kejuruteraan' => 'JKEJ',
        '04 Jabatan Landskap' => 'JLAND',
        '05 Unit OSC' => 'OSC',
    ];

    private const SECTION_CATEGORY_MAP = [
        '01 Borang dan Senarai Semak' => 'senarai_semak',
        '02 SOP dan Carta Alir Proses' => 'carta_alir',
        '03 Akta Dasar dan Garis Panduan' => 'garis_panduan',
        '05 Ulasan Teknikal Syarat dan Keputusan' => 'piawaian',
        '06 Templat Surat dan Laporan' => 'contoh',
        '07 Fi Bayaran dan Tempoh Proses' => 'fi_bayaran',
        '08 Keperluan Sistem dan Bahan Tambahan' => 'lain',
    ];

    private const EXCLUDED_SECTIONS = [
        '04 Contoh Pelan dan Dokumen Permohonan',
    ];

    /**
     * Curated clean titles, categories, and cross-department application type scopes
     * for known Bengkel URS reference uploads.
     *
     * @var array<string, array{title: string, category: string, app_types?: list<string>}>
     */
    private const CURATED_METADATA = [
        'A. GP - GARIS PANDUAN PIAWAIAN PERANCANGAN PERUMAHAN MBSP.pdf' => [
            'title' => 'Garis Panduan Piawaian Perancangan Perumahan MBSP',
            'category' => 'garis_panduan',
            'app_types' => ['PKM'],
        ],
        'Anjakan Bangunan Sokongan.pdf' => [
            'title' => 'Garis Panduan Binaan Struktur Sokongan Melepasi Garisan Bangunan (Pindaan 2022)',
            'category' => 'garis_panduan',
            'app_types' => ['PKM', 'PB'],
        ],
        'B. GP - GARIS PANDUAN PIAWAIAN PERANCANGAN PERNIAGAAN MBSP.pdf' => [
            'title' => 'Garis Panduan Piawaian Perancangan Perniagaan MBSP',
            'category' => 'garis_panduan',
            'app_types' => ['PKM'],
        ],
        'B2. GP - GARIS PANDUAN PERANCANGAN & PEMBANGUNAN PANGSAPURI PERKHIDMATAN DI KAWASAN MBSP (2024) (20240625).pdf' => [
            'title' => 'Garis Panduan Perancangan & Pembangunan Pangsapuri Perkhidmatan MBSP (2024)',
            'category' => 'garis_panduan',
            'app_types' => ['PKM'],
        ],
        'Bayaran Fee.pdf' => [
            'title' => 'Kaedah Fee Permohonan Kebenaran Merancang, Pelanjutan KM & Kerja Tanpa Kebenaran (JPN Bil. 1/2025)',
            'category' => 'fi_bayaran',
            'app_types' => ['PKM'],
        ],
        'Copy of Bayaran Fee.pdf' => [
            'title' => 'Kaedah Fee Permohonan Kebenaran Merancang, Pelanjutan KM & Kerja Tanpa Kebenaran (JPN Bil. 1/2025)',
            'category' => 'fi_bayaran',
            'app_types' => ['PKM'],
        ],
        'BUKU - GP Rumah MutiaraKu NPP - completed.pdf' => [
            'title' => 'Buku Garis Panduan Rumah MutiaraKu Negeri Pulau Pinang',
            'category' => 'garis_panduan',
            'app_types' => ['PKM'],
        ],
        'C. GP - GARIS PANDUAN PIAWAIAN PERANCANGAN INDUSTRI MBSP.pdf' => [
            'title' => 'Garis Panduan Piawaian Perancangan Industri MBSP',
            'category' => 'garis_panduan',
            'app_types' => ['PKM'],
        ],
        'F1. SURAT - GARIS PANDUAN PERANCANGAN PEMBINAAN PENGINAPAN PEKERJA DI NEGERI PULAU PINANG 2022.pdf' => [
            'title' => 'Surat Garis Panduan Perancangan Pembinaan Penginapan Pekerja Negeri Pulau Pinang (2022)',
            'category' => 'garis_panduan',
            'app_types' => ['PKM'],
        ],
        'MEMO - Kuatkuasa GP EVCB.pdf' => [
            'title' => 'Memo Kuatkuasa Garis Panduan Petak Pengecasan Kenderaan Elektrik (EVCB)',
            'category' => 'garis_panduan',
            'app_types' => ['PKM', 'PB', 'PMT'],
        ],
        'SURAT - Kajian Semula Dasar Rumah MutiaraKu NPP.pdf' => [
            'title' => 'Surat Kajian Semula Dasar Rumah MutiaraKu Negeri Pulau Pinang',
            'category' => 'garis_panduan',
            'app_types' => ['PKM'],
        ],
    ];

    /**
     * @return array{
     *     scanned_files: int,
     *     skipped_excluded_samples: int,
     *     skipped_non_pdf: int,
     *     skipped_duplicate_sha: int,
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
        $dir = rtrim($baseDir ?? base_path('tools/bengkel-urs/data/drive'), '/\\');
        if (! is_dir($dir)) {
            throw new RuntimeException("Direktori sumber Bengkel URS tidak dijumpai: {$dir}");
        }

        $validDepartments = Department::query()->pluck('id')->flip()->all();
        $validAppTypes = ApplicationType::query()->pluck('id')->flip()->all();
        $actorsByDept = [];
        $seenShasByDept = [];

        $stats = [
            'scanned_files' => 0,
            'skipped_excluded_samples' => 0,
            'skipped_non_pdf' => 0,
            'skipped_duplicate_sha' => 0,
            'documents_created' => 0,
            'skipped_existing' => 0,
            'versions_indexed' => 0,
            'dept_jpbd' => 0,
            'dept_jbang' => 0,
            'dept_jkej' => 0,
            'dept_jland' => 0,
        ];

        $candidates = $this->collectCandidateFiles($dir, $stats);

        foreach ($candidates as $candidate) {
            $pdfBytes = (string) file_get_contents($candidate['full_path']);
            if (! str_starts_with($pdfBytes, '%PDF') || strlen($pdfBytes) > LibraryService::MAX_KB * 1024) {
                $stats['skipped_non_pdf']++;

                continue;
            }

            $deptCode = $this->resolveDepartmentId($candidate['dept_key'], $validDepartments);
            $sha256 = hash('sha256', $pdfBytes);

            if (isset($seenShasByDept[$deptCode][$sha256])) {
                $stats['skipped_duplicate_sha']++;

                continue;
            }
            $seenShasByDept[$deptCode][$sha256] = true;

            $filename = $candidate['filename'];
            $curated = self::CURATED_METADATA[$filename] ?? null;
            $category = $curated['category'] ?? $this->inferCategory($candidate['section_folder'], $filename);
            if (! array_key_exists($category, LibraryDocument::CATEGORIES)) {
                $category = 'lain';
            }

            $rawTitle = $curated['title'] ?? $this->humanizeFilename($filename);
            $prefix = $candidate['dept_key'] === 'OSC' && ! str_contains(mb_strtoupper($rawTitle), 'OSC') ? '[OSC] ' : '';
            $title = mb_substr($prefix.$rawTitle, 0, 255);

            $appTypeIds = $this->resolveApplicationTypes($deptCode, $curated['app_types'] ?? null, $validAppTypes);
            $marker = mb_substr('[BENGKEL-URS:'.substr($sha256, 0, 16)."|{$filename}]", 0, 250);

            $existingVersion = LibraryDocumentVersion::query()
                ->where('notes', $marker)
                ->orWhere(function ($query) use ($sha256, $deptCode): void {
                    $query->where('sha256', $sha256)
                        ->whereHas('document', fn ($docQuery) => $docQuery->where('department_id', $deptCode));
                })
                ->first();

            $existingDoc = $existingVersion?->document
                ?? LibraryDocument::query()->where('department_id', $deptCode)->where('title', $title)->first();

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

            $actor = $actorsByDept[$deptCode] ??= $this->resolveDepartmentActor($deptCode);
            $docId = (string) Str::ulid();
            $storagePath = "library/{$deptCode}/{$docId}/v1.pdf";

            if (! Storage::disk('local')->put($storagePath, $pdfBytes)) {
                throw new RuntimeException("Gagal menyimpan PDF Bengkel URS ke storan tempatan: {$storagePath}");
            }

            $description = mb_substr(implode(' | ', array_filter([
                'Sumber: Pengumpulan Dokumen Rujukan Bengkel URS iNDECS',
                "Seksyen: {$candidate['section_folder']}",
                "Fail asal: {$filename}",
            ])), 0, 2000);

            try {
                $versionId = DB::transaction(function () use (
                    $docId,
                    $deptCode,
                    $title,
                    $category,
                    $description,
                    $actor,
                    $appTypeIds,
                    $filename,
                    $storagePath,
                    $pdfBytes,
                    $sha256,
                    $marker
                ): int {
                    $document = new LibraryDocument;
                    $document->forceFill([
                        'id' => $docId,
                        'department_id' => $deptCode,
                        'title' => $title,
                        'category' => $category,
                        'description' => $description,
                        'visibility' => 'internal',
                        'status' => 'active',
                        'current_version' => 1,
                        'created_by' => $actor->id,
                    ])->save();

                    $document->applicationTypes()->sync($appTypeIds);

                    $version = new LibraryDocumentVersion;
                    $version->forceFill([
                        'document_id' => $document->id,
                        'version' => 1,
                        'original_name' => mb_substr($filename, 0, 255),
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
                            'visibility' => 'internal',
                            'current_version' => 1,
                            'application_type_ids' => $appTypeIds,
                            'source' => 'bengkel_urs_drive',
                            'original_name' => $filename,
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
            $this->incrementDeptCounter($stats, $deptCode);
        }

        return $stats;
    }

    /**
     * @param  array<string, int>  $stats
     * @return list<array{full_path: string, rel_path: string, dept_key: string, section_folder: string, filename: string}>
     */
    private function collectCandidateFiles(string $baseDir, array &$stats): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $info */
        foreach ($iterator as $info) {
            if (! $info->isFile()) {
                continue;
            }
            $filename = $info->getFilename();
            if ($filename === 'manifest.json' || str_starts_with($filename, '.')) {
                continue;
            }

            $stats['scanned_files']++;
            $rel = ltrim(str_replace('\\', '/', substr($info->getPathname(), strlen($baseDir))), '/');
            $segments = explode('/', $rel);
            if (count($segments) < 3) {
                continue;
            }

            $deptFolder = $segments[0];
            $sectionFolder = $segments[1];
            if (! isset(self::DEPARTMENT_FOLDERS[$deptFolder])) {
                continue;
            }

            if (in_array($sectionFolder, self::EXCLUDED_SECTIONS, true)) {
                $stats['skipped_excluded_samples']++;

                continue;
            }

            if (! str_ends_with(strtolower($filename), '.pdf')) {
                $stats['skipped_non_pdf']++;

                continue;
            }

            $files[] = [
                'full_path' => $info->getPathname(),
                'rel_path' => $rel,
                'dept_key' => self::DEPARTMENT_FOLDERS[$deptFolder],
                'section_folder' => $sectionFolder,
                'filename' => $filename,
            ];
        }

        usort($files, static fn (array $a, array $b): int => strcmp($a['rel_path'], $b['rel_path']));

        return $files;
    }

    /**
     * @param  array<string, int>  $validDepartments
     */
    private function resolveDepartmentId(string $deptKey, array $validDepartments): string
    {
        if ($deptKey !== 'OSC' && isset($validDepartments[$deptKey])) {
            return $deptKey;
        }

        return 'JPBD';
    }

    private function inferCategory(string $sectionFolder, string $filename): string
    {
        $upper = mb_strtoupper($filename);
        if (str_contains($upper, 'FEE') || str_contains($upper, 'BAYARAN') || str_contains($upper, 'JADUAL FI')) {
            return 'fi_bayaran';
        }
        if ($sectionFolder === '01 Borang dan Senarai Semak' && str_contains($upper, 'BORANG')) {
            return 'borang_permohonan';
        }

        return self::SECTION_CATEGORY_MAP[$sectionFolder] ?? 'lain';
    }

    private function humanizeFilename(string $filename): string
    {
        $stem = pathinfo($filename, PATHINFO_FILENAME);
        $stem = (string) preg_replace('/^(Copy of\s+|[A-Z]\d*\.\s*)/i', '', $stem);

        return trim((string) preg_replace('/\s+/', ' ', str_replace('_', ' ', $stem)));
    }

    /**
     * @param  list<string>|null  $curatedAppTypes
     * @param  array<string, int>  $validAppTypes
     * @return list<string>
     */
    private function resolveApplicationTypes(string $deptId, ?array $curatedAppTypes, array $validAppTypes): array
    {
        $candidates = $curatedAppTypes ?? match ($deptId) {
            'JPBD' => ['PKM'],
            'JBANG' => ['PB', 'PBK', 'PBS', 'PMT', 'TEL'],
            'JKEJ' => ['PKT', 'PKP', 'LJUP'],
            'JLAND' => ['PL'],
            default => ['PKM'],
        };

        return array_values(array_unique(array_filter(
            $candidates,
            static fn (string $id): bool => isset($validAppTypes[$id]),
        )));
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
