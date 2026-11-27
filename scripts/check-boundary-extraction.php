<?php

use App\Services\Gis\PkmCadastralBoundaryService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$folder = base_path('output/boundary-extraction-review-2026-11-27');
if (! is_dir($folder)) {
    mkdir($folder, 0700, true);
}
DB::beginTransaction();
DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
$queries = [
    'applications' => DB::table('core.applications as a')->leftJoin('core.application_sites as p', function ($j) {
        $j->on('p.application_id', '=', 'a.id')->where('p.is_primary', true);
    })
        ->leftJoin('core.sites as s', 's.id', '=', 'p.site_id')->select('a.*', 's.id as site_id', 's.district', 's.mukim', 's.boundary_status', 's.boundary_checks', DB::raw('s.boundary IS NOT NULL AS has_boundary')),
    'lots' => DB::table('core.application_lots as a')->join('core.lots as l', 'l.id', '=', 'a.lot_id')->select('a.application_id', 'l.*')->orderBy('l.id'),
    'documents' => DB::table('core.application_documents')->where('is_current', true),
];
$parser = app(PkmCadastralBoundaryService::class);
$counts = [];
$candidates = [];
foreach ($queries as $name => $query) {
    $handle = fopen($folder.'/'.$name.'.jsonl', 'wb');
    $count = 0;
    foreach ($query->cursor() as $row) {
        fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        $count++;
        if ($name === 'applications' && $row->application_type_id === 'PKM' && ! $row->has_boundary) {
            $ctx = $parser->parseTitleAndContext($row->title, [], $row->district);
            if (! $ctx['primary_lots']) {
                $candidates[] = $row->id;
            }
        }
    }
    fclose($handle);
    $counts[$name] = $count;
}
file_put_contents($folder.'/candidate-ids.json', json_encode($candidates, JSON_PRETTY_PRINT));
DB::rollBack();
echo json_encode(['records_checked' => $counts, 'pkm_missing_boundary_and_title_lots' => count($candidates)])."\n";
