<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;

// Metadata only. Does not query business rows or run migrations/seeds.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app['db']->connection();
if ($db->getDriverName() !== 'pgsql') {
    throw new RuntimeException('This review requires the existing PostgreSQL connection.');
}
$db->beginTransaction();
try {
    $db->statement('SET TRANSACTION READ ONLY');
    $db->statement("SET LOCAL statement_timeout = '30s'");
    $schemas = "('core','perancang','bangunan','kejuruteraan','landskap','integration','ai','airs','public','catalogue','application')";
    $result = [
        'review_date' => '2026-11-24',
        'scope' => 'Current configured PostgreSQL metadata; no business rows. public excludes extension-owned tables.',
        'available_relations' => $db->select("SELECT n.nspname AS table_schema,c.relname AS table_name FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE c.relkind IN ('r','p') AND n.nspname NOT IN ('pg_catalog','information_schema') AND n.nspname NOT LIKE 'pg_toast%' AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid=c.oid AND d.deptype='e') ORDER BY 1,2"),
        'columns' => $db->select("SELECT c.table_schema, c.table_name, c.ordinal_position, c.column_name, c.data_type, c.udt_name, c.character_maximum_length, c.numeric_precision, c.numeric_scale, c.datetime_precision, c.is_nullable, c.column_default, c.is_identity, col_description(t.oid,c.ordinal_position) AS description FROM information_schema.columns c JOIN pg_namespace n ON n.nspname=c.table_schema JOIN pg_class t ON t.relnamespace=n.oid AND t.relname=c.table_name AND t.relkind IN ('r','p') WHERE c.table_schema IN $schemas AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid=t.oid AND d.deptype='e') ORDER BY c.table_schema,c.table_name,c.ordinal_position"),
        'constraints' => $db->select("SELECT n.nspname AS table_schema,t.relname AS table_name,c.conname AS constraint_name,c.contype AS constraint_type,pg_get_constraintdef(c.oid) AS definition FROM pg_constraint c JOIN pg_class t ON t.oid=c.conrelid JOIN pg_namespace n ON n.oid=t.relnamespace WHERE n.nspname IN $schemas AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid=t.oid AND d.deptype='e') ORDER BY 1,2,3"),
        'indexes' => $db->select("SELECT schemaname AS table_schema,tablename AS table_name,indexname,indexdef FROM pg_indexes WHERE schemaname IN $schemas AND tablename NOT IN ('spatial_ref_sys') ORDER BY 1,2,3"),
        'geometry_columns' => $db->select("SELECT f_table_schema,f_table_name,f_geometry_column,coord_dimension,srid,type FROM geometry_columns WHERE f_table_schema IN $schemas ORDER BY 1,2,3"),
        'geography_columns' => $db->select("SELECT f_table_schema,f_table_name,f_geography_column,coord_dimension,srid,type FROM geography_columns WHERE f_table_schema IN $schemas ORDER BY 1,2,3"),
        'applied_migrations' => $db->table('migrations')->orderBy('migration')->pluck('migration')->all(),
    ];
    $db->rollBack();
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}
