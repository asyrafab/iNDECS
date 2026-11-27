<?php

use App\Services\Gis\PkmCadastralBoundaryService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$folder = base_path('output/boundary-extraction-review-2026-11-27');
$read = fn ($name) => array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($folder.'/'.$name.'.jsonl', FILE_IGNORE_NEW_LINES));
$apps = array_column($read('applications'), null, 'id');
$candidates = json_decode(file_get_contents($folder.'/candidate-ids.json'), true, flags: JSON_THROW_ON_ERROR);
$source = json_decode(file_get_contents($folder.'/source-review.json'), true, flags: JSON_THROW_ON_ERROR);
$byApp = [];
foreach ($source as $r) {
    $byApp[$r['application_id']][] = $r;
}
$lots = [];
$ranges = [];
foreach ($read('lots') as $lot) {
    $lots[$lot['application_id']][] = $lot['lot_number'];
    if (preg_match('/\d+\s*[-–—]\s*\d+/u', $lot['lot_number'])) {
        $ranges[$lot['application_id']] = true;
    }
}
$parser = app(PkmCadastralBoundaryService::class);
$results = [];
$counts = [];
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
foreach ($candidates as $id) {
    $a = $apps[$id];
    $contexts = [];
    foreach ($byApp[$id] ?? [] as $r) {
        if (! $r['recovered_proposal_found'] || ! $r['unique_container'] || ! $r['site_context_matches'] || ! $r['registered_checksum_compatible']) {
            continue;
        }
        $ctx = $parser->parseTitleAndContext($r['recovered_proposal'], [], $a['district']);
        if (! $ctx['primary_lots'] || $ctx['uses_temporary_lot'] || $ctx['fallback_lots'] || count($ctx['mukims']) !== 1 || ! $ctx['daerah']) {
            continue;
        }
        $numbers = $ctx['primary_lots'];
        sort($numbers);
        $contexts[json_encode([$numbers, $ctx['daerah'], $ctx['mukims'], $ctx['seksyens']])] = [$ctx, $r];
    }
    $reason = 'source_or_subject_requires_review';
    $numbers = [];
    $matched = 0;
    $doc = null;
    $proposal = null;
    if (count($contexts) > 1) {
        $reason = 'conflicting_source_sites';
    }
    if (count($contexts) === 1) {
        [$ctx, $r] = reset($contexts);
        $numbers = $ctx['primary_lots'];
        $doc = $r['document_id'];
        $proposal = $r['recovered_proposal'];
        $parcels = DB::table('core.complete_cadastral')->whereIn('norm_lot', $numbers)->where('norm_daerah', $ctx['daerah'])
            ->where('norm_mukim', $ctx['mukims'][0])->when($ctx['seksyens'], fn ($q) => $q->whereIn('norm_seksyen', $ctx['seksyens']))->whereNotNull('geom')->get(['fid', 'norm_lot']);
        foreach ($numbers as $number) {
            if ($parcels->where('norm_lot', $number)->count() === 1) {
                $matched++;
            }
        }
        $reason = $matched === count($numbers) ? 'source_supported_exact_cadastral_candidate' : 'source_supported_cadastral_missing_or_ambiguous';
    }
    $counts[$reason] = ($counts[$reason] ?? 0) + 1;
    $results[] = ['application_id' => $id, 'reference' => $a['base_file_reference'], 'application_reference' => $a['application_reference'],
        'reason' => $reason, 'original_title' => $a['title'], 'recovered_proposal' => $proposal,
        'existing_lots' => json_encode($lots[$id] ?? []), 'recovered_lots' => json_encode($numbers),
        'exact_cadastral_matches' => $matched, 'document_id' => $doc, 'compound_lot_record' => isset($ranges[$id])];
}
DB::rollBack();
$handle = fopen($folder.'/boundary-extraction-review.csv', 'wb');
fwrite($handle, "\xEF\xBB\xBF");
fputcsv($handle, array_keys($results[0]), ',', '"', '');
foreach ($results as $r) {
    fputcsv($handle, array_values($r), ',', '"', '');
} fclose($handle);
$summary = ['applications_checked' => count($apps), 'compound_lot_records_by_type' => [],
    'pkm_missing_boundary_and_title_lots' => count($candidates), 'source_cadastral_dispositions' => $counts];
foreach (array_keys($ranges) as $id) {
    $type = $apps[$id]['application_type_id'];
    $summary['compound_lot_records_by_type'][$type] = ($summary['compound_lot_records_by_type'][$type] ?? 0) + 1;
}
file_put_contents($folder.'/review-summary.json', json_encode($summary, JSON_PRETTY_PRINT));
echo json_encode($summary, JSON_PRETTY_PRINT)."\n";
