<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

// Selected original-paper locators only; no application services or mutators.
$input = realpath(__DIR__.'/../output/pkm-paper-separation-2026-11-24/final-evidence.json');
if ($input === false) {
    throw new RuntimeException('Prior reviewed evidence is required.');
}
$baseline = json_decode(file_get_contents($input), true, flags: JSON_THROW_ON_ERROR);
$groups = [];
foreach ([35, 57] as $number) {
    $groups['G'.str_pad((string) $number, 3, '0', STR_PAD_LEFT)] = $baseline['groups'][$number - 1];
}
$ids = array_merge(...array_column(array_values($groups), 'application_ids'));
$marks = implode(',', array_fill(0, count($ids), '?'));
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app['db']->connection();
if ($db->getDriverName() !== 'pgsql') {
    throw new RuntimeException('PostgreSQL required.');
}
$db->beginTransaction();
try {
    $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->statement("SET LOCAL statement_timeout = '30s'");
    $guard = $db->selectOne("SELECT current_setting('transaction_read_only') AS read_only,current_setting('transaction_isolation') AS isolation,pg_current_snapshot()::text AS snapshot");
    if ($guard->read_only !== 'on' || $guard->isolation !== 'repeatable read') {
        throw new RuntimeException('Read-only snapshot guard failed.');
    }
    $papers = $db->select("SELECT p.application_id,p.legacy_mjkp_id,p.legacy_payload->>'doc' AS source_doc,p.legacy_payload->>'fail_m' AS source_fail_m,
        p.legacy_payload->>'rujukan' AS source_reference,p.legacy_payload->>'tajuk' AS source_title,
        p.legacy_payload->>'tahun' AS source_year,p.legacy_payload->>'bulan' AS source_month,
        p.brief_source_file,p.brief_source_format,p.brief_extraction_status
        FROM perancang.app_pkm_applications p WHERE p.application_id IN ($marks) ORDER BY p.application_id", $ids);
    if (count($papers) !== 4) {
        throw new RuntimeException('Original-paper cohort changed; stop and reconcile.');
    }
    $docs = $db->select("SELECT d.id,d.application_id,t.code AS document_code,d.original_name,d.storage_path,d.checksum_sha256,d.size_bytes,d.updated_at
        FROM core.application_documents d JOIN core.document_types t ON t.id=d.document_type_id WHERE d.application_id IN ($marks) ORDER BY d.application_id,t.code,d.id", $ids);
    $db->rollBack();
    echo json_encode(['review_date' => '2026-11-25', 'transaction' => $guard, 'baseline_sha256' => hash_file('sha256', $input),
        'groups' => $groups, 'papers' => $papers, 'documents' => $docs, 'source_root' => config('filesystems.disks.mjkp_legacy.root')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}
