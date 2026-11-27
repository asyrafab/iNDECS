<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$folder = base_path(getenv('ESURAT_REVIEW_DIRECTORY') ?: 'output/esurat-reconciliation-2026-11-27');
$handle = fopen($folder.'/after-applications.jsonl', 'wb');
foreach (DB::table('core.applications as a')->leftJoin('core.development_cases as c', 'c.id', '=', 'a.development_case_id')
    ->orderBy('a.id')->select('a.id', 'a.application_reference', 'a.application_type_id', 'a.responsible_department_id',
        'a.base_file_reference', 'a.file_department_code', 'a.file_volume_code', 'a.plan_enclosure_no',
        'a.development_case_id', 'c.reference as case_reference')->cursor() as $row) {
    fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
}
fclose($handle);
echo "Reconciliation result projection exported.\n";
