<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

// Scoped SELECT-only investigation of the previous crosswalk's conflict cohort.
$path = realpath($argv[1] ?? '');
$privateRoot = realpath(__DIR__.'/../output');
if ($path === false || $privateRoot === false || ! str_starts_with(strtolower($path), strtolower($privateRoot.DIRECTORY_SEPARATOR))) {
    throw new RuntimeException('Use an existing private output/conflict-groups.json file.');
}
$groups = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$ids = array_values(array_unique(array_merge(...array_column($groups, 'application_ids'))));
if (count($groups) !== 71 || count($ids) !== 144) {
    throw new RuntimeException('Expected the reviewed 71-group / 144-application cohort.');
}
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
    $db->statement("SET LOCAL statement_timeout = '60s'");
    $guard = $db->selectOne("SELECT current_setting('transaction_read_only') AS read_only,current_setting('transaction_isolation') AS isolation,pg_current_snapshot()::text AS snapshot");
    if ($guard->read_only !== 'on' || $guard->isolation !== 'repeatable read') {
        throw new RuntimeException('Read-only snapshot guard failed.');
    }
    $rows = $db->select("SELECT a.id,a.application_reference,a.external_reference,a.current_stage,a.current_status,a.development_case_id,
        p.legacy_mjkp_id,p.permission_category,p.permission_type,p.is_appeal,p.brief_extraction_status,
        p.meeting_number,p.meeting_date,p.meeting_paper_ref,p.layout_plan_ref,p.osc_reference,
        p.legacy_payload->>'ID' AS source_paper_id,p.legacy_payload->>'rujukan' AS source_reference,
        p.legacy_payload->>'tajuk' AS source_title,p.legacy_payload->>'no_fail' AS source_file_reference,
        p.legacy_payload->>'fail_m' AS source_alternate_file,p.legacy_payload->>'tahun' AS source_year,
        p.legacy_payload->>'bulan' AS source_month,p.legacy_payload->>'no_susun' AS source_order,
        p.legacy_payload->>'kategori' AS source_category,p.legacy_payload->>'status' AS source_status,
        p.legacy_payload->>'daerah' AS source_district,p.legacy_payload->>'mukim' AS source_mukim,
        p.legacy_payload->>'seksyen' AS source_section
        FROM core.applications a JOIN perancang.app_pkm_applications p ON p.application_id=a.id
        WHERE a.id IN ($marks) ORDER BY a.id", $ids);
    if (count($rows) !== 144) {
        throw new RuntimeException('Cohort changed; review before proceeding.');
    }
    $currentLinks = $db->select("SELECT p.application_id,l.master_id,r.id AS source_record_id,l.state FROM perancang.app_pkm_applications p
        JOIN core.source_record r ON r.native_key=p.legacy_mjkp_id::text
        JOIN core.import_batch b ON b.batch_id=r.batch_id JOIN core.source_dataset d ON d.id=b.dataset_id
        JOIN core.source_link l ON l.source_record_id=r.id
        WHERE p.application_id IN ($marks) AND d.source_system_code='PKM_MJKP' AND d.name='MJKP' AND l.state='CONFIRMED'
        ORDER BY p.application_id,r.id,l.master_id", $ids);
    $expected = [];
    foreach ($groups as $group) {
        foreach ($group['application_ids'] as $id) {
            $expected[$id] = $group['candidate_pmh_id'];
        }
    }
    $seen = [];
    foreach ($currentLinks as $link) {
        if ($expected[$link->application_id] !== $link->master_id) {
            throw new RuntimeException('MIDR source grouping changed; re-review baseline.');
        }
        $seen[$link->application_id] = true;
    }
    if (count($seen) !== 144) {
        throw new RuntimeException('MIDR source grouping coverage changed.');
    }
    $foreigns = $db->select(<<<'SQL'
        SELECT n.nspname AS table_schema,t.relname AS table_name,a.attname AS column_name,pg_get_constraintdef(c.oid) AS definition
        FROM pg_constraint c JOIN pg_class t ON t.oid=c.conrelid JOIN pg_namespace n ON n.oid=t.relnamespace
        JOIN pg_attribute a ON a.attrelid=t.oid AND a.attnum=c.conkey[1]
        WHERE c.contype='f' AND array_length(c.conkey,1)=1
        AND c.confrelid IN ('core.applications'::regclass,'perancang.app_pkm_applications'::regclass)
        ORDER BY 1,2,3
        SQL);
    $dependencies = [];
    foreach ($foreigns as $fk) {
        foreach ([$fk->table_schema, $fk->table_name, $fk->column_name] as $identifier) {
            if (! preg_match('/^[a-z_][a-z0-9_]*$/', $identifier)) {
                throw new RuntimeException('Unexpected metadata identifier.');
            }
        }
        $table = '"'.$fk->table_schema.'"."'.$fk->table_name.'"';
        $column = '"'.$fk->column_name.'"';
        $counts = $db->select("SELECT $column AS application_id,count(*) AS rows FROM $table WHERE $column IN ($marks) GROUP BY $column ORDER BY $column", $ids);
        $dependencies[] = ['table' => $fk->table_schema.'.'.$fk->table_name, 'column' => $fk->column_name, 'definition' => $fk->definition, 'counts' => $counts];
    }
    $documents = $db->select("SELECT application_id,id,document_type_id,revision_number,checksum_sha256,is_current,supersedes_id,scan_status FROM core.application_documents WHERE application_id IN ($marks) ORDER BY application_id,id", $ids);
    $lots = $db->select("SELECT al.application_id,l.id,l.lot_number,l.lot_type,l.section,l.mukim,l.district FROM core.application_lots al JOIN core.lots l ON l.id=al.lot_id WHERE al.application_id IN ($marks) ORDER BY al.application_id,l.id", $ids);
    $auditCounts = $db->select("SELECT auditable_id AS application_id,auditable_type,count(*) AS rows FROM core.audit_logs WHERE auditable_id IN ($marks) GROUP BY auditable_id,auditable_type ORDER BY 1,2", $ids);
    $result = ['review_date' => '2026-11-24', 'transaction' => $guard, 'baseline_groups_sha256' => hash_file('sha256', $path),
        'groups' => $groups, 'current_source_links' => $currentLinks, 'applications' => $rows, 'dependencies' => $dependencies, 'documents' => $documents, 'lots' => $lots, 'polymorphic_audit_counts' => $auditCounts];
    $db->rollBack();
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}
