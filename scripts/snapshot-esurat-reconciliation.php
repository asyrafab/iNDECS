<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
use App\Models\Application;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$folder = base_path(getenv('ESURAT_REVIEW_DIRECTORY') ?: 'output/esurat-reconciliation-2026-11-27');
DB::beginTransaction();
DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
$queries = [
    'local_applications' => DB::table('core.applications')->orderBy('id'),
    'local_documents' => DB::table('core.application_documents')->orderBy('id'),
    'local_pkm' => DB::table('perancang.app_pkm_applications')->select('application_id', 'legacy_no_fail', 'osc_reference', 'legacy_mjkp_id', 'legacy_payload'),
    'local_building' => DB::table('bangunan.app_pb_legacy_records')->select('application_id', 'file_reference', 'source_hash'),
    'local_minutes' => DB::table('core.osc_minute_decisions')->orderBy('id'),
    'local_import_audits' => DB::table('core.audit_logs')->where('auditable_type', Application::class)->whereIn('event', ['jkosc_minutes_imported', 'osc_working_paper_imported'])->orderBy('id'),
    'local_lots' => DB::table('core.application_lots as a')->join('core.lots as l', 'l.id', '=', 'a.lot_id')->select('a.application_id', 'l.*'),
];
foreach ($queries as $name => $q) {
    $h = fopen($folder.'/'.$name.'.jsonl', 'wb');
    foreach ($q->cursor() as $row) {
        fwrite($h, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    }fclose($h);
}
$baseline = [];
foreach (['core.applications', 'core.application_documents', 'core.osc_minute_decisions', 'core.stage_histories', 'core.sites', 'core.application_sites', 'core.lots', 'core.application_lots', 'bangunan.app_pb_legacy_records'] as $t) {
    $baseline[$t] = DB::selectOne("SELECT count(*) AS count,md5(string_agg(t::text,'' ORDER BY t::text)) AS hash FROM $t t");
}
file_put_contents($folder.'/local-baseline.json', json_encode($baseline, JSON_PRETTY_PRINT));
DB::rollBack();
echo "Local read-only baseline saved\n";
