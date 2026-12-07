$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$sshDirectory = Join-Path $env:USERPROFILE '.ssh'
$temporaryKey = Join-Path $sshDirectory 'indecs_staging_codex_ed25519'
$personalKey = Join-Path $sshDirectory 'indecs_staging_user_ed25519'
$publicKeyPath = "$personalKey.pub"
$server = 'itmbsp@10.10.1.70'

if (-not (Test-Path -LiteralPath $temporaryKey -PathType Leaf)) {
    throw 'The existing temporary staging key was not found on this PC.'
}

$hasPrivateKey = Test-Path -LiteralPath $personalKey -PathType Leaf
$hasPublicKey = Test-Path -LiteralPath $publicKeyPath -PathType Leaf
if ($hasPrivateKey -ne $hasPublicKey) {
    throw 'Only one file in the personal staging key pair exists. Check it before continuing.'
}
if (-not $hasPrivateKey) {
    Write-Host 'Create a passphrase for your personal staging SSH key when prompted.'
    & ssh-keygen -t ed25519 -C 'indecs-st-windows' -f $personalKey
    if ($LASTEXITCODE -ne 0) { throw 'SSH key creation failed.' }
}

$publicKey = (Get-Content -LiteralPath $publicKeyPath -Raw).Trim()
if ($publicKey -notmatch '^ssh-ed25519 [A-Za-z0-9+/=]+ indecs-st-windows$') {
    throw 'The public key does not have the expected staging-only label and ED25519 format.'
}
$encodedPublicKey = [Convert]::ToBase64String([Text.Encoding]::ASCII.GetBytes($publicKey))

$enrollment = @'
set -euo pipefail
test "$(hostname -s)" = indecs-st
test "$(id -un)" = itmbsp
umask 077
mkdir -p "$HOME/.ssh"
chmod 700 "$HOME/.ssh"
touch "$HOME/.ssh/authorized_keys"
chmod 600 "$HOME/.ssh/authorized_keys"
key=$(printf '%s' '__PUBLIC_KEY__' | base64 -d)
line="restrict,pty $key"
if ! grep -qxF "$line" "$HOME/.ssh/authorized_keys"; then
    printf '\n%s\n' "$line" >> "$HOME/.ssh/authorized_keys"
fi
echo 'Personal staging public key enrolled.'
'@

$enrollment = $enrollment.Replace('__PUBLIC_KEY__', $encodedPublicKey)
$enrollment = $enrollment.Replace([string][char]13, '')
$wire = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($enrollment))

$enrollOptions = @('-i', $temporaryKey, '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes')
& ssh @enrollOptions $server "printf %s $wire | base64 -d | bash"
if ($LASTEXITCODE -ne 0) { throw 'Staging public-key registration failed.' }

Write-Host 'Enter your personal SSH key passphrase if asked. This test cannot fall back to an Ubuntu password.'
$testOptions = @(
    '-i', $personalKey, '-o', 'IdentitiesOnly=yes', '-o', 'PreferredAuthentications=publickey',
    '-o', 'PasswordAuthentication=no', '-o', 'KbdInteractiveAuthentication=no', '-o', 'StrictHostKeyChecking=yes'
)
& ssh @testOptions $server 'hostname -s && whoami'
if ($LASTEXITCODE -ne 0) { throw 'Personal key verification failed.' }
Write-Host 'Personal staging key-only login verified.'
