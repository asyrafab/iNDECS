#Requires -Version 5.1
<#
.SYNOPSIS
    Nightly iNDECS backup on gis3. Installed to C:\indecs-backup by 6-Install-Backup.ps1
    and run by the scheduled task "iNDECS backup" as SYSTEM.
.DESCRIPTION
    1. pg_dump (custom format) of the production and staging databases to BackupDir.
    2. Copies each dump to BackupCopyTo, if set.
    3. Copies new and changed production attachments to BackupCopyTo\files\production.
       Deletions are not copied, so a mistake on gis3 can still be recovered.
    4. Removes dumps older than ProdKeepDays / StagingKeepDays, and logs older than 60 days.
    Exits with code 1 on any failure, so Task Scheduler shows the run as failed.
#>
$ErrorActionPreference = 'Stop'
$base = 'C:\indecs-backup'
$cfg  = Import-PowerShellDataFile (Join-Path $base 'gis3.config.psd1')
$env:PGPASSFILE = Join-Path $base 'pgpass.conf'
$logDir = Join-Path $base 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$stamp = Get-Date -Format 'yyyyMMdd-HHmm'
Start-Transcript -Path (Join-Path $logDir "backup-$stamp.log") | Out-Null

$failed = $false
try {
    $pgDump = Join-Path $cfg.PgPrefix 'bin\pg_dump.exe'
    $keep = @{ $cfg.ProdDb = $cfg.ProdKeepDays; $cfg.StagingDb = $cfg.StagingKeepDays }
    $copyTo = $cfg.BackupCopyTo
    if (-not $copyTo) { Write-Warning 'BackupCopyTo is empty: backups exist on gis3 only.' }

    foreach ($db in $keep.Keys) {
        $dir = Join-Path $cfg.BackupDir $db
        New-Item -ItemType Directory -Force $dir | Out-Null
        $file = Join-Path $dir "$db-$stamp.dump"

        Write-Host "Dumping $db to $file"
        $ErrorActionPreference = 'Continue'
        & $pgDump -h 127.0.0.1 -p $cfg.PgPort -U postgres -d $db -Fc -f $file 2>&1 | ForEach-Object { "$_" }
        $code = $LASTEXITCODE
        $ErrorActionPreference = 'Stop'
        if ($code -ne 0) { throw "pg_dump $db failed with exit code $code" }
        Write-Host ("  {0:N1} MB" -f ((Get-Item $file).Length / 1MB))

        $dirs = @($dir)
        if ($copyTo) {
            $remote = Join-Path $copyTo "db\$db"
            New-Item -ItemType Directory -Force $remote | Out-Null
            Copy-Item $file $remote
            Write-Host "  copied to $remote"
            $dirs += $remote
        }
        foreach ($d in $dirs) {
            Get-ChildItem $d -Filter "$db-*.dump" |
                Where-Object LastWriteTime -lt (Get-Date).AddDays(-$keep[$db]) |
                ForEach-Object { Write-Host "  removing old $($_.FullName)"; Remove-Item $_.FullName }
        }
    }

    if ($copyTo) {
        $src = Join-Path $cfg.FilesDir 'production'
        $dst = Join-Path $copyTo 'files\production'
        Write-Host "Copying attachments $src -> $dst"
        $roboLog = Join-Path $logDir "robocopy-$stamp.log"
        & robocopy.exe $src $dst /E /XO /R:2 /W:10 /NP /NDL /NFL "/LOG+:$roboLog" | Out-Null
        if ($LASTEXITCODE -ge 8) { throw "robocopy failed with exit code $LASTEXITCODE" }
    }

    Get-ChildItem $logDir -File | Where-Object LastWriteTime -lt (Get-Date).AddDays(-60) | Remove-Item
    Write-Host 'Backup finished.'
} catch {
    $failed = $true
    Write-Host "BACKUP FAILED: $_"
} finally {
    Stop-Transcript | Out-Null
}
if ($failed) { exit 1 }
