#Requires -Version 5.1
<#
.SYNOPSIS
    Read-only check of gis3 before installing PostgreSQL. Changes nothing.
.DESCRIPTION
    Reports OS, memory, disks, SQL Server / ArcGIS / PostgreSQL services, ports in use,
    SQL Server's memory cap, SMB state and shares. The report is also saved to
    C:\indecs-setup\gis3-check-<time>.txt so it can be shared.
    Run in an elevated PowerShell on gis3.
#>

$ErrorActionPreference = 'Continue'
$outDir = 'C:\indecs-setup'
New-Item -ItemType Directory -Force $outDir | Out-Null
$report = Join-Path $outDir ("gis3-check-{0}.txt" -f (Get-Date -Format 'yyyyMMdd-HHmm'))
Start-Transcript -Path $report | Out-Null

function Write-Section([string]$title) { Write-Host ''; Write-Host "=== $title ===" -ForegroundColor Cyan }

Write-Section 'Machine'
$os = Get-CimInstance Win32_OperatingSystem
$cs = Get-CimInstance Win32_ComputerSystem
"{0} {1} (build {2})" -f $os.Caption, $os.Version, $os.BuildNumber
"Host: {0}  Domain: {1}  Domain-joined: {2}" -f $env:COMPUTERNAME, $cs.Domain, $cs.PartOfDomain
"RAM: {0:N1} GB total, {1:N1} GB free now" -f ($cs.TotalPhysicalMemory / 1GB), ($os.FreePhysicalMemory * 1KB / 1GB)
Get-CimInstance Win32_Processor | ForEach-Object { "CPU: {0} ({1} cores, {2} threads)" -f $_.Name.Trim(), $_.NumberOfCores, $_.NumberOfLogicalProcessors }
"Virtual machine: {0}" -f ($cs.Model -match 'Virtual|VMware|KVM|Hyper-V')
"Model: {0} {1}" -f $cs.Manufacturer, $cs.Model

Write-Section 'Disks'
Get-Volume | Where-Object { $_.DriveLetter } | Sort-Object DriveLetter |
    Format-Table DriveLetter, FileSystemLabel, FileSystem,
        @{ n = 'SizeGB'; e = { [math]::Round($_.Size / 1GB, 1) } },
        @{ n = 'FreeGB'; e = { [math]::Round($_.SizeRemaining / 1GB, 1) } },
        @{ n = 'Free%';  e = { if ($_.Size) { [math]::Round(100 * $_.SizeRemaining / $_.Size) } } } -AutoSize | Out-String
'Physical disks:'
Get-PhysicalDisk | Format-Table DeviceId, FriendlyName, MediaType, BusType,
    @{ n = 'SizeGB'; e = { [math]::Round($_.Size / 1GB) } } -AutoSize | Out-String
'Which partition is on which disk:'
Get-Partition | Where-Object DriveLetter | Format-Table DriveLetter, DiskNumber,
    @{ n = 'SizeGB'; e = { [math]::Round($_.Size / 1GB, 1) } } -AutoSize | Out-String

Write-Section 'Services (SQL Server, ArcGIS, PostgreSQL)'
Get-Service | Where-Object { $_.Name -match 'MSSQL|SQLAgent|SQLServer|ArcGIS|postgres|pgsql' -or $_.DisplayName -match 'ArcGIS|PostgreSQL' } |
    Format-Table Name, DisplayName, Status, StartType -AutoSize | Out-String

Write-Section 'Ports in use'
foreach ($port in 1433, 5432, 9876, 445, 6443, 7443) {
    $conns = Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue
    if ($conns) {
        $procs = $conns | ForEach-Object { (Get-Process -Id $_.OwningProcess -ErrorAction SilentlyContinue).ProcessName } | Sort-Object -Unique
        "{0,-5} in use by {1}" -f $port, ($procs -join ', ')
    } else {
        "{0,-5} free" -f $port
    }
}
'(5432 must be free before installing. 9876 = ArcGIS Data Store PostgreSQL, leave it alone.)'

Write-Section 'SQL Server memory cap'
$sqlcmd = Get-Command sqlcmd.exe -ErrorAction SilentlyContinue
if ($sqlcmd) {
    $instances = (Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Microsoft SQL Server' -ErrorAction SilentlyContinue).InstalledInstances
    "Instances: {0}" -f ($instances -join ', ')
    foreach ($inst in $instances) {
        $server = if ($inst -eq 'MSSQLSERVER') { '.' } else { ".\$inst" }
        "Instance $server :"
        & sqlcmd.exe -S $server -E -h -1 -W -Q "SET NOCOUNT ON; SELECT 'max server memory (MB) = ' + CAST(value_in_use AS varchar(20)) FROM sys.configurations WHERE name = 'max server memory (MB)'; SELECT 'SQL Server using now (MB) = ' + CAST(physical_memory_in_use_kb/1024 AS varchar(20)) FROM sys.dm_os_process_memory;"
    }
    '(2147483647 means no cap: SQL Server will take nearly all RAM.)'
} else {
    'sqlcmd.exe not found on PATH. Check the cap in SSMS: Server Properties > Memory.'
}

Write-Section 'SMB'
$smb = Get-SmbServerConfiguration
"SMB1 enabled: {0}   SMB2/3 enabled: {1}   Encryption required: {2}" -f $smb.EnableSMB1Protocol, $smb.EnableSMB2Protocol, $smb.EncryptData
'Existing shares:'
Get-SmbShare | Format-Table Name, Path, Description -AutoSize | Out-String
'Inbound firewall rules for port 445 that are enabled:'
Get-NetFirewallRule -Direction Inbound -Enabled True -Action Allow -ErrorAction SilentlyContinue |
    Where-Object { ($_ | Get-NetFirewallPortFilter).LocalPort -contains '445' } |
    ForEach-Object {
        $addr = ($_ | Get-NetFirewallAddressFilter).RemoteAddress -join ','
        "  {0} [{1}] from {2}" -f $_.DisplayName, $_.Profile, $addr
    }

Write-Section 'Firewall profiles'
Get-NetFirewallProfile | Format-Table Name, Enabled, DefaultInboundAction -AutoSize | Out-String

Write-Section 'Antivirus'
try {
    $mp = Get-MpComputerStatus -ErrorAction Stop
    "Microsoft Defender real-time protection: {0}" -f $mp.RealTimeProtectionEnabled
    'Defender path exclusions: ' + ((Get-MpPreference).ExclusionPath -join ', ')
} catch {
    'Microsoft Defender not in use or not readable. Ask IT which antivirus runs on gis3.'
}

Write-Section 'Pending reboot'
$pending = (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending') -or
           (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired')
"Reboot pending: $pending"

Stop-Transcript | Out-Null
Write-Host ''
Write-Host "Report saved to $report" -ForegroundColor Green
