#Requires -Version 5.1
<#
.SYNOPSIS
    Applies the iNDECS PostgreSQL settings, client access rules and firewall rule on gis3.
.DESCRIPTION
    - Memory and logging settings via ALTER SYSTEM (stored in postgresql.auto.conf).
    - A managed block in pg_hba.conf: production app -> iNDECS only, staging app -> iNDECS_st only.
    - Restarts the PostgreSQL service.
    - Firewall: port 5432 open to the two application servers only. Offers to disable any
      other rule that opens 5432 more widely (the EDB installer may have added one).
    - Offers to exclude the data and backup folders from Microsoft Defender scanning.
    Safe to run again.
#>
. (Join-Path $PSScriptRoot 'Gis3Common.ps1')
Assert-Admin
$cfg = Get-Gis3Config
$env:PGPASSWORD = Read-ExistingPassword 'the postgres superuser'

# 1. Server settings
$settings = [ordered]@{
    listen_addresses           = '*'
    max_connections            = '150'
    shared_buffers             = $cfg.PgSharedBuffers
    effective_cache_size       = $cfg.PgCacheSize
    work_mem                   = '32MB'
    maintenance_work_mem       = '1GB'
    random_page_cost           = "$($cfg.PgRandomPageCost)"
    timezone                   = 'UTC'
    log_min_duration_statement = '2s'
    password_encryption        = 'scram-sha-256'
}
$sql = ($settings.Keys | ForEach-Object { "ALTER SYSTEM SET $_ = $(ConvertTo-SqlLiteral $settings[$_]);" }) -join "`n"
Invoke-Psql -Config $cfg -Sql $sql | Out-Null
Write-Host 'Server settings written to postgresql.auto.conf.' -ForegroundColor Green

# 2. pg_hba.conf managed block
$hbaPath = Join-Path $cfg.PgDataDir 'pg_hba.conf'
if (-not (Test-Path $hbaPath)) { throw "pg_hba.conf not found at $hbaPath" }
$begin = '# BEGIN iNDECS (managed by scripts/gis3/3-Configure-PostgreSQL.ps1)'
$end   = '# END iNDECS'
$block = @(
    $begin,
    ('host    "{0}"    {1}    {2}/32    scram-sha-256' -f $cfg.ProdDb, $cfg.ProdRole, $cfg.ProdAppIp),
    ('host    "{0}"    {1}    {2}/32    scram-sha-256' -f $cfg.StagingDb, $cfg.StagingRole, $cfg.StagingAppIp),
    $end
)
$lines = @(Get-Content $hbaPath)
$startIdx = [array]::IndexOf($lines, $begin)
$endIdx   = [array]::IndexOf($lines, $end)
if ($startIdx -ge 0 -and $endIdx -gt $startIdx) {
    $before = if ($startIdx -gt 0) { $lines[0..($startIdx - 1)] } else { @() }
    $after  = if ($endIdx -lt $lines.Count - 1) { $lines[($endIdx + 1)..($lines.Count - 1)] } else { @() }
    $lines = @($before) + $block + @($after)
} else {
    Copy-Item $hbaPath "$hbaPath.before-indecs" -Force
    $lines = @($lines) + '' + $block
}
Set-Content -Path $hbaPath -Value $lines -Encoding Ascii
Write-Host "pg_hba.conf updated (original kept as pg_hba.conf.before-indecs)." -ForegroundColor Green

# 3. Restart so listen_addresses and shared_buffers take effect
Write-Host "Restarting $($cfg.PgServiceName)..."
Restart-Service $cfg.PgServiceName
Start-Sleep -Seconds 3
$check = Invoke-Psql -Config $cfg -Sql "SELECT current_setting('listen_addresses') || ' / ' || current_setting('shared_buffers');"
Write-Host "Running with listen_addresses / shared_buffers = $check" -ForegroundColor Green
$hbaErrors = Invoke-Psql -Config $cfg -Sql "SELECT count(*) FROM pg_hba_file_rules WHERE error IS NOT NULL;"
if ($hbaErrors -ne '0') { Write-Warning 'pg_hba.conf has errors. Check: SELECT * FROM pg_hba_file_rules WHERE error IS NOT NULL;' }

# 4. Firewall
$ruleName = 'PostgreSQL iNDECS (5432)'
$apps = @($cfg.ProdAppIp, $cfg.StagingAppIp)
$existing = Get-NetFirewallRule -DisplayName $ruleName -ErrorAction SilentlyContinue
if ($existing) {
    $existing | Set-NetFirewallAddressFilter -RemoteAddress $apps
} else {
    New-NetFirewallRule -DisplayName $ruleName -Direction Inbound -Protocol TCP -LocalPort $cfg.PgPort `
        -RemoteAddress $apps -Action Allow -Profile Any | Out-Null
}
Write-Host "Firewall rule: $($cfg.PgPort) open to $($apps -join ', ')." -ForegroundColor Green
$off = Get-NetFirewallProfile | Where-Object { -not $_.Enabled }
if ($off) {
    Write-Warning ("Windows Firewall is OFF for: {0}. The rule above has no effect until IT turns it on, so any machine on the network can reach port {1}. pg_hba.conf still accepts only the two app servers." -f (($off.Name) -join ', '), $cfg.PgPort)
}

$wider = Get-NetFirewallRule -Direction Inbound -Enabled True -Action Allow -ErrorAction SilentlyContinue |
    Where-Object { $_.DisplayName -ne $ruleName -and (($_ | Get-NetFirewallPortFilter).LocalPort -contains "$($cfg.PgPort)") }
foreach ($rule in $wider) {
    $from = ($rule | Get-NetFirewallAddressFilter).RemoteAddress -join ','
    Write-Warning "Another rule also opens $($cfg.PgPort): '$($rule.DisplayName)' from $from"
    if (Confirm-Step "Disable '$($rule.DisplayName)'?") { $rule | Disable-NetFirewallRule; Write-Host 'Disabled.' }
}

# 5. Antivirus exclusions for database files (not for attachments)
try {
    $null = Get-MpComputerStatus -ErrorAction Stop
    $paths = @($cfg.PgDataDir, $cfg.BackupDir)
    $current = (Get-MpPreference).ExclusionPath
    $missing = $paths | Where-Object { $current -notcontains $_ }
    if ($missing -and (Confirm-Step "Exclude $($missing -join ' and ') from Microsoft Defender real-time scanning?")) {
        Add-MpPreference -ExclusionPath $missing
        Write-Host 'Exclusions added.' -ForegroundColor Green
    }
} catch {
    Write-Host 'Microsoft Defender not in use. Ask IT to exclude the data and backup folders in their antivirus.'
}
Write-Host 'Next: 4-New-IndecsDatabases.ps1'
