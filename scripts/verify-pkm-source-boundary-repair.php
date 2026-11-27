<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$folder = base_path('output/boundary-extraction-review-2026-11-27');
$evidence = json_decode(file_get_contents($folder.'/target-evidence.json'), true, flags: JSON_THROW_ON_ERROR);
$id = $evidence['application_id'];
$siteId = DB::table('core.application_sites')->where('application_id', $id)->where('is_primary', true)->value('site_id');
$lotIds = DB::table('core.application_lots')->where('application_id', $id)->pluck('lot_id')->all();
$hash = function ($table, $where = '', $bindings = []) {
    return (array) DB::selectOne("SELECT count(*) AS count,md5(string_agg(t::text,'' ORDER BY t::text)) AS hash FROM $table t $where", $bindings);
};
$tables = ['core.application_documents', 'core.stage_histories', 'core.osc_minute_decisions', 'core.development_cases', 'core.application_sites', 'perancang.app_pkm_applications'];
$protected = [];
foreach ($tables as $table) {
    $protected[$table] = $hash($table);
}
$protected['other_applications'] = $hash('core.applications', 'WHERE id <> ?', [$id]);
$protected['other_sites'] = $hash('core.sites', 'WHERE id <> ?', [$siteId]);
$placeholders = implode(',', array_fill(0, count($lotIds), '?'));
$protected['other_lots'] = $hash('core.lots', "WHERE id NOT IN ($placeholders)", $lotIds);
$protected['other_lot_links'] = $hash('core.application_lots', 'WHERE application_id <> ?', [$id]);
if (in_array('--before', $argv, true)) {
    $max = DB::table('core.audit_logs')->max('id');
    $before = ['protected' => $protected, 'original_lot_ids' => $lotIds, 'audit_max' => $max, 'original_audits' => $hash('core.audit_logs', 'WHERE id <= ?', [$max]),
        'application' => (array) DB::table('core.applications')->where('id', $id)->first(),
        'site' => (array) DB::table('core.sites')->where('id', $siteId)->first(),
        'lots' => DB::table('core.lots')->whereIn('id', $lotIds)->get()->all()];
    file_put_contents($folder.'/preservation-before.json', json_encode($before, JSON_PRETTY_PRINT));
    echo "Repair preservation baseline saved\n";
    exit(0);
}
$before = json_decode(file_get_contents($folder.'/preservation-before.json'), true, flags: JSON_THROW_ON_ERROR);
if ($before['protected'] !== $protected || $before['original_audits'] !== $hash('core.audit_logs', 'WHERE id <= ?', [$before['audit_max']])) {
    throw new RuntimeException('Protected data or original audit history changed.');
}
foreach ($before['original_lot_ids'] as $lotId) {
    if (! in_array($lotId, $lotIds, true)) {
        throw new RuntimeException('An original lot relationship was removed.');
    }
}
$currentApp = (array) DB::table('core.applications')->where('id', $id)->first();
foreach ($before['application'] as $key => $value) {
    if (! in_array($key, ['title', 'updated_at'], true) && $currentApp[$key] !== $value) {
        throw new RuntimeException('Protected application field changed: '.$key);
    }
}
$currentSite = (array) DB::table('core.sites')->where('id', $siteId)->first();
$allowed = ['boundary', 'boundary_status', 'boundary_confidence', 'boundary_match_tier', 'boundary_checks', 'boundary_verified_at', 'boundary_verified_by', 'updated_at'];
foreach ($before['site'] as $key => $value) {
    if (! in_array($key, $allowed, true) && $currentSite[$key] !== $value) {
        throw new RuntimeException('Protected site field changed: '.$key);
    }
}
$numbers = DB::table('core.lots')->whereIn('id', $lotIds)->orderBy('lot_number')->pluck('lot_number')->all();
if ($numbers !== $evidence['lot_numbers'] || $currentSite['boundary_status'] !== 'needs_review') {
    throw new RuntimeException('Repaired lot/boundary result is unexpected.');
}
$geometry = DB::selectOne("SELECT ST_IsValid(s.boundary) AS valid, ST_Equals(s.boundary,(SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Union(c.geom)),3)) FROM core.complete_cadastral c WHERE c.norm_daerah='01' AND c.norm_mukim='17' AND c.norm_lot IN ('2625','2626','2627','2628','2629'))) AS exact_parcel_union, round(ST_Area(s.boundary::geography)::numeric,2) AS area_m2 FROM core.sites s WHERE s.id=?", [$siteId]);
if (! $geometry->valid || ! $geometry->exact_parcel_union) {
    throw new RuntimeException('Boundary differs from the five evidenced cadastral parcels.');
}
$result = ['protected_tables_unchanged' => count($tables), 'other_applications_unchanged' => $protected['other_applications']['count'],
    'other_sites_lots_links_unchanged' => true, 'original_audits_unchanged' => $before['original_audits']['count'],
    'original_lot_ids_preserved' => $before['original_lot_ids'], 'current_lot_numbers' => $numbers,
    'geometry' => $geometry, 'boundary_status' => $currentSite['boundary_status']];
file_put_contents($folder.'/preservation-result.json', json_encode($result, JSON_PRETTY_PRINT));
echo json_encode($result, JSON_PRETTY_PRINT)."\n";
