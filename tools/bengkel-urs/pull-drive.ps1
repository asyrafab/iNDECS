param(
    [string]$RootFolderId = "1pVWZ2qTXCZBziJtzwD-DcsMGfhSUTJ78",
    [string]$OutDir = "tools/bengkel-urs/data/drive",
    [switch]$IncludeLargeSamples
)

$ErrorActionPreference = "Stop"

function Invoke-GdriveJson {
    param([string[]]$Arguments)
    for ($attempt = 1; $attempt -le 6; $attempt++) {
        $raw = & gdrive @Arguments 2>&1 | Out-String
        if ($LASTEXITCODE -eq 0) {
            $parsed = $raw | ConvertFrom-Json
            if ($null -eq $parsed) { return @() }
            if ($parsed -is [array]) { return $parsed }
            if ($parsed.PSObject.Properties.Name -contains 'files') { return @($parsed.files) }
            return @($parsed)
        }
        Start-Sleep -Seconds (4 * $attempt)
    }
    throw "gdrive failed after retries: $($Arguments -join ' ')"
}

function Sync-DriveFolder {
    param(
        [string]$FolderId,
        [string]$RelPath
    )

    if (-not $IncludeLargeSamples -and ($RelPath -match 'Contoh Kertas Kerja Brif|Contoh Pelan Berlulus PKM')) {
        Write-Host "Skipping large archive folder (pass -IncludeLargeSamples to pull): $RelPath"
        return
    }

    $items = Invoke-GdriveJson -Arguments @("readonly", "ls", $FolderId, "--max", "200", "--json")
    Start-Sleep -Milliseconds 350

    foreach ($item in $items) {
        $childRel = if ($RelPath -eq "") { $item.name } else { "$RelPath/$($item.name)" }
        if ($item.mimeType -eq "application/vnd.google-apps.folder") {
            Sync-DriveFolder -FolderId $item.id -RelPath $childRel
            continue
        }

        $targetDir = Join-Path $OutDir ($RelPath -replace '/', [IO.Path]::DirectorySeparatorChar)
        New-Item -ItemType Directory -Force -Path $targetDir | Out-Null
        $targetFile = Join-Path $targetDir $item.name
        if (Test-Path $targetFile) {
            continue
        }

        for ($dl = 1; $dl -le 6; $dl++) {
            $null = & gdrive readonly download $item.id --out $targetFile 2>&1
            if ($LASTEXITCODE -eq 0 -and (Test-Path $targetFile)) {
                Write-Host "Downloaded: $childRel"
                break
            }
            Start-Sleep -Seconds (4 * $dl)
        }
        Start-Sleep -Milliseconds 350
    }
}

New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
Sync-DriveFolder -FolderId $RootFolderId -RelPath ""
Write-Host "Bengkel URS Drive sync complete -> $OutDir"
