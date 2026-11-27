<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

// Read-only evidence extraction. Never calls registry allocators/loaders or changes records.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app['db']->connection();
if ($db->getDriverName() !== 'pgsql') {
    throw new RuntimeException('Existing PostgreSQL connection required.');
}
$db->beginTransaction();
try {
    $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->statement("SET LOCAL statement_timeout = '60s'");
    $settings = $db->selectOne("SELECT current_setting('transaction_read_only') AS read_only, current_setting('transaction_isolation') AS isolation, pg_current_snapshot()::text AS snapshot, current_setting('server_version') AS server_version");
    if ($settings->read_only !== 'on' || $settings->isolation !== 'repeatable read') {
        throw new RuntimeException('Read-only snapshot guard failed.');
    }
    $result = [
        'contract_version' => '0.1.0',
        'review_date' => '2026-11-24',
        'environment' => $app->environment(),
        'transaction' => $settings,
        'applications' => $db->select(<<<'SQL'
            SELECT a.id, a.application_type_id AS type, a.created_at,
                   a.application_reference, a.external_reference,
                   p.legacy_mjkp_id, b.legacy_pmn_id,
                   CASE WHEN p.legacy_mjkp_id IS NOT NULL THEN p.legacy_payload->>'ID'
                        WHEN b.legacy_pmn_id IS NOT NULL THEN b.source_payload->>'pmn_id' END AS payload_native_key,
                   CASE WHEN p.legacy_mjkp_id IS NOT NULL THEN p.legacy_payload->>'rujukan'
                        WHEN b.legacy_pmn_id IS NOT NULL THEN b.source_payload->>'pmn_no_rujukan' END AS source_reference,
                   CASE WHEN p.legacy_mjkp_id IS NOT NULL THEN md5(upper(regexp_replace(btrim(coalesce(p.legacy_payload->>'tajuk','')), '\s+', ' ', 'g')))
                        WHEN b.legacy_pmn_id IS NOT NULL THEN md5(upper(regexp_replace(btrim(coalesce(b.source_payload->>'pmn_tajuk','')), '\s+', ' ', 'g'))) END AS source_title_hash,
                   CASE WHEN p.legacy_mjkp_id IS NOT NULL THEN p.legacy_payload->>'tahun' END AS source_year,
                   CASE WHEN p.legacy_mjkp_id IS NOT NULL THEN p.legacy_payload->>'bulan' END AS source_month,
                   CASE WHEN p.legacy_mjkp_id IS NOT NULL THEN p.legacy_payload->>'kategori' END AS source_category,
                   EXISTS (SELECT 1 FROM core.stage_histories h WHERE h.application_id=a.id AND h.action='application_registered' AND h.actor_id IS NOT NULL) AS native_registration_evidence,
                   EXISTS (SELECT 1 FROM core.stage_histories h WHERE h.application_id=a.id AND h.action IN ('mjkp_legacy_imported','legacy_bangunan_merged')) AS legacy_import_evidence
            FROM core.applications a
            LEFT JOIN perancang.app_pkm_applications p ON p.application_id=a.id
            LEFT JOIN bangunan.app_pb_legacy_records b ON b.application_id=a.id
            ORDER BY a.id
            SQL),
        'datasets' => $db->select(<<<'SQL'
            SELECT d.id,d.source_system_code,d.name,d.native_key_fields,
                   b.batch_id,b.source_file_name,b.source_sha256,b.started_at,b.finished_at,b.status,b.rows_read,b.rows_loaded
            FROM core.source_dataset d LEFT JOIN core.import_batch b ON b.dataset_id=d.id ORDER BY d.id,b.batch_id
            SQL),
        'source_evidence' => $db->select(<<<'SQL'
            SELECT r.id AS source_record_id,r.batch_id,r.native_key,d.source_system_code,d.name AS dataset,
                   CASE WHEN d.source_system_code='PKM_MJKP' THEN r.raw_payload->>'ID'
                        WHEN d.source_system_code='MPSP_BANGUNAN' THEN r.raw_payload->>'PmnID'
                        WHEN d.source_system_code='KT_WORKBOOK' THEN r.raw_payload->>'OBJECTID' END AS payload_native_key,
                   CASE WHEN d.source_system_code='PKM_MJKP' THEN r.raw_payload->>'rujukan'
                        WHEN d.source_system_code='MPSP_BANGUNAN' THEN r.raw_payload->>'PmnNorujukan' END AS source_reference,
                   CASE WHEN d.source_system_code='PKM_MJKP' THEN md5(upper(regexp_replace(btrim(coalesce(r.raw_payload->>'tajuk','')), '\s+', ' ', 'g')))
                        WHEN d.source_system_code='MPSP_BANGUNAN' THEN md5(upper(regexp_replace(btrim(coalesce(r.raw_payload->>'PmnTajuk','')), '\s+', ' ', 'g'))) END AS source_title_hash,
                   CASE WHEN d.source_system_code='PKM_MJKP' THEN r.raw_payload->>'tahun' END AS source_year,
                   CASE WHEN d.source_system_code='PKM_MJKP' THEN r.raw_payload->>'bulan' END AS source_month,
                   CASE WHEN d.source_system_code='PKM_MJKP' THEN r.raw_payload->>'kategori' END AS source_category,
                   l.id AS source_link_id,l.master_id,l.state AS link_state,l.method,l.score,
                   m.entity_type,m.lifecycle_state,m.replaced_by,
                   a.type_code AS midr_application_type,a.verification_state
            FROM core.source_record r
            JOIN core.import_batch b ON b.batch_id=r.batch_id
            JOIN core.source_dataset d ON d.id=b.dataset_id
            LEFT JOIN core.source_link l ON l.source_record_id=r.id
            LEFT JOIN core.master_entity m ON m.master_id=l.master_id
            LEFT JOIN application.application a ON a.master_id=l.master_id
            ORDER BY d.source_system_code,d.name,r.native_key,r.id,l.id
            SQL),
        'master_applications' => $db->select('SELECT a.master_id,a.type_code,a.verification_state,m.lifecycle_state FROM application.application a JOIN core.master_entity m ON m.master_id=a.master_id ORDER BY a.master_id'),
    ];
    $db->rollBack();
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}
