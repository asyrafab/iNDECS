#Requires -Version 5.1
<#
.SYNOPSIS
    Installs PostgreSQL (EDB installer, unattended) and then PostGIS on gis3.
.PARAMETER PostgresInstaller
    Path to the EDB installer, e.g. C:\indecs-setup\postgresql-18.6-1-windows-x64.exe
    (from https://www.enterprisedb.com/downloads/postgres-postgresql-downloads).
.PARAMETER PostgisInstaller
    Path to the PostGIS bundle for PostgreSQL 18, e.g. C:\indecs-setup\postgis-bundle-pg18x64-setup-3.6.2-1.exe
    (from https://download.osgeo.org/postgis/windows/pg18/). It opens its own window: choose the
    PostgreSQL 18 folder and untick "Create spatial database".
.EXAMPLE
    .\2-Install-PostgreSQL.ps1 -PostgresInstaller C:\indecs-setup\postgresql-18.6-1-windows-x64.exe -PostgisInstaller C:\indecs-setup\postgis-bundle-pg18x64-setup-3.6.2-1.exe
#>
param(
    [Parameter(Mandatory)] [string]$PostgresInstaller,
    [string]$PostgisInstaller
)
. (Join-Path $PSScriptRoot 'Gis3Common.ps1')
Assert-Admin
$cfg = Get-Gis3Config

# Checks before touching anything
if (-not (Test-Path $PostgresInstaller -PathType Leaf)) { throw "Installer not found: $PostgresInstaller" }
# A wildcard such as (Get-Item C:\indecs-setup\postgis*.exe).FullName that matches nothing passes an empty
# value here; stop instead of silently skipping PostGIS.
if ($PSBoundParameters.ContainsKey('PostgisInstaller') -and -not $PostgisInstaller) {
    throw 'The -PostgisInstaller path is empty: the file name or wildcard matched nothing. Check the name with: Get-ChildItem C:\indecs-setup'
}
if ($PostgisInstaller -and -not (Test-Path $PostgisInstaller -PathType Leaf)) { throw "PostGIS installer not found: $PostgisInstaller" }
if (-not $PostgisInstaller) {
    Write-Warning 'No -PostgisInstaller given: PostGIS will not be installed. Run the PostGIS bundle yourself before 4-New-IndecsDatabases.ps1.'
}
if (Get-Service $cfg.PgServiceName -ErrorAction SilentlyContinue) {
    throw "Service $($cfg.PgServiceName) already exists. PostgreSQL is already installed; go to 3-Configure-PostgreSQL.ps1."
}
if (Get-NetTCPConnection -LocalPort $cfg.PgPort -State Listen -ErrorAction SilentlyContinue) {
    throw "Port $($cfg.PgPort) is already in use. Run 0-Check-Gis3.ps1 to see what holds it."
}
$dataDrive = Split-Path $cfg.PgDataDir -Qualifier
if (-not (Test-Path "$dataDrive\")) { throw "Drive $dataDrive does not exist. Edit PgDataDir in gis3.config.psd1." }
if ((Test-Path $cfg.PgDataDir) -and (Get-ChildItem $cfg.PgDataDir -Force | Select-Object -First 1)) {
    throw "$($cfg.PgDataDir) exists and is not empty. Choose another PgDataDir or empty it."
}

Write-Host "Installing PostgreSQL $($cfg.PgVersion):"
Write-Host "  program  $($cfg.PgPrefix)"
Write-Host "  data     $($cfg.PgDataDir)"
Write-Host "  service  $($cfg.PgServiceName), port $($cfg.PgPort)"
if (-not (Confirm-Step 'Continue?')) { return }

$superPassword = Read-NewPassword 'the postgres superuser' -AllowGenerate
if ($superPassword -match '["\s]') { throw 'The installer cannot take a password with spaces or double quotes. Choose another.' }

$arguments = @(
    '--mode', 'unattended',
    '--unattendedmodeui', 'minimal',
    '--superpassword', "`"$superPassword`"",
    '--servicename', $cfg.PgServiceName,
    '--serverport', $cfg.PgPort,
    '--prefix', "`"$($cfg.PgPrefix)`"",
    '--datadir', "`"$($cfg.PgDataDir)`"",
    '--disable-components', 'stackbuilder',
    '--install_runtimes', '1'
)
Write-Host 'Running the EDB installer. This takes a few minutes...'
$proc = Start-Process -FilePath $PostgresInstaller -ArgumentList $arguments -Wait -PassThru
if ($proc.ExitCode -ne 0) {
    throw "EDB installer exited with code $($proc.ExitCode). Its log is in $env:TEMP (install-postgresql.log)."
}

Set-Service $cfg.PgServiceName -StartupType Automatic
if ((Get-Service $cfg.PgServiceName).Status -ne 'Running') { Start-Service $cfg.PgServiceName }
$env:PGPASSWORD = $superPassword
$version = Invoke-Psql -Config $cfg -Sql 'SELECT version();'
Write-Host "PostgreSQL is running: $version" -ForegroundColor Green

if ($PostgisInstaller) {
    Write-Host ''
    Write-Host 'Opening the PostGIS installer. In its window:' -ForegroundColor Cyan
    Write-Host "  - install into $($cfg.PgPrefix)"
    Write-Host '  - untick "Create spatial database" (iNDECS databases are made by 4-New-IndecsDatabases.ps1)'
    Write-Host '  - answer Yes to the questions about GDAL and raster drivers only if you need them'
    Start-Process -FilePath $PostgisInstaller -Wait
}

$postgis = Invoke-Psql -Config $cfg -Sql "SELECT coalesce((SELECT default_version FROM pg_available_extensions WHERE name = 'postgis'), 'missing');"
if ($postgis -eq 'missing') {
    Write-Warning 'PostGIS is not available yet. Run the PostGIS bundle installer, then check again.'
} else {
    Write-Host "PostGIS $postgis is available." -ForegroundColor Green
}
Write-Host 'Next: 3-Configure-PostgreSQL.ps1'
