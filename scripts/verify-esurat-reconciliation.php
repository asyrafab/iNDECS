<?php

declare(strict_types=1);

use App\Services\Osc\EsuratFileReconciliationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$folder = base_path(getenv('ESURAT_REVIEW_DIRECTORY') ?: 'output/esurat-reconciliation-2026-11-27');
if (in_array('--before', $argv, true)) {
    $audit = DB::selectOne("SELECT max(id) AS max_id,count(*) AS count,md5(string_agg(t::text,'' ORDER BY t::text)) AS hash FROM core.audit_logs t");
    $cases = DB::table('core.development_cases')->orderBy('id')->get();
    file_put_contents($folder.'/append-only-baseline.json', json_encode(['audit' => $audit, 'case_ids' => $cases->pluck('id'), 'case_hash' => hash('sha256', $cases->toJson())], JSON_PRETTY_PRINT));
    echo "Append-only and existing-case baseline saved\n";
    exit(0);
}
$baseline = json_decode(file_get_contents($folder.'/local-baseline.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($baseline as $table => $expected) {
    if ($table === 'core.applications') {
        continue;
    }
    $actual = (array) DB::selectOne("SELECT count(*) AS count,md5(string_agg(t::text,'' ORDER BY t::text)) AS hash FROM $table t");
    if ($actual !== $expected) {
        throw new RuntimeException('Preservation comparison failed: '.$table);
    }
}
$append = json_decode(file_get_contents($folder.'/append-only-baseline.json'), true, flags: JSON_THROW_ON_ERROR);
$actualAudit = (array) DB::selectOne("SELECT max(id) AS max_id,count(*) AS count,md5(string_agg(t::text,'' ORDER BY t::text)) AS hash FROM core.audit_logs t WHERE id <= ?", [$append['audit']['max_id']]);
if ($actualAudit !== $append['audit']) {
    throw new RuntimeException('Original audit rows changed.');
}
$cases = DB::table('core.development_cases')->whereIn('id', $append['case_ids'])->orderBy('id')->get();
if (hash('sha256', $cases->toJson()) !== $append['case_hash']) {
    throw new RuntimeException('Existing development cases changed.');
}
$plan = json_decode(file_get_contents($folder.'/applied-plan.json'), true, flags: JSON_THROW_ON_ERROR);
$patches = array_column($plan['patches'], null, 'application_id');
$caseIds = [];
foreach ($plan['case_groups'] as $group) {
    $case = $group['existing_case_id'] ?: DB::table('core.development_cases')->where('reference', $group['reference'])->value('id');
    foreach ($group['members'] as $id => $member) {
        $caseIds[$id] = $case;
    }
}
$current = DB::table('core.applications')->get()->keyBy('id');
$allowed = [...EsuratFileReconciliationService::FIELDS, 'development_case_id', 'updated_at'];
$handle = fopen($folder.'/local_applications.jsonl', 'rb');
$count = 0;
while (($line = fgets($handle)) !== false) {
    $before = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $after = (array) $current->get($before['id']);
    $count++;
    foreach ($before as $key => $value) {
        if (! in_array($key, $allowed, true) && ($after[$key] ?? null) !== $value) {
            throw new RuntimeException('Protected application field changed: '.$key);
        }
    }
    foreach (EsuratFileReconciliationService::FIELDS as $field) {
        $expected = $patches[$before['id']]['after'][$field] ?? $before[$field];
        // Null is also an explicit expected value.
        if (isset($patches[$before['id']])) {
            $expected = $patches[$before['id']]['after'][$field];
        }
        if ($after[$field] !== $expected) {
            throw new RuntimeException('Unexpected file metadata change.');
        }
    }
    $expectedCase = $before['development_case_id'] ?: ($caseIds[$before['id']] ?? null);
    if ($after['development_case_id'] !== $expectedCase) {
        throw new RuntimeException('Unexpected case assignment change.');
    }
}
fclose($handle);
if ($count !== $current->count()) {
    throw new RuntimeException('Application population changed.');
}
$result = ['applications_preserved' => $count, 'protected_tables_preserved' => count($baseline) - 1,
    'original_audit_rows_preserved' => $append['audit']['count'], 'existing_cases_preserved' => count($append['case_ids']),
    'missing_master_references_after' => $current->whereNull('base_file_reference')->count()];
file_put_contents($folder.'/preservation-result.json', json_encode($result, JSON_PRETTY_PRINT));
echo json_encode($result, JSON_PRETTY_PRINT)."\n";
