#Requires -Version 5.1
<#
.SYNOPSIS
    Loads a pg_dump of iNDECS (for example the development database) into a database on gis3.
.DESCRIPTION
    - Makes the extensions iNDECS uses (postgis, pg_trgm, btree_gist) as postgres first.
    - Restores everything else as the application role, so the role owns every table, as with migrate.
    - Refuses to load into a database that already has tables, unless -Replace is given; then the database
      is dropped and made again (owner, CONNECT rights, extensions) before loading.
    - Runs ANALYZE and prints a short summary.
    Make the dump on the source machine with:
      pg_dump -Fc --no-owner --no-privileges -h <host> -p <port> -U <user> -d <db> -f iNDECS.dump
.PARAMETER DumpFile
    Path to the custom-format dump (pg_dump -Fc).
.PARAMETER Target
    production (default: database iNDECS, role indecs) or staging (iNDECS_st, indecs_st).
.PARAMETER Replace
    Drop the target database and make it again if it already has tables. Everything in it is lost.
.EXAMPLE
    .\7-Restore-IndecsDump.ps1 -DumpFile C:\indecs-setup\iNDECS-dev-20261209.dump
#>
param(
    [Parameter(Mandatory)] [string]$DumpFile,
    [ValidateSet('production', 'staging')] [string]$Target = 'production',
    [switch]$Replace
)
. (Join-Path $PSScriptRoot 'Gis3Common.ps1')
Assert-Admin
$cfg = Get-Gis3Config

if (-not $DumpFile -or -not (Test-Path $DumpFile -PathType Leaf)) { throw "Dump file not found: $DumpFile" }
$DumpFile = (Resolve-Path $DumpFile).Path

if ($Target -eq 'production') { $db = $cfg.ProdDb; $role = $cfg.ProdRole } else { $db = $cfg.StagingDb; $role = $cfg.StagingRole }
$dbLit = ConvertTo-SqlLiteral $db
$dbId = '"' + $db + '"'
$roleId = '"' + $role + '"'
$bin = Join-Path $cfg.PgPrefix 'bin'
$pgRestore = Join-Path $bin 'pg_restore.exe'
$extensions = @('postgis', 'pg_trgm', 'btree_gist')

$env:PGPASSWORD = Read-ExistingPassword 'the postgres superuser'

# Runs a native PostgreSQL tool; Windows PowerShell 5.1 would turn its stderr into errors.
function Invoke-PgTool([string]$exe, [string[]]$arguments) {
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $out = & $exe @arguments 2>&1
        $code = $LASTEXITCODE
    } finally { $ErrorActionPreference = $previous }
    [pscustomobject]@{ Code = $code; Text = (($out | ForEach-Object { "$_" }) -join "`n") }
}

$check = Invoke-PgTool $pgRestore @('-l', $DumpFile)
if ($check.Code -ne 0) { throw "Not a readable pg_dump custom-format file:`n$($check.Text)" }
$toc = $check.Text -split "`n"
$source = ($toc | Where-Object { $_ -match '^;\s+(Dumped from database version|dbname):' } | ForEach-Object { $_.TrimStart(';').Trim() }) -join ', '
Write-Host "Dump: $DumpFile ($([int]((Get-Item $DumpFile).Length / 1MB)) MB)"
Write-Host "      $source"
Write-Host "Into: database $db on this server, owned by $role ($Target)"

# Is the target empty? Count tables and views that do not belong to an extension.
$existsSql = "SELECT count(*) FROM pg_database WHERE datname = $dbLit;"
$dbExists = (Invoke-Psql -Config $cfg -Sql $existsSql) -eq '1'
$tables = 0
if ($dbExists) {
    $tables = [int](Invoke-Psql -Config $cfg -Database $db -Sql @"
SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE c.relkind IN ('r','p','v','m') AND n.nspname <> 'information_schema' AND n.nspname NOT LIKE 'pg\_%'
  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e');
"@)
}
if ($tables -gt 0 -and -not $Replace) {
    throw "Database $db already has $tables tables. Re-run with -Replace to drop it and load the dump instead."
}
if (-not (Confirm-Step "Load the dump into $db$(if ($tables -gt 0) { " (DROPS the existing $tables tables first)" })?")) { return }

if ($tables -gt 0) {
    Invoke-Psql -Config $cfg -Sql "DROP DATABASE $dbId WITH (FORCE);" | Out-Null
    $dbExists = $false
    Write-Host "Dropped $db."
}
if (-not $dbExists) {
    Invoke-Psql -Config $cfg -Sql "CREATE DATABASE $dbId OWNER $roleId ENCODING 'UTF8' TEMPLATE template0;" | Out-Null
    Invoke-Psql -Config $cfg -Sql "REVOKE CONNECT ON DATABASE $dbId FROM PUBLIC; GRANT CONNECT ON DATABASE $dbId TO $roleId;" | Out-Null
    Write-Host "Created $db."
}
foreach ($ext in $extensions) {
    Invoke-Psql -Config $cfg -Database $db -Sql "CREATE EXTENSION IF NOT EXISTS $ext;" | Out-Null
}

# Skip what postgres makes itself: the extensions and their comments. spatial_ref_sys rows are loaded
# separately as postgres after the main restore.
$skipped = @()
$list = foreach ($line in $toc) {
    if ($line -match '^\d+;\s+\d+\s+\d+\s+(EXTENSION -|COMMENT - EXTENSION|TABLE DATA public spatial_ref_sys)') {
        $skipped += $line.Trim()
        ";$line"
    } else { $line }
}
$listFile = Join-Path $env:TEMP "indecs-restore-$([guid]::NewGuid().ToString('N')).list"
[IO.File]::WriteAllLines($listFile, [string[]]$list, (New-Object System.Text.UTF8Encoding($false)))
Write-Host "Skipping $($skipped.Count) entries already handled by postgres:"
$skipped | ForEach-Object { Write-Host "  $_" }

Write-Host "Restoring as $role. This takes several minutes for a few GB..."
$started = Get-Date
$restore = Invoke-PgTool $pgRestore @(
    '-h', '127.0.0.1', '-p', "$($cfg.PgPort)", '-U', 'postgres', '-d', $db,
    "--role=$role", '--no-owner', '--no-privileges', '--exit-on-error', '-j', '4',
    '-L', $listFile, $DumpFile
)
Remove-Item $listFile -ErrorAction SilentlyContinue
if ($restore.Code -ne 0) {
    throw "pg_restore failed (exit $($restore.Code)). The database $db is part-loaded; fix the cause and re-run with -Replace.`n$($restore.Text)"
}
Write-Host ("Restore finished in {0:N0} minutes." -f ((Get-Date) - $started).TotalMinutes) -ForegroundColor Green

# The custom MBSP SRIDs (990001, 990002) live in PostGIS's spatial_ref_sys, which only postgres may write.
if ($skipped -match 'TABLE DATA public spatial_ref_sys') {
    $srs = Invoke-PgTool $pgRestore @(
        '-h', '127.0.0.1', '-p', "$($cfg.PgPort)", '-U', 'postgres', '-d', $db,
        '--data-only', '-n', 'public', '-t', 'spatial_ref_sys', '--exit-on-error', $DumpFile
    )
    if ($srs.Code -ne 0) { throw "Loading the custom SRIDs into spatial_ref_sys failed:`n$($srs.Text)" }
    $custom = Invoke-Psql -Config $cfg -Database $db -Sql "SELECT string_agg(srid::text, ', ' ORDER BY srid) FROM spatial_ref_sys WHERE auth_name = 'MBSP';"
    Write-Host "Custom SRIDs loaded: $custom"
}

Write-Host 'Running ANALYZE...'
Invoke-Psql -Config $cfg -Database $db -Sql 'ANALYZE;' | Out-Null

$summary = Invoke-Psql -Config $cfg -Database $db -Sql @"
SELECT 'size ' || pg_size_pretty(pg_database_size(current_database()))
UNION ALL SELECT 'schemas ' || count(*) FROM pg_namespace WHERE nspname <> 'information_schema' AND nspname NOT LIKE 'pg\_%'
UNION ALL SELECT 'tables ' || count(*) FROM pg_tables WHERE schemaname <> 'information_schema' AND schemaname NOT LIKE 'pg\_%'
UNION ALL SELECT 'tables not owned by $role ' || count(*) FROM pg_tables WHERE schemaname <> 'information_schema' AND schemaname NOT LIKE 'pg\_%' AND tableowner <> $(ConvertTo-SqlLiteral $role) AND tablename <> 'spatial_ref_sys'
UNION ALL SELECT 'migrations ' || (SELECT count(*) FROM public.migrations)
UNION ALL SELECT 'postgis ' || postgis_lib_version();
"@
$summary -split "`n" | ForEach-Object { Write-Host "  $_" }
Write-Host "Done. Compare the counts with the source database." -ForegroundColor Green
