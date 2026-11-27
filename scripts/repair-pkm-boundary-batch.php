<?php

use App\Services\Gis\PkmCadastralBoundaryService;
use App\Services\Gis\PkmSourceBoundaryRepairService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$folder = base_path('output/pkm-boundary-batch-2026-11-27');
if (! is_dir($folder)) {
    mkdir($folder, 0700, true);
}
$service = app(PkmSourceBoundaryRepairService::class);
$save = fn ($name, $value) => file_put_contents($folder.'/'.$name.'.json', json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
$load = fn ($name) => json_decode(file_get_contents($folder.'/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
$hash = fn ($table, $where = '', $bindings = []) => (array) DB::selectOne("SELECT count(*) AS count,md5(string_agg(t::text,'' ORDER BY t::text)) AS hash FROM $table t $where", $bindings);
$mode = $argv[1] ?? '--prepare';
if ($mode === '--prepare') {
    if (is_file($folder.'/plan.json')) {
        throw new RuntimeException('Preserve the existing staged plan; use a new batch directory for another review.');
    }
    $old = base_path('output/boundary-extraction-review-2026-11-27');
    $handle = fopen($old.'/boundary-extraction-review.csv', 'rb');
    $header = fgetcsv($handle, escape: '');
    $header[0] = ltrim($header[0], "\xEF\xBB\xBF");
    $cohort = [];
    while (($values = fgetcsv($handle, escape: '')) !== false) {
        $r = array_combine($header, $values);
        if ($r['reason'] === 'source_supported_exact_cadastral_candidate' && $r['reference'] !== 'MBSP/70/30-47/9') {
            $cohort[] = $r;
        }
    }
    fclose($handle);
    if (count($cohort) !== 21) {
        throw new RuntimeException('Expected the fixed 21-record follow-up cohort.');
    }
    $source = array_column(json_decode(file_get_contents($old.'/source-review.json'), true, flags: JSON_THROW_ON_ERROR), null, 'document_id');
    $plan = ['cohort' => $cohort, 'ready' => [], 'holds' => []];
    foreach ($cohort as $row) {
        try {
            $id = $row['application_id'];
            $record = DB::table('core.applications')->where('id', $id)->first();
            $doc = DB::table('core.application_documents')->where('id', $row['document_id'])->first();
            $site = DB::table('core.application_sites as a')->join('core.sites as s', 's.id', '=', 'a.site_id')->where('a.application_id', $id)->where('a.is_primary', true)
                ->select('s.*', DB::raw('s.boundary IS NOT NULL AS has_boundary'))->first();
            if (! $record || ! $doc || ! $site || $record->title !== $row['original_title'] || $record->base_file_reference !== $row['reference']) {
                throw new RuntimeException('Record changed since the candidate review.');
            }
            $lots = DB::table('core.application_lots as a')->join('core.lots as l', 'l.id', '=', 'a.lot_id')->where('a.application_id', $id)->select('l.*')->orderBy('l.id')->get();
            $ctx = app(PkmCadastralBoundaryService::class)->parseTitleAndContext($row['recovered_proposal'], [], $site->district);
            $e = ['application_id' => $id, 'document_id' => $doc->id, 'storage_path' => $doc->storage_path,
                'sha256' => $source[$doc->id]['sha256'], 'recorded_checksum' => $doc->checksum_sha256,
                'checksum_namespace' => str_starts_with($doc->storage_path, 'mjkp://') ? 'mjkp_metadata_fingerprint' : 'sha256',
                'expected_title' => $record->title, 'expected_row_version' => $record->row_version,
                'expected_site' => (array) $site, 'expected_lots' => json_decode($lots->toJson(), true),
                'proposal_title' => $row['recovered_proposal'], 'lot_numbers' => $ctx['primary_lots'],
                'district' => $site->district, 'mukim' => $site->mukim];
            $preview = $service->repair($e, true);
            $e['expected_cadastral_sha256'] = $preview['cadastral_sha256'];
            $plan['ready'][] = ['reference' => $row['reference'], 'evidence' => $e, 'preview' => $preview];
        } catch (RuntimeException $error) {
            $plan['holds'][] = ['application_id' => $row['application_id'], 'reference' => $row['reference'], 'reason' => $error->getMessage()];
        }
    }
    $save('plan', $plan);
    echo json_encode(['cohort' => 21, 'ready' => count($plan['ready']), 'holds' => $plan['holds']], JSON_PRETTY_PRINT)."\n";
    exit(0);
}
$plan = $load('plan');
$ids = array_column(array_column($plan['ready'], 'evidence'), 'application_id');
if (! $ids) {
    throw new RuntimeException('No source-supported repair survived preflight.');
}
$slots = implode(',', array_fill(0, count($ids), '?'));
$sites = DB::table('core.application_sites')->whereIn('application_id', $ids)->where('is_primary', true)->pluck('site_id')->all();
$siteSlots = implode(',', array_fill(0, count($sites), '?'));
$lots = DB::table('core.application_lots')->whereIn('application_id', $ids)->pluck('lot_id')->all();
$lotSlots = implode(',', array_fill(0, count($lots), '?'));
$protected = [];
foreach (['core.application_documents', 'core.stage_histories', 'core.osc_minute_decisions', 'core.development_cases', 'core.application_sites', 'perancang.app_pkm_applications'] as $table) {
    $protected[$table] = $hash($table);
}
$protected['other_applications'] = $hash('core.applications', "WHERE id NOT IN ($slots)", $ids);
$protected['other_sites'] = $hash('core.sites', "WHERE id NOT IN ($siteSlots)", $sites);
$protected['other_lots'] = $hash('core.lots', "WHERE id NOT IN ($lotSlots)", $lots);
$protected['other_lot_links'] = $hash('core.application_lots', "WHERE application_id NOT IN ($slots)", $ids);
if ($mode === '--before') {
    if (is_file($folder.'/before.json')) {
        throw new RuntimeException('Never overwrite a preservation baseline.');
    }
    $max = DB::table('core.audit_logs')->max('id');
    $save('before', ['protected' => $protected, 'applications' => DB::table('core.applications')->whereIn('id', $ids)->get()->all(),
        'plan_sha256' => hash_file('sha256', $folder.'/plan.json'),
        'sites' => DB::table('core.sites')->whereIn('id', $sites)->get()->all(),
        'lots' => DB::table('core.lots')->whereIn('id', $lots)->get()->all(),
        'links' => DB::table('core.application_lots')->whereIn('application_id', $ids)->get()->all(),
        'audit_max' => $max, 'original_audits' => $hash('core.audit_logs', 'WHERE id <= ?', [$max])]);
    echo "Batch preservation baseline saved\n";
    exit(0);
}
if ($mode === '--apply' || $mode === '--replay') {
    $results = [];
    $holds = [];
    if (! is_file($folder.'/before.json')) {
        throw new RuntimeException('Capture the preservation baseline before applying.');
    }
    if (hash_file('sha256', $folder.'/plan.json') !== $load('before')['plan_sha256']) {
        throw new RuntimeException('Staged plan changed after preservation baseline.');
    }
    if ($mode === '--apply' && is_file($folder.'/apply-result.json')) {
        throw new RuntimeException('Preserve the original apply result; use --replay.');
    }
    foreach ($plan['ready'] as $r) {
        try {
            $results[] = ['reference' => $r['reference'], ...$service->repair($r['evidence'])];
        } catch (RuntimeException $error) {
            $holds[] = ['application_id' => $r['evidence']['application_id'], 'reference' => $r['reference'], 'reason' => $error->getMessage()];
        }
    }
    $result = ['results' => $results, 'runtime_holds' => $holds];
    $save($mode === '--apply' ? 'apply-result' : 'replay-result', $result);
    echo json_encode($result, JSON_PRETTY_PRINT)."\n";
    exit(0);
}
if ($mode !== '--verify') {
    throw new RuntimeException('Unknown batch action.');
}
$before = $load('before');
if ($protected !== $before['protected'] || $hash('core.audit_logs', 'WHERE id <= ?', [$before['audit_max']]) !== $before['original_audits']) {
    throw new RuntimeException('Protected data or original history changed.');
}
$applied = $load('apply-result');
$changed = [];
foreach ($applied['results'] as $r) {
    if ($r['changed']) {
        $changed[$r['application_id']] = $r;
    }
}
$siteOwners = [];
$lotOwners = [];
foreach ($plan['ready'] as $r) {
    $id = $r['evidence']['application_id'];
    $siteOwners[$r['evidence']['expected_site']['id']] = $id;
    foreach ($r['evidence']['expected_lots'] as $lot) {
        $lotOwners[$lot['id']] = $id;
    }
}
foreach ($before['applications'] as $old) {
    $current = (array) DB::table('core.applications')->where('id', $old['id'])->first();
    foreach ($old as $key => $value) {
        if ((! isset($changed[$old['id']]) || ! in_array($key, ['title', 'updated_at'], true)) && $current[$key] !== $value) {
            throw new RuntimeException('Unexpected application change: '.$key);
        }
    }
}
foreach ($before['links'] as $old) {
    $current = (array) DB::table('core.application_lots')->where('application_id', $old['application_id'])->where('lot_id', $old['lot_id'])->first();
    if ($current !== $old) {
        throw new RuntimeException('An original lot relationship changed.');
    }
}
foreach ($before['lots'] as $old) {
    $current = (array) DB::table('core.lots')->where('id', $old['id'])->first();
    foreach ($old as $key => $value) {
        if ((! isset($changed[$lotOwners[$old['id']]]) || ! in_array($key, ['lot_number', 'updated_at'], true)) && $current[$key] !== $value) {
            throw new RuntimeException('An original lot field changed.');
        }
    }
}
$geometryResults = [];
foreach ($plan['ready'] as $r) {
    $e = $r['evidence'];
    $id = $e['application_id'];
    $siteId = $e['expected_site']['id'];
    if (! isset($changed[$id])) {
        continue;
    }
    $numbers = DB::table('core.application_lots as a')->join('core.lots as l', 'l.id', '=', 'a.lot_id')->where('a.application_id', $id)->pluck('l.lot_number')->all();
    $expected = $e['lot_numbers'];
    sort($expected);
    sort($numbers);
    if ($numbers !== $expected) {
        throw new RuntimeException('Unexpected repaired lot set.');
    }
    $fids = $r['preview']['cadastral_fids'];
    $fidSlots = implode(',', array_fill(0, count($fids), '?'));
    $geometry = DB::selectOne("SELECT ST_IsValid(s.boundary) AS valid, ST_Equals(s.boundary,(SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Union(c.geom)),3)) FROM core.complete_cadastral c WHERE c.fid IN ($fidSlots))) AS exact_union, s.boundary_status, ST_Area(s.boundary::geography) AS area_m2 FROM core.sites s WHERE id=?", [...$fids, $siteId]);
    if (! $geometry->valid || ! $geometry->exact_union || $geometry->boundary_status !== 'needs_review') {
        throw new RuntimeException('Rebuilt geometry failed verification.');
    }
    $geometryResults[$id] = $geometry;
}
foreach ($before['sites'] as $old) {
    $current = (array) DB::table('core.sites')->where('id', $old['id'])->first();
    $allowed = ['boundary', 'boundary_status', 'boundary_confidence', 'boundary_match_tier', 'boundary_checks', 'boundary_verified_at', 'boundary_verified_by', 'updated_at'];
    foreach ($old as $key => $value) {
        if ((! isset($changed[$siteOwners[$old['id']]]) || ! in_array($key, $allowed, true)) && $current[$key] !== $value) {
            throw new RuntimeException('Protected site field changed.');
        }
    }
}
$newAudits = DB::table('core.audit_logs')->where('id', '>', $before['audit_max'])->get();
if ($newAudits->count() !== count($changed) || $newAudits->contains(fn ($audit) => $audit->event !== 'pkm_source_boundary_repaired' || ! isset($changed[$audit->auditable_id]))) {
    throw new RuntimeException('Unexpected audit changes in the repair batch.');
}
$result = ['applications_repaired' => count($changed), 'protected_tables_preserved' => 6,
    'other_applications_unchanged' => $protected['other_applications']['count'], 'original_audit_rows_preserved' => $before['original_audits']['count'],
    'all_original_lot_ids_and_links_preserved' => true, 'geometry_results' => $geometryResults];
$save('preservation-result', $result);
echo json_encode($result, JSON_PRETTY_PRINT)."\n";
