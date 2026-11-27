<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use App\Models\DevelopmentCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class EsuratFileReconciliationService
{
    public const FIELDS = ['base_file_reference', 'file_department_code', 'file_series_code', 'file_serial_number', 'file_volume_code', 'plan_enclosure_no'];

    public function __construct(private FileDossierGroupingService $parser, private ApplicationSiteRelations $sites) {}

    public function protectedHash(Application $application): string
    {
        $values = $application->getAttributes();
        foreach ([...self::FIELDS, 'development_case_id', 'updated_at'] as $field) {
            unset($values[$field]);
        }
        ksort($values);

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    public function resolve(Application $application, array $facts, array $registry = []): array
    {
        $ownCodes = match ($application->responsible_department_id) {
            'JPBD' => ['70', '71'], 'JBANG' => ['40'], 'JKEJ' => ['50'], 'JLAND' => ['45'], default => [],
        };
        $candidates = [];
        $priorities = ['external' => 60, 'native_file' => 75, 'minute_department' => 90, 'import_department' => 100, 'oracle_file' => 110, 'header' => 70, 'owned_header' => 80, 'osc' => 10];
        foreach ($facts as $fact) {
            if (! isset($priorities[$fact['kind']])) {
                continue;
            }
            if ($fact['kind'] === 'header' && (! ($fact['source_container_unique'] ?? false)
                || ! ($fact['site_corroborated'] ?? false) || empty($fact['document_id']) || empty($fact['sha256']))) {
                continue;
            }
            $raw = $fact['raw'];
            if ($fact['kind'] === 'owned_header' && (! ($fact['source_container_unique'] ?? false)
                || ! ($fact['subject_corroborated'] ?? false) || empty($fact['document_id']) || empty($fact['sha256']))) {
                continue;
            }
            if (in_array($fact['kind'], ['external', 'native_file'], true)
                && preg_match('~(?:^|/)(?:70|71|40|45|50)/[1-9]00-\d+/~', preg_replace('/\s+/u', '', mb_strtoupper($raw)))) {
                return ['disposition' => 'general_registry_excluded', 'patch' => null];
            }
            $parsed = $this->parser->parseMbspReference($raw);
            if (! $parsed['base_file_reference']) {
                // Only bounded punctuation/issuer repairs; never reconstruct lost digits.
                $corrected = preg_replace('~^(?:MPBSP|MPP|MBS|NPSP)/~i', 'MBSP/', trim($raw));
                $corrected = preg_replace('~^((?:MBSP|MPSP)/)(70|71|40|45|50)(?=\d+-)~i', '$1$2/', $corrected);
                $corrected = preg_replace('~^((?:(?:MBSP|MPSP)/)?(?:70|71|40|45|50)/\d+)\s+(\d+/)~i', '$1-$2', $corrected);
                $corrected = preg_replace('~(?<=\d)J\.\s*(?=\d)~i', ' Jld.', $corrected);
                $proposal = $this->parser->parseMbspReference($corrected);
                if (isset($registry[$proposal['base_file_reference'] ?? ''])) {
                    $parsed = $proposal;
                    $fact['correction'] = 'registry_corroborated_reference_format';
                    $fact['corrected_assertion'] = $corrected;
                }
            }
            if (! $parsed['base_file_reference']) {
                continue;
            }
            $fact['registry_rows'] = $registry[$parsed['base_file_reference']] ?? [];
            $candidates[] = ['metadata' => $parsed, 'fact' => $fact, 'priority' => $priorities[$fact['kind']]];
        }
        $department = array_values(array_filter($candidates, fn ($c) => $c['metadata']['file_department_code'] !== '15'));
        $own = array_values(array_filter($department, fn ($c) => in_array($c['metadata']['file_department_code'], $ownCodes, true)));
        $pool = $own ?: ($department ?: $candidates);
        if (! $pool) {
            return ['disposition' => 'no_supported_reference', 'patch' => null];
        }
        $bases = array_values(array_unique(array_column(array_column($pool, 'metadata'), 'base_file_reference')));
        if (count($bases) !== 1) {
            return ['disposition' => 'conflicting_source_references', 'candidates' => $bases, 'patch' => null];
        }
        usort($pool, fn ($a, $b) => $b['priority'] <=> $a['priority']);
        $selected = $pool[0];
        $metadata = $selected['metadata'];
        $current = $application->only(self::FIELDS);
        if ($application->base_file_reference && $application->base_file_reference !== $metadata['base_file_reference']) {
            $upgrade = $application->file_department_code === '15'
                && in_array($metadata['file_department_code'], $ownCodes, true)
                && in_array($selected['fact']['kind'], ['import_department', 'minute_department', 'native_file', 'oracle_file'], true);
            if (! $upgrade) {
                return ['disposition' => 'existing_reference_conflict', 'candidates' => $bases, 'patch' => null];
            }
        }
        // Volume/enclosure belong to this submission, not the entire file registry.
        $original = $this->parser->parseMbspReference($application->external_reference);
        if ($original['base_file_reference'] === $metadata['base_file_reference']) {
            $metadata['file_volume_code'] = $original['file_volume_code'] ?? $metadata['file_volume_code'];
            $metadata['plan_enclosure_no'] = $original['plan_enclosure_no'] ?? $metadata['plan_enclosure_no'];
        }
        if ($application->base_file_reference === $metadata['base_file_reference']) {
            $metadata['file_volume_code'] ??= $application->file_volume_code;
            $metadata['plan_enclosure_no'] ??= $application->plan_enclosure_no;
        }
        if ($current === $metadata) {
            return ['disposition' => 'already_resolved', 'patch' => null];
        }

        return ['disposition' => 'accepted', 'patch' => [
            'application_id' => $application->id, 'before' => $current, 'after' => $metadata,
            'protected_hash' => $this->protectedHash($application), 'evidence' => $selected['fact'],
        ]];
    }

    private function lines(string $path): iterable
    {
        $handle = fopen($path, 'rb');
        if (! $handle) {
            throw new RuntimeException('Reconciliation evidence file cannot be opened.');
        }
        try {
            while (($line = fgets($handle)) !== false) {
                yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        } finally {
            fclose($handle);
        }
    }

    public function prepare(string $directory, ?array $applicationIds = null, bool $referencesOnly = false): array
    {
        $manifestPath = $directory.'/oracle-manifest.json';
        $manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['tables'] as $name => $entry) {
            if (hash_file('sha256', $directory.'/'.strtolower($name).'.jsonl') !== $entry['sha256']) {
                throw new RuntimeException('Oracle snapshot hash mismatch: '.$name);
            }
        }
        $registry = [];
        foreach (['file_info', 'kategori_fail'] as $table) {
            foreach ($this->lines($directory.'/'.$table.'.jsonl') as $row) {
                $parsed = $this->parser->parseMbspReference($row['NO_FAIL'] ?? null);
                if ($parsed['base_file_reference']) {
                    $registry[$parsed['base_file_reference']][] = ['table' => strtoupper($table), 'id' => $row['ID'], 'raw' => $row['NO_FAIL']];
                }
            }
        }
        $facts = [];
        $sourceHash = hash_file('sha256', $manifestPath);
        foreach ($this->lines($directory.'/evidence.jsonl') as $row) {
            if ($row['oracle_manifest_sha256'] !== $sourceHash) {
                throw new RuntimeException('Evidence belongs to another Oracle snapshot.');
            }
            $facts[$row['application_id']] = $row;
        }
        $plan = ['rule' => 'esurat-file-site-v1', 'source_manifest_sha256' => $sourceHash,
            'evidence_sha256' => hash_file('sha256', $directory.'/evidence.jsonl'), 'patches' => [], 'case_groups' => [], 'holds' => [], 'dispositions' => []];
        $projected = [];
        $plan['scope_application_ids'] = $applicationIds;
        $plan['references_only'] = $referencesOnly;
        Application::query()->when($applicationIds !== null, fn ($query) => $query->whereIn('id', $applicationIds))
            ->with('lots')->orderBy('id')->chunkById(500, function ($apps) use (&$plan, &$projected, $facts, $registry, $referencesOnly): void {
                foreach ($apps as $app) {
                    $snapshot = $facts[$app->id] ?? null;
                    $stale = $snapshot === null || ! isset($snapshot['source_application'], $snapshot['source_lots']);
                    foreach ($snapshot['source_application'] ?? [] as $field => $value) {
                        if (($app->getAttributes()[$field] ?? null) !== $value) {
                            $stale = true;
                        }
                    }
                    $lotFields = ['id', 'state', 'district', 'mukim', 'section', 'lot_type', 'lot_number'];
                    $currentLots = $app->lots->map(fn ($lot) => $lot->only($lotFields))->sortBy('id')->values()->all();
                    if ($stale || $currentLots !== $snapshot['source_lots']) {
                        $plan['dispositions']['source_snapshot_stale'] = ($plan['dispositions']['source_snapshot_stale'] ?? 0) + 1;
                        $plan['holds'][] = ['application_id' => $app->id, 'reason' => 'source_snapshot_stale'];

                        continue;
                    }
                    $evidence = $snapshot['evidence'];
                    $result = $this->resolve($app, $evidence, $registry);
                    $plan['dispositions'][$result['disposition']] = ($plan['dispositions'][$result['disposition']] ?? 0) + 1;
                    if ($result['patch']) {
                        if ($result['patch']['evidence']['kind'] === 'owned_header') {
                            $result['patch']['expected_lots'] = $currentLots;
                        }
                        $plan['patches'][] = $result['patch'];
                        $app->forceFill($result['patch']['after']);
                    } elseif (! in_array($result['disposition'], ['already_resolved', 'general_registry_excluded'], true)) {
                        $plan['holds'][] = ['application_id' => $app->id, 'application_reference' => $app->application_reference,
                            'reason' => $result['disposition'], 'candidates' => $result['candidates'] ?? []];
                    }
                    if ($referencesOnly || $app->canonical_application_id || $result['disposition'] === 'general_registry_excluded') {
                        continue;
                    }
                    $signature = $this->sites->signature($app);
                    if ($signature === null) {
                        continue;
                    }
                    $refs = [];
                    foreach ($evidence as $fact) {
                        if ($fact['kind'] === 'related' && ! ($fact['source_container_unique'] ?? false)) {
                            continue;
                        }
                        $ref = $this->parser->parseMbspReference($fact['raw'])['base_file_reference'];
                        if ($ref) {
                            $refs[$ref] = true;
                        }
                    }
                    $projected[$signature][$app->id] = ['base' => $app->base_file_reference, 'refs' => $refs,
                        'case' => $app->development_case_id, 'title' => $app->title, 'protected_hash' => $this->protectedHash($app)];
                }
            });
        foreach ($projected as $signature => $members) {
            if (count($members) < 2) {
                continue;
            }
            $remaining = array_fill_keys(array_keys($members), true);
            while ($remaining) {
                $queue = [array_key_first($remaining)];
                $component = [];
                while ($queue) {
                    $id = array_pop($queue);
                    if (! isset($remaining[$id])) {
                        continue;
                    }
                    unset($remaining[$id]);
                    $component[$id] = $members[$id];
                    foreach (array_keys($remaining) as $other) {
                        $a = $members[$id];
                        $b = $members[$other];
                        $same = $a['base'] && $a['base'] === $b['base'];
                        $cross = ($a['base'] && isset($b['refs'][$a['base']])) || ($b['base'] && isset($a['refs'][$b['base']]));
                        $osc = array_filter(array_intersect_key($a['refs'], $b['refs']), fn ($key) => str_starts_with($key, 'MBSP/15/'), ARRAY_FILTER_USE_KEY);
                        if ($same || $cross || $osc) {
                            $queue[] = $other;
                        }
                    }
                }
                if (count($component) < 2) {
                    continue;
                }
                $existing = array_values(array_unique(array_filter(array_column($component, 'case'))));
                if (count($existing) > 1) {
                    $plan['holds'][] = ['application_ids' => array_keys($component), 'reason' => 'existing_case_conflict'];

                    continue;
                }
                if (! array_filter($component, fn ($app) => $app['case'] === null)) {
                    continue;
                }
                $ids = array_keys($component);
                sort($ids);
                $plan['case_groups'][] = ['reference' => 'CASE/SITE/'.hash('sha256', implode('|', $ids)),
                    'existing_case_id' => $existing[0] ?? null, 'site_signature' => $signature,
                    'members' => $component, 'title' => Str::limit(reset($component)['title'], 250)];
            }
        }

        return $plan;
    }

    public function apply(array $plan): array
    {
        return DB::transaction(function () use ($plan): array {
            DB::select('SELECT pg_advisory_xact_lock(427, 1)');
            $counts = ['references_updated' => 0, 'applications_grouped' => 0, 'cases_created' => 0];
            foreach ($plan['patches'] as $patch) {
                $app = Application::query()->lockForUpdate()->findOrFail($patch['application_id']);
                if ($this->protectedHash($app) !== $patch['protected_hash']) {
                    throw new RuntimeException('Application changed since reconciliation was prepared.');
                }
                if ($app->only(self::FIELDS) === $patch['after']) {
                    continue;
                }
                if ($app->only(self::FIELDS) !== $patch['before']) {
                    throw new RuntimeException('File metadata changed since reconciliation was prepared.');
                }
                $evidence = $patch['evidence'];
                if (! empty($evidence['document_id'])) {
                    $document = ApplicationDocument::query()->lockForUpdate()->findOrFail($evidence['document_id']);
                    $legacyFingerprint = ($evidence['checksum_namespace'] ?? null) === 'mjkp_metadata_fingerprint'
                        && str_starts_with($document->storage_path, 'mjkp://')
                        && str_starts_with($document->verification_remarks ?? '', 'Rujukan terus ke lokasi asal MJKP');
                    $expectedChecksum = $legacyFingerprint ? ($evidence['recorded_checksum'] ?? null) : ($evidence['sha256'] ?? null);
                    if ($document->application_id !== $app->id || ! $document->is_current
                        || $document->checksum_sha256 !== $expectedChecksum
                        || (isset($evidence['storage_path']) && $document->storage_path !== $evidence['storage_path'])
                        || hash_file('sha256', $document->storageDisk()->path($document->resolvedStoragePath())) !== $evidence['sha256']) {
                        throw new RuntimeException('Attachment evidence changed since reconciliation was prepared.');
                    }
                }
                if (isset($patch['expected_lots'])) {
                    $lots = $app->lots()->get()->map(fn ($lot) => $lot->only(['id', 'state', 'district', 'mukim', 'section', 'lot_type', 'lot_number']))->sortBy('id')->values()->all();
                    if ($lots !== $patch['expected_lots']) {
                        throw new RuntimeException('Attachment subject lots changed since reconciliation was prepared.');
                    }
                }
                $app->forceFill($patch['after'])->save();
                AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $app->id,
                    'event' => 'esurat_file_reference_reconciled', 'actor_id' => null,
                    'before_values' => $patch['before'], 'after_values' => ['metadata' => $patch['after'],
                        'rule' => $plan['rule'], 'oracle_manifest_sha256' => $plan['source_manifest_sha256'],
                        'evidence_sha256' => $plan['evidence_sha256'], 'source' => $patch['evidence']]]);
                $counts['references_updated']++;
            }
            foreach ($plan['case_groups'] as $group) {
                $apps = Application::query()->whereIn('id', array_keys($group['members']))->orderBy('id')->lockForUpdate()->with('lots')->get();
                if ($apps->count() !== count($group['members'])) {
                    throw new RuntimeException('A grouped application no longer exists.');
                }
                $case = $group['existing_case_id'] ?: DevelopmentCase::query()->where('reference', $group['reference'])->value('id');
                foreach ($apps as $app) {
                    if ($app->canonical_application_id || $this->protectedHash($app) !== $group['members'][$app->id]['protected_hash']
                        || $this->sites->signature($app) !== $group['site_signature']
                        || ($app->development_case_id && $app->development_case_id !== $case)) {
                        throw new RuntimeException('Site or case membership changed since reconciliation was prepared.');
                    }
                }
                if (! $case) {
                    $case = DevelopmentCase::query()->create(['reference' => $group['reference'], 'title' => $group['title'],
                        'description' => 'Permohonan berkaitan pada set lot yang sama dengan bukti rujukan fail; identiti berasingan dikekalkan.', 'overall_status' => 'active'])->id;
                    $counts['cases_created']++;
                }
                foreach ($apps as $app) {
                    if ($app->development_case_id === $case) {
                        continue;
                    }
                    $app->forceFill(['development_case_id' => $case])->save();
                    AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $app->id,
                        'event' => 'esurat_site_case_linked', 'actor_id' => null, 'before_values' => ['development_case_id' => null],
                        'after_values' => ['development_case_id' => $case, 'rule' => $plan['rule'],
                            'oracle_manifest_sha256' => $plan['source_manifest_sha256'], 'evidence_sha256' => $plan['evidence_sha256'],
                            'site_signature_sha256' => hash('sha256', $group['site_signature']), 'related_applications' => array_keys($group['members'])]]);
                    $counts['applications_grouped']++;
                }
            }

            return $counts;
        });
    }
}
