#Requires -Version 5.1
<#
.SYNOPSIS
    Creates the interim attachment shares on gis3 (until the Synology NAS arrives).
.DESCRIPTION
    - Folders <FilesDir>\production and <FilesDir>\staging.
    - Local accounts svc_indecs_files and svc_indecs_files_st (password never expires).
    - NTFS: each account gets Modify on its own folder only; Administrators and SYSTEM keep Full.
    - SMB shares indecs-files and indecs-files-st, each writable by its own account only.
    - Shadow copies of the files drive, twice a day, to recover files deleted by mistake.
    It does not change SMB1 or existing firewall rules, because other systems on gis3 may rely
    on them; it reports their state instead. Safe to run again.
#>
. (Join-Path $PSScriptRoot 'Gis3Common.ps1')
Assert-Admin
$cfg = Get-Gis3Config

$drive = Split-Path $cfg.FilesDir -Qualifier
if (-not (Test-Path "$drive\")) { throw "Drive $drive does not exist. Edit FilesDir in gis3.config.psd1." }

$adminsSid = '*S-1-5-32-544'
$systemSid = '*S-1-5-18'

# Parent folder: administrators and SYSTEM only
New-Item -ItemType Directory -Force $cfg.FilesDir | Out-Null
& icacls.exe $cfg.FilesDir /inheritance:r /grant:r "${adminsSid}:(OI)(CI)F" "${systemSid}:(OI)(CI)F" | Out-Null
if ($LASTEXITCODE -ne 0) { throw "icacls failed on $($cfg.FilesDir)" }

$shares = @(
    @{ Name = 'production'; Share = $cfg.ProdShareName;    User = $cfg.ProdShareUser },
    @{ Name = 'staging';    Share = $cfg.StagingShareName; User = $cfg.StagingShareUser }
)

foreach ($s in $shares) {
    Write-Host ''
    Write-Host "== $($s.Name): share $($s.Share), account $($s.User) ==" -ForegroundColor Cyan
    $path = Join-Path $cfg.FilesDir $s.Name
    New-Item -ItemType Directory -Force $path | Out-Null
    foreach ($sub in 'private', 'public', 'output') { New-Item -ItemType Directory -Force (Join-Path $path $sub) | Out-Null }

    if (-not (Get-LocalUser -Name $s.User -ErrorAction SilentlyContinue)) {
        $pw = Read-NewPassword "local account $($s.User) ($($s.Name) app server mount)" -AllowGenerate
        $secure = ConvertTo-SecureString $pw -AsPlainText -Force
        New-LocalUser -Name $s.User -Password $secure -PasswordNeverExpires -UserMayNotChangePassword `
            -Description "iNDECS $($s.Name) attachments share (SMB only)" | Out-Null
        Write-Host "Account $($s.User) created. Put its password in /etc/indecs-files.cred on the $($s.Name) app server."
    } else {
        Write-Host "Account $($s.User) already exists; password unchanged."
    }

    $account = "$env:COMPUTERNAME\$($s.User)"
    & icacls.exe $path /inheritance:r /grant:r "${adminsSid}:(OI)(CI)F" "${systemSid}:(OI)(CI)F" "${account}:(OI)(CI)M" | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "icacls failed on $path" }

    if (-not (Get-SmbShare -Name $s.Share -ErrorAction SilentlyContinue)) {
        New-SmbShare -Name $s.Share -Path $path -ChangeAccess $account -FullAccess 'Administrators' `
            -Description "iNDECS $($s.Name) attachments (interim until NAS)" | Out-Null
        Write-Host "Share \\$env:COMPUTERNAME\$($s.Share) created."
    } else {
        Write-Host "Share $($s.Share) already exists."
    }
    Write-Host "$path ready: only $account (and administrators) can write." -ForegroundColor Green
}

# Shadow copies on the files drive
Write-Host ''
if (Confirm-Step "Turn on shadow copies for $drive (up to $($cfg.ShadowMaxSize), taken 07:00 and 12:00)?") {
    $ErrorActionPreference = 'Continue'
    & vssadmin.exe add shadowstorage "/for=$drive" "/on=$drive" "/maxsize=$($cfg.ShadowMaxSize)" 2>&1 | Out-Null
    if ($LASTEXITCODE -ne 0) { & vssadmin.exe resize shadowstorage "/for=$drive" "/on=$drive" "/maxsize=$($cfg.ShadowMaxSize)" 2>&1 | Out-Null }
    $vssCode = $LASTEXITCODE
    $ErrorActionPreference = 'Stop'
    if ($vssCode -ne 0) { Write-Warning "vssadmin could not set shadow storage for $drive (exit $vssCode). Set it in the drive's Properties > Shadow Copies." }
    $taskName = "iNDECS shadow copy $($drive.TrimEnd(':'))"
    $cmd = "(Get-WmiObject -List Win32_ShadowCopy).Create('$drive\','ClientAccessible') | Out-Null"
    $action  = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -NonInteractive -Command `"$cmd`""
    $triggers = @((New-ScheduledTaskTrigger -Daily -At '07:00'), (New-ScheduledTaskTrigger -Daily -At '12:00'))
    Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $triggers -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
    Write-Host "Scheduled task '$taskName' registered." -ForegroundColor Green
}

# Report only
Write-Host ''
$smb = Get-SmbServerConfiguration
if ($smb.EnableSMB1Protocol) {
    Write-Warning 'SMB1 is still on. The app servers use SMB 3. Ask IT whether anything else on gis3 needs SMB1; if not, turn it off.'
}
Write-Host 'Port 445 is reachable from the MBSP network already; access is controlled by the two accounts above.'
Write-Host 'Next: mount the share on each app server (runbook section 6.2), then 6-Install-Backup.ps1 here.'
