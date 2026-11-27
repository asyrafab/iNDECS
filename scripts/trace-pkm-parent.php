<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

// Read-only, bounded source-family search for the reviewed G035/G057 papers.
$baselinePath = __DIR__.'/../output/pkm-original-papers-2026-11-25/locators.json';
$baseline = json_decode(file_get_contents($baselinePath), true, flags: JSON_THROW_ON_ERROR);
$ids = array_column($baseline['papers'], 'application_id');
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
    $db->statement("SET LOCAL statement_timeout = '45s'");
    $guard = $db->selectOne("SELECT current_setting('transaction_read_only') AS read_only,current_setting('transaction_isolation') AS isolation,pg_current_snapshot()::text AS snapshot");
    if ($guard->read_only !== 'on' || $guard->isolation !== 'repeatable read') {
        throw new RuntimeException('Read-only snapshot guard failed.');
    }
    $families = ['%70/39-73/22%', '%70/30-47/8%', '%71/3-6/91%', '%70/39-50/16%'];
    $searchFields = "concat_ws('|',a.external_reference,p.legacy_payload->>'rujukan',p.legacy_no_fail,p.brief_payload->>'file_reference')";
    $normalised = "upper(regexp_replace($searchFields,'[[:space:]–—�]','','g'))";
    $where = implode(' OR ', array_fill(0, count($families), "$normalised LIKE ?"));
    $apps = $db->select("SELECT a.id,a.application_type_id,a.application_reference,a.external_reference,a.current_stage,a.current_status,
        p.legacy_mjkp_id,p.legacy_payload->>'rujukan' AS source_reference,p.legacy_payload->>'tajuk' AS source_title,
        p.legacy_payload->>'tahun' AS source_year,p.legacy_payload->>'bulan' AS source_month,
        p.legacy_payload->>'doc' AS source_doc,p.legacy_payload->>'fail_m' AS source_locator,
        p.brief_payload->>'file_reference' AS extracted_file_reference,p.brief_payload->>'applicant_name' AS declared_applicant,
        p.meeting_date,p.meeting_number,p.meeting_paper_ref,p.layout_plan_ref,p.osc_reference,
        p.brief_source_file,p.brief_source_format,p.brief_extraction_status
        FROM core.applications a JOIN perancang.app_pkm_applications p ON p.application_id=a.id
        WHERE ($where) OR a.id IN ($marks)
          OR (p.legacy_payload->>'tajuk') ~* '\m(356|6024)\M'
          OR ((p.legacy_payload->>'doc') ILIKE '%ASPEN%' AND p.legacy_payload->>'tahun' IN ('2017','2019','2020'))
        ORDER BY p.legacy_mjkp_id,a.id", [...$families, ...$ids]);
    $midr = $db->select(<<<'SQL'
        SELECT r.id AS source_record_id,r.native_key,r.batch_id,d.source_system_code,d.name AS dataset,
            r.raw_payload->>'rujukan' AS source_reference,r.raw_payload->>'tajuk' AS source_title,
            r.raw_payload->>'tahun' AS source_year,r.raw_payload->>'bulan' AS source_month,
            r.raw_payload->>'doc' AS source_doc,r.raw_payload->>'fail_m' AS source_locator,
            l.id AS source_link_id,l.master_id,l.state AS link_state,l.method,
            a.no_fail,a.type_code,a.verification_state,m.lifecycle_state,m.replaced_by
        FROM core.source_record r JOIN core.import_batch b ON b.batch_id=r.batch_id
        JOIN core.source_dataset d ON d.id=b.dataset_id
        LEFT JOIN core.source_link l ON l.source_record_id=r.id
        LEFT JOIN application.application a ON a.master_id=l.master_id
        LEFT JOIN core.master_entity m ON m.master_id=l.master_id
        WHERE d.source_system_code='PKM_MJKP' AND d.name='MJKP'
          AND (regexp_replace(upper(coalesce(r.raw_payload->>'rujukan','')),'[[:space:]–—�]','','g') LIKE ?
            OR regexp_replace(upper(coalesce(r.raw_payload->>'rujukan','')),'[[:space:]–—�]','','g') LIKE ?
            OR regexp_replace(upper(coalesce(r.raw_payload->>'rujukan','')),'[[:space:]–—�]','','g') LIKE ?
            OR regexp_replace(upper(coalesce(r.raw_payload->>'rujukan','')),'[[:space:]–—�]','','g') LIKE ?
            OR r.native_key IN ('8193','8195','4847','4849')
            OR (r.raw_payload->>'tajuk') ~* '\m(356|6024)\M'
            OR ((r.raw_payload->>'doc') ILIKE '%ASPEN%' AND r.raw_payload->>'tahun' IN ('2017','2019','2020')))
        ORDER BY r.native_key,r.id,l.id
        SQL, $families);
    $candidateIds = array_column($apps, 'id');
    $candidateMarks = implode(',', array_fill(0, count($candidateIds), '?'));
    $docs = $db->select("SELECT d.application_id,d.id,t.code AS document_code,d.original_name,d.storage_path,d.checksum_sha256,d.size_bytes
        FROM core.application_documents d JOIN core.document_types t ON t.id=d.document_type_id
        WHERE d.application_id IN ($candidateMarks) ORDER BY d.application_id,t.code,d.id", $candidateIds);
    $lots = $db->select("SELECT al.application_id,l.lot_number,l.section,l.mukim,l.district FROM core.application_lots al JOIN core.lots l ON l.id=al.lot_id WHERE al.application_id IN ($candidateMarks) ORDER BY al.application_id,l.id", $candidateIds);
    $db->rollBack();
    echo json_encode(['review_date' => '2026-11-25', 'transaction' => $guard, 'search_families' => $families,
        'applications' => $apps, 'midr_source_links' => $midr, 'documents' => $docs, 'lots' => $lots,
        'source_root' => config('filesystems.disks.mjkp_legacy.root')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}
