#Requires -Version 5.1
<#
.SYNOPSIS
    Caps SQL Server's memory so PostgreSQL gets its share of gis3's RAM.
.DESCRIPTION
    Shows the current cap and asks before changing it. The change applies at once;
    no restart is needed. SQL Server gives memory back gradually.
    The value comes from SqlMaxMemoryMB in gis3.config.psd1.
#>
. (Join-Path $PSScriptRoot 'Gis3Common.ps1')
Assert-Admin
$cfg = Get-Gis3Config

if (-not (Get-Command sqlcmd.exe -ErrorAction SilentlyContinue)) {
    throw 'sqlcmd.exe not found. Set the cap in SSMS instead: Server Properties > Memory > Maximum server memory (MB).'
}

$query = "SET NOCOUNT ON; SELECT CAST(value_in_use AS int) FROM sys.configurations WHERE name = 'max server memory (MB)';"
# Collect all output before looking at it: cutting the pipeline short (Select-Object -First)
# kills sqlcmd and makes its exit code non-zero.
$output = @(& sqlcmd.exe -S $cfg.SqlInstance -E -h -1 -W -b -Q $query)
$code = $LASTEXITCODE
$current = ($output | Where-Object { "$_".Trim() -match '^\d+$' } | Select-Object -First 1)
if ($code -ne 0 -or -not $current) {
    throw "Could not read the setting from SQL Server instance $($cfg.SqlInstance) (exit $code):`n$($output -join "`n")"
}
$current = "$current".Trim()

Write-Host "SQL Server instance $($cfg.SqlInstance): max server memory is now $current MB."
if ($current -eq '2147483647') { Write-Host '(That means no cap.)' }
Write-Host "Target: $($cfg.SqlMaxMemoryMB) MB."

if ([int]$current -eq $cfg.SqlMaxMemoryMB) { Write-Host 'Already set. Nothing to do.' -ForegroundColor Green; return }
if (-not (Confirm-Step "Set max server memory to $($cfg.SqlMaxMemoryMB) MB?")) { Write-Host 'Not changed.'; return }

$set = "EXEC sp_configure 'show advanced options', 1; RECONFIGURE; EXEC sp_configure 'max server memory (MB)', $($cfg.SqlMaxMemoryMB); RECONFIGURE;"
& sqlcmd.exe -S $cfg.SqlInstance -E -b -Q $set
if ($LASTEXITCODE -ne 0) { throw 'sp_configure failed.' }
Write-Host "Done. Check ArcGIS still works normally over the next day." -ForegroundColor Green
