<?php

declare(strict_types=1);

namespace App\Services\Osc;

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

/**
 * Phase 5: Imports curated E-Surat State EXCO (Potongan Minit MMK / Kertas MMK)
 * and Majlis Penuh / Council development-control policies, guidelines, standards,
 * and by-laws into the Department Library (ADR-362 & ADR-369).
 *
 * Security & Immutability Invariants:
 *  - Every imported policy is stored strictly with visibility = 'internal' ('Dalaman')
 *    so external public portal searches (LibraryRetriever) never leak MMK extracts,
 *    while MBSP officers, AIRS, and staff reference scopes (LibraryDocument::forReference)
 *    have full PDF and chunked full-text access.
 *  - Respects the PostgreSQL append-only trigger on core.library_document_versions:
 *    never updates or deletes existing version rows on re-run.
 */
final class OscPhase5PolicyLibraryService
{
    /**
     * @return array{
     *     policies_processed: int,
     *     documents_created: int,
     *     skipped_existing: int,
     *     versions_created: int,
     *     chunks_indexed: int,
     *     dept_jpbd: int,
     *     dept_jbang: int,
     *     dept_jkej: int,
     *     dept_jland: int
     * }
     */
    public function importPolicies(?string $baseDir = null): array
    {
        $dir = $baseDir ?? base_path('output/policy-library');
        $jsonlPath = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'phase5_policies.jsonl';

        if (! is_file($jsonlPath)) {
            throw new RuntimeException("Fail indeks dasar Fasa 5 tidak dijumpai: {$jsonlPath}");
        }

        $validDepartments = Department::query()->pluck('id')->flip()->all();
        $validAppTypes = ApplicationType::query()->pluck('id')->flip()->all();
        $actorsByDept = [];

        $stats = [
            'policies_processed' => 0,
            'documents_created' => 0,
            'skipped_existing' => 0,
            'versions_created' => 0,
            'chunks_indexed' => 0,
            'dept_jpbd' => 0,
            'dept_jbang' => 0,
            'dept_jkej' => 0,
            'dept_jland' => 0,
        ];

        $handle = fopen($jsonlPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Gagal membuka fail JSONL: {$jsonlPath}");
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }

                /** @var array<string, mixed>|null $row */
                $row = json_decode($trimmed, true);
                if (! is_array($row)) {
                    continue;
                }

                $deptId = strtoupper(trim((string) ($row['department_id'] ?? 'JPBD')));
                if (! isset($validDepartments[$deptId])) {
                    $deptId = 'JPBD';
                }

                $category = trim((string) ($row['category'] ?? 'garis_panduan'));
                if (! array_key_exists($category, LibraryDocument::CATEGORIES)) {
                    $category = 'lain';
                }

                $title = mb_substr(trim((string) ($row['title'] ?? '')), 0, 255);
                if ($title === '') {
                    continue;
                }

                $sourceId = trim((string) ($row['source_id'] ?? ''));
                $canonicalKey = trim((string) ($row['canonical_key'] ?? md5($deptId.'|'.$title)));
                $marker = mb_substr("[ESURAT:{$sourceId}|{$canonicalKey}]", 0, 250);

                $pdfSourcePath = $this->resolvePdfPath($dir, (string) ($row['pdf_rel_path'] ?? ''));
                if ($pdfSourcePath === null || ! is_file($pdfSourcePath)) {
                    continue;
                }

                $stats['policies_processed']++;

                /** @var list<string> $appTypeIds */
                $appTypeIds = array_values(array_unique(array_filter(
                    array_map('strval', is_array($row['application_types'] ?? null) ? $row['application_types'] : []),
                    static fn (string $id): bool => isset($validAppTypes[$id]),
                )));

                /** @var list<string> $pages */
                $pages = array_values(array_map('strval', is_array($row['pages'] ?? null) ? $row['pages'] : []));

                // Idempotency check (never mutate core.library_document_versions)
                $existingVersion = LibraryDocumentVersion::query()
                    ->where('notes', $marker)
                    ->first();

                $existingDoc = $existingVersion?->document
                    ?? LibraryDocument::query()
                        ->where('department_id', $deptId)
                        ->where('title', $title)
                        ->first();

                if ($existingDoc !== null) {
                    $version = $existingVersion ?? $existingDoc->currentVersion();
                    if ($version !== null) {
                        if (! Storage::disk('local')->exists($version->path)) {
                            Storage::disk('local')->put($version->path, (string) file_get_contents($pdfSourcePath));
                        }
                        $existingDoc->applicationTypes()->syncWithoutDetaching($appTypeIds);
                        $hasChunks = DB::table('core.library_chunks')->where('version_id', $version->id)->exists();
                        if (! $hasChunks && $pages !== []) {
                            $stats['chunks_indexed'] += $this->insertChunks($version->id, $existingDoc->id, $pages);
                        }
                    }
                    $stats['skipped_existing']++;
                    $this->incrementDeptCounter($stats, $existingDoc->department_id);

                    continue;
                }

                $actor = $actorsByDept[$deptId] ??= $this->resolveDepartmentActor($deptId);
                $docId = (string) Str::ulid();
                $storagePath = "library/{$deptId}/{$docId}/v1.pdf";
                $pdfBytes = (string) file_get_contents($pdfSourcePath);

                if (! Storage::disk('local')->put($storagePath, $pdfBytes)) {
                    throw new RuntimeException("Gagal menyimpan PDF perpustakaan ke storan tempatan: {$storagePath}");
                }

                $description = $this->buildDescription($row);
                $originalName = mb_substr(trim((string) ($row['original_name'] ?? "{$sourceId}.pdf")), 0, 255);
                $sizeBytes = strlen($pdfBytes);
                $sha256 = hash('sha256', $pdfBytes);

                try {
                    $chunkCount = DB::transaction(function () use (
                        $docId,
                        $deptId,
                        $title,
                        $category,
                        $description,
                        $actor,
                        $appTypeIds,
                        $originalName,
                        $storagePath,
                        $sizeBytes,
                        $sha256,
                        $marker,
                        $sourceId,
                        $pages
                    ): int {
                        $document = new LibraryDocument;
                        $document->forceFill([
                            'id' => $docId,
                            'department_id' => $deptId,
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
                            'original_name' => $originalName,
                            'path' => $storagePath,
                            'size_bytes' => $sizeBytes,
                            'sha256' => $sha256,
                            'notes' => $marker,
                            'uploaded_by' => $actor->id,
                            'created_at' => now(),
                        ])->save();

                        $insertedChunks = $this->insertChunks($version->id, $document->id, $pages);

                        AuditLog::query()->create([
                            'auditable_type' => LibraryDocument::class,
                            'auditable_id' => $document->id,
                            'event' => 'library_document_imported',
                            'actor_id' => $actor->id,
                            'before_values' => null,
                            'after_values' => [
                                'source_id' => $sourceId,
                                'department_id' => $deptId,
                                'title' => $title,
                                'category' => $category,
                                'visibility' => 'internal',
                                'current_version' => 1,
                                'application_type_ids' => $appTypeIds,
                                'chunks_indexed' => $insertedChunks,
                            ],
                        ]);

                        return $insertedChunks;
                    });
                } catch (\Throwable $e) {
                    Storage::disk('local')->delete($storagePath);
                    throw $e;
                }

                $stats['documents_created']++;
                $stats['versions_created']++;
                $stats['chunks_indexed'] += $chunkCount;
                $this->incrementDeptCounter($stats, $deptId);
            }
        } finally {
            fclose($handle);
        }

        return $stats;
    }

    /**
     * Staff-side full-text search across active public + internal library chunks
     * for a department (and optional application type), mirroring LibraryRetriever
     * while authorized strictly for internal officer/AIRS reference.
     *
     * @return list<array{library_document_id: string, version: int, page: int, title: string, category: string, visibility: string, excerpt: string}>
     */
    public function searchStaffReference(
        string $departmentId,
        string $question,
        ?string $applicationTypeId = null,
        int $limit = 5
    ): array {
        $stopwords = array_flip(config('amira.stopwords', []));
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $terms = array_slice(array_values(array_unique(array_filter(
            $words,
            static fn (string $w): bool => mb_strlen($w) >= 3 && ! isset($stopwords[$w]),
        ))), 0, 12);

        if ($terms === [] || $limit < 1) {
            return [];
        }

        $typeClause = $applicationTypeId !== null
            ? 'AND (EXISTS (SELECT 1 FROM core.library_document_application_types t WHERE t.document_id = d.id AND t.application_type_id = ?) OR NOT EXISTS (SELECT 1 FROM core.library_document_application_types t2 WHERE t2.document_id = d.id))'
            : '';

        $bindings = [implode(' | ', $terms), $departmentId];
        if ($applicationTypeId !== null) {
            $bindings[] = $applicationTypeId;
        }
        $bindings[] = $limit;

        $rows = DB::select(<<<SQL
            SELECT c.document_id, c.page, c.body, d.title, d.category, d.visibility, d.current_version, ts_rank(c.tsv, q) AS rank
            FROM core.library_chunks c
            JOIN core.library_document_versions v ON v.id = c.version_id
            JOIN core.library_documents d ON d.id = c.document_id
            CROSS JOIN to_tsquery('simple', ?) q
            WHERE c.tsv @@ q
              AND d.department_id = ?
              AND d.status = 'active'
              AND v.version = d.current_version
              {$typeClause}
            ORDER BY rank DESC, c.id
            LIMIT ?
            SQL, $bindings);

        $maxExcerpt = (int) config('amira.excerpt_chars', 1200);

        return array_values(array_map(static fn (object $r): array => [
            'library_document_id' => (string) $r->document_id,
            'version' => (int) $r->current_version,
            'page' => (int) $r->page,
            'title' => (string) $r->title,
            'category' => (string) $r->category,
            'visibility' => (string) $r->visibility,
            'excerpt' => mb_substr(trim((string) $r->body), 0, $maxExcerpt),
        ], $rows));
    }

    /**
     * @param  list<string>  $pages
     */
    private function insertChunks(int $versionId, string $documentId, array $pages): int
    {
        $rows = [];
        foreach ($pages as $pageIndex => $rawPage) {
            $cleanPage = mb_scrub($rawPage, 'UTF-8');
            foreach ($this->paragraphChunks($cleanPage) as $body) {
                if (count($rows) >= IndexLibraryVersion::MAX_CHUNKS) {
                    break 2;
                }
                $rows[] = [
                    'version_id' => $versionId,
                    'document_id' => $documentId,
                    'chunk_no' => count($rows) + 1,
                    'page' => $pageIndex + 1,
                    'body' => $body,
                ];
            }
        }

        DB::table('core.library_chunks')->where('version_id', $versionId)->delete();
        foreach (array_chunk($rows, 200) as $batch) {
            DB::table('core.library_chunks')->insert($batch);
        }

        return count($rows);
    }

    /**
     * @return list<string>
     */
    private function paragraphChunks(string $page): array
    {
        $chunks = [];
        $current = '';
        foreach (preg_split('/\n\s*\n/u', $page) ?: [] as $paragraph) {
            $paragraph = trim((string) preg_replace('/\s+/u', ' ', $paragraph));
            if ($paragraph === '') {
                continue;
            }
            foreach (mb_str_split($paragraph, IndexLibraryVersion::CHUNK_CHARS) as $piece) {
                if ($current !== '' && mb_strlen($current) + mb_strlen($piece) + 1 > IndexLibraryVersion::CHUNK_CHARS) {
                    $chunks[] = $current;
                    $current = '';
                }
                $current = $current === '' ? $piece : $current.' '.$piece;
            }
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    private function resolvePdfPath(string $baseDir, string $relPath): ?string
    {
        $trimmed = trim($relPath);
        if ($trimmed === '') {
            return null;
        }

        // Check relative to $baseDir/pdfs/<basename> first (for custom --dir in tests), then base_path($relPath)
        $localCandidate = rtrim($baseDir, '/\\').DIRECTORY_SEPARATOR.'pdfs'.DIRECTORY_SEPARATOR.basename($trimmed);
        if (is_file($localCandidate)) {
            return $localCandidate;
        }

        $repoCandidate = base_path($trimmed);
        if (is_file($repoCandidate)) {
            return $repoCandidate;
        }

        return is_file($trimmed) ? $trimmed : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function buildDescription(array $row): string
    {
        $parts = [];
        $committee = trim((string) ($row['committee'] ?? ''));
        if ($committee !== '') {
            $parts[] = "Sumber: {$committee}";
        }
        $meetingNo = trim((string) ($row['meeting_no'] ?? ''));
        if ($meetingNo !== '') {
            $parts[] = "Bil. Mesyuarat: {$meetingNo}";
        }
        $docDate = trim((string) ($row['doc_date'] ?? ''));
        if ($docDate !== '') {
            $parts[] = "Tarikh: {$docDate}";
        }
        $refNo = trim((string) ($row['reference_no'] ?? ''));
        if ($refNo !== '') {
            $parts[] = "Rujukan: {$refNo}";
        }
        $parts[] = 'Diarkibkan daripada pangkalan mesyuarat E-Surat MBSP (rujukan dalaman pegawai & AIRS).';

        return mb_substr(implode(' | ', $parts), 0, 2000);
    }

    private function resolveDepartmentActor(string $departmentId): User
    {
        $existing = User::query()
            ->where('account_type', 'staff')
            ->where('is_active', true)
            ->where('department_id', $departmentId)
            ->whereIn('role', ['penolong_pengarah', 'system_admin'])
            ->orderByRaw("CASE WHEN role = 'penolong_pengarah' THEN 0 ELSE 1 END")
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
            'name' => "Pentadbir Arkib Dasar ({$departmentId})",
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
