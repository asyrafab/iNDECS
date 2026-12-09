#Requires -Version 5.1
<#
.SYNOPSIS
    Creates the production and staging iNDECS databases and roles on gis3, with PostGIS.
.DESCRIPTION
    For each environment: a login role (not superuser), a database it owns, CONNECT allowed
    only for that role, and the postgis extension. Existing roles and databases are kept;
    pass -ResetPasswords to set new passwords on roles that already exist.
    Put each password in that application server's .env (DB_PASSWORD).
#>
param([switch]$ResetPasswords)
. (Join-Path $PSScriptRoot 'Gis3Common.ps1')
Assert-Admin
$cfg = Get-Gis3Config
$env:PGPASSWORD = Read-ExistingPassword 'the postgres superuser'

$environments = @(
    @{ Name = 'production'; Db = $cfg.ProdDb;    Role = $cfg.ProdRole;    App = $cfg.ProdAppIp },
    @{ Name = 'staging';    Db = $cfg.StagingDb; Role = $cfg.StagingRole; App = $cfg.StagingAppIp }
)

foreach ($e in $environments) {
    Write-Host ''
    Write-Host "== $($e.Name): database $($e.Db), role $($e.Role) ==" -ForegroundColor Cyan
    $roleLit = ConvertTo-SqlLiteral $e.Role
    $dbLit   = ConvertTo-SqlLiteral $e.Db
    $roleId  = '"' + $e.Role + '"'
    $dbId    = '"' + $e.Db + '"'

    $roleExists = (Invoke-Psql -Config $cfg -Sql "SELECT count(*) FROM pg_roles WHERE rolname = $roleLit;") -eq '1'
    if (-not $roleExists) {
        $pw = Read-NewPassword "role $($e.Role) ($($e.Name))" -AllowGenerate
        Invoke-Psql -Config $cfg -Sql "CREATE ROLE $roleId LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD $(ConvertTo-SqlLiteral $pw);" | Out-Null
        Write-Host "Role $($e.Role) created."
    } elseif ($ResetPasswords) {
        $pw = Read-NewPassword "role $($e.Role) ($($e.Name))" -AllowGenerate
        Invoke-Psql -Config $cfg -Sql "ALTER ROLE $roleId PASSWORD $(ConvertTo-SqlLiteral $pw);" | Out-Null
        Write-Host "Role $($e.Role) password changed."
    } else {
        Write-Host "Role $($e.Role) already exists; password unchanged."
    }

    $dbExists = (Invoke-Psql -Config $cfg -Sql "SELECT count(*) FROM pg_database WHERE datname = $dbLit;") -eq '1'
    if (-not $dbExists) {
        Invoke-Psql -Config $cfg -Sql "CREATE DATABASE $dbId OWNER $roleId ENCODING 'UTF8' TEMPLATE template0;" | Out-Null
        Write-Host "Database $($e.Db) created."
    } else {
        Write-Host "Database $($e.Db) already exists."
    }

    Invoke-Psql -Config $cfg -Sql "REVOKE CONNECT ON DATABASE $dbId FROM PUBLIC; GRANT CONNECT ON DATABASE $dbId TO $roleId;" | Out-Null
    Invoke-Psql -Config $cfg -Database $e.Db -Sql 'CREATE EXTENSION IF NOT EXISTS postgis;' | Out-Null
    $gis = Invoke-Psql -Config $cfg -Database $e.Db -Sql 'SELECT postgis_lib_version();'
    Write-Host "PostGIS $gis enabled in $($e.Db). Only $($e.Role) may connect (from $($e.App))." -ForegroundColor Green
}

Write-Host ''
Write-Host 'Set on each application server, then run: php artisan config:cache && php artisan migrate --force'
Write-Host ("  production {0}: DB_HOST=gis3.mbsp.gov.my DB_PORT={1} DB_DATABASE={2} DB_USERNAME={3}" -f $cfg.ProdAppIp, $cfg.PgPort, $cfg.ProdDb, $cfg.ProdRole)
Write-Host ("  staging    {0}: DB_HOST=gis3.mbsp.gov.my DB_PORT={1} DB_DATABASE={2} DB_USERNAME={3}" -f $cfg.StagingAppIp, $cfg.PgPort, $cfg.StagingDb, $cfg.StagingRole)
Write-Host 'Next: 5-New-FileShares.ps1'
