# Shared helpers for the gis3 setup scripts. Dot-source it; do not run it directly.

$ErrorActionPreference = 'Stop'
$OutputEncoding = New-Object System.Text.UTF8Encoding($false)

function Assert-Admin {
    $id = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($id)
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run this script in an elevated PowerShell (Run as administrator).'
    }
}

function Get-Gis3Config {
    $path = Join-Path $PSScriptRoot 'gis3.config.psd1'
    if (-not (Test-Path $path)) { throw "Settings file not found: $path" }
    Import-PowerShellDataFile $path
}

function Confirm-Step([string]$question) {
    $answer = Read-Host "$question [y/N]"
    return ($answer -match '^(y|yes)$')
}

function ConvertTo-PlainText([Security.SecureString]$secure) {
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
}

# Asks for a password twice. With -AllowGenerate, an empty answer generates one and prints it once.
function Read-NewPassword([string]$label, [switch]$AllowGenerate) {
    while ($true) {
        $hint = ''
        if ($AllowGenerate) { $hint = ' (press Enter to generate one)' }
        $first = ConvertTo-PlainText (Read-Host "New password for $label$hint" -AsSecureString)
        if ($AllowGenerate -and $first -eq '') {
            $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789'
            $bytes = New-Object byte[] 32
            [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
            $generated = -join ($bytes | ForEach-Object { $chars[$_ % $chars.Length] })
            Write-Host "Generated password for ${label}: $generated" -ForegroundColor Yellow
            Write-Host 'Store it in the password vault now. It is not shown again.' -ForegroundColor Yellow
            return $generated
        }
        if ($first.Length -lt 16) { Write-Warning 'Use at least 16 characters.'; continue }
        $second = ConvertTo-PlainText (Read-Host "Repeat password for $label" -AsSecureString)
        if ($first -ceq $second) { return $first }
        Write-Warning 'The two entries differ. Try again.'
    }
}

function Read-ExistingPassword([string]$label) {
    ConvertTo-PlainText (Read-Host "Password for $label" -AsSecureString)
}

# Runs SQL through psql as the postgres superuser on this server. SQL is sent on stdin,
# so passwords inside it never appear on a command line.
function Invoke-Psql {
    param(
        [Parameter(Mandatory)] [hashtable]$Config,
        [Parameter(Mandatory)] [string]$Sql,
        [string]$Database = 'postgres'
    )
    $psql = Join-Path $Config.PgPrefix 'bin\psql.exe'
    if (-not (Test-Path $psql)) { throw "psql not found at $psql. Is PostgreSQL installed?" }
    if (-not $env:PGPASSWORD) { throw 'Set $env:PGPASSWORD first (the postgres superuser password).' }
    # Windows PowerShell 5.1 turns native stderr (psql NOTICEs) into errors; judge by exit code instead.
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $out = $Sql | & $psql -X -q -A -t -v ON_ERROR_STOP=1 -h 127.0.0.1 -p $Config.PgPort -U postgres -d $Database -f - 2>&1
        $code = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    $text = ($out | ForEach-Object { "$_" }) -join "`n"
    if ($code -ne 0) { throw "psql failed on database ${Database}:`n$text" }
    # Return query rows only, without NOTICE lines.
    return (($text -split "`n") | Where-Object { $_ -and $_ -notmatch '^(NOTICE|WARNING|psql):' }) -join "`n"
}

function ConvertTo-SqlLiteral([string]$value) {
    "'" + $value.Replace("'", "''") + "'"
}
