<?php

declare(strict_types=1);

use App\Models\ApplicationDocument;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$options = getopt('', ['verify', 'mjkp-root:', 'output:']);
if (isset($options['mjkp-root'])) {
    config(['filesystems.disks.mjkp_legacy.root' => $options['mjkp-root']]);
}
$dir = base_path('output/site-review-2026-11-27'.(isset($options['output']) ? '/'.basename($options['output']) : ''));
if (! is_dir($dir)) {
    mkdir($dir, 0700, true);
}
DB::beginTransaction();
DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
$baseline = [];
foreach (['core.applications', 'core.stage_histories', 'core.application_documents', 'core.osc_minute_decisions',
    'core.application_sites', 'core.sites', 'core.application_lots', 'core.lots'] as $table) {
    $baseline[$table] = (array) DB::selectOne("SELECT count(*) as count, md5(string_agg(t::text, '' order by t::text)) as hash FROM $table t");
}
if (array_key_exists('verify', $options)) {
    DB::rollBack();
    $expected = json_decode(file_get_contents($dir.'/baseline.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($baseline as $table => $actual) {
        if ($actual !== $expected[$table]) {
            throw new RuntimeException('Preservation comparison failed: '.$table);
        }
    }
    echo "All application, document, minute, site, lot and history rows preserved.\n";
    exit(0);
}
$files = [
    'applications' => DB::table('core.applications')->orderBy('id')->get(),
    'lots' => DB::table('core.application_lots as al')->join('core.lots as l', 'l.id', '=', 'al.lot_id')->get(['al.application_id', 'l.*']),
    'sites' => DB::table('core.application_sites as a')->join('core.sites as s', 's.id', '=', 'a.site_id')
        ->get(['a.application_id', 'a.is_primary', 's.id', 's.district', 's.mukim', 's.development_address', 's.latitude', 's.longitude', 's.boundary_status']),
    'minute_evidence' => DB::table('core.osc_minute_decisions')->get(['id', 'application_id', 'department_file_ref', 'osc_file_ref', 'district', 'mukim', 'lots', 'title']),
];
$documents = [];
$schemes = ['mjkp' => 'mjkp_legacy', 'osc-minutes' => 'osc_minutes', 'osc-papers' => 'osc_papers',
    'jkppp' => 'jkppp_landskap', 'bantahan' => 'bantahan_hearings', 'surat-agensi' => 'surat_agensi'];
foreach (ApplicationDocument::query()->orderBy('id')->cursor() as $doc) {
    $row = $doc->getAttributes();
    $scheme = str_contains($doc->storage_path, '://') ? strstr($doc->storage_path, '://', true) : null;
    $disk = $scheme ? ($schemes[$scheme] ?? null) : 'local';
    $root = $disk ? config('filesystems.disks.'.$disk.'.root') : null;
    $relative = str_replace('\\', '/', $doc->resolvedStoragePath());
    $safe = ! preg_match('~(^/|^[A-Z]:|(?:^|/)\.\.(?:/|$))~i', $relative);
    // Read configured roots directly; do not initialise Flysystem or create source directories.
    $row['absolute_path'] = $root && is_dir($root) && $safe ? rtrim($root, '\\/').DIRECTORY_SEPARATOR.$relative : null;
    if ($row['absolute_path'] === null) {
        $row['resolution_error'] = $safe ? 'storage_root_unavailable' : 'unsafe_relative_path';
    }
    $documents[] = $row;
}
$files['documents'] = $documents;
DB::rollBack();
foreach ($files as $name => $rows) {
    $handle = fopen($dir.'/'.$name.'.jsonl', 'wb');
    foreach ($rows as $row) {
        fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }
    fclose($handle);
    echo $name.': '.count($rows)."\n";
}
file_put_contents($dir.'/baseline.json', json_encode($baseline, JSON_PRETTY_PRINT));
