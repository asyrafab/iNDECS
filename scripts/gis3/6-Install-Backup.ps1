#Requires -Version 5.1
<#
.SYNOPSIS
    Installs the nightly iNDECS backup on gis3.
.DESCRIPTION
    - Copies Backup-Indecs.ps1 and gis3.config.psd1 to C:\indecs-backup.
    - Writes C:\indecs-backup\pgpass.conf with the postgres password, readable by
      Administrators and SYSTEM only.
    - Registers the scheduled task "iNDECS backup", daily at 01:00, running as SYSTEM.
    - Offers to run it once now.
    If BackupCopyTo is set, the computer account (GIS3$) needs write access to that share,
    because the task runs as SYSTEM. Re-run this script after editing gis3.config.psd1.
#>
. (Join-Path $PSScriptRoot 'Gis3Common.ps1')
Assert-Admin
$cfg = Get-Gis3Config
$base = 'C:\indecs-backup'

New-Item -ItemType Directory -Force $base, $cfg.BackupDir | Out-Null
& icacls.exe $base /inheritance:r /grant:r '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-18:(OI)(CI)F' | Out-Null
if ($LASTEXITCODE -ne 0) { throw "icacls failed on $base" }

Copy-Item (Join-Path $PSScriptRoot 'Backup-Indecs.ps1') $base -Force
Copy-Item (Join-Path $PSScriptRoot 'gis3.config.psd1') $base -Force

$pgpass = Join-Path $base 'pgpass.conf'
if (-not (Test-Path $pgpass) -or (Confirm-Step 'pgpass.conf exists. Replace the stored postgres password?')) {
    $pw = Read-ExistingPassword 'the postgres superuser'
    $escaped = $pw.Replace('\', '\\').Replace(':', '\:')
    Set-Content -Path $pgpass -Value "127.0.0.1:$($cfg.PgPort):*:postgres:$escaped" -Encoding Ascii
    Write-Host 'pgpass.conf written (Administrators and SYSTEM only).'
}

$action  = New-ScheduledTaskAction -Execute 'powershell.exe' `
    -Argument "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$base\Backup-Indecs.ps1`""
$trigger = New-ScheduledTaskTrigger -Daily -At '01:00'
$settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit (New-TimeSpan -Hours 4) -StartWhenAvailable
Register-ScheduledTask -TaskName 'iNDECS backup' -Action $action -Trigger $trigger -Settings $settings `
    -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
Write-Host "Scheduled task 'iNDECS backup' registered: daily 01:00 as SYSTEM." -ForegroundColor Green

if (-not $cfg.BackupCopyTo) {
    Write-Warning 'BackupCopyTo is empty, so backups stay on gis3 only. Set it in gis3.config.psd1 when IT provides a share, then re-run this script.'
}

if (Confirm-Step 'Run the backup once now?') {
    Start-ScheduledTask -TaskName 'iNDECS backup'
    do { Start-Sleep -Seconds 5 } while ((Get-ScheduledTask -TaskName 'iNDECS backup').State -eq 'Running')
    $result = (Get-ScheduledTaskInfo -TaskName 'iNDECS backup').LastTaskResult
    if ($result -eq 0) {
        Write-Host 'Backup succeeded.' -ForegroundColor Green
    } else {
        Write-Warning "Backup failed (result $result). See the newest log in $base\logs."
    }
}
