# Build release web app and pack for Hostinger upload.
param(
    [string]$BaseHref = '/',
    [string]$ZipOut = ''
)

$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
$root = Split-Path -Parent $here
& (Join-Path $here 'generate-web-icons.ps1')

$envFile = Join-Path $root '.env'
$define = @()
if (Test-Path $envFile) {
    $define = @('--dart-define-from-file', $envFile)
}

$flutter = 'C:\Users\sumon\Downloads\flutter_windows_3.44.5-stable\flutter\bin\flutter.bat'
if (-not (Test-Path $flutter)) { $flutter = 'flutter' }

Push-Location $root
& $flutter build web --release --base-href $BaseHref --pwa-strategy=none @define
if ($LASTEXITCODE -ne 0) { throw 'Web build failed' }
$out = Join-Path $root 'build\web'
if ($ZipOut -eq '') {
    $ZipOut = Join-Path $here ('dist\pikope-web-' + (Get-Date -Format 'yyyyMMdd-HHmm') + '.zip')
}
$dist = Split-Path -Parent $ZipOut
New-Item -ItemType Directory -Force -Path $dist | Out-Null
if (Test-Path $ZipOut) { Remove-Item -Force $ZipOut }
Compress-Archive -Path (Join-Path $out '*') -DestinationPath $ZipOut
Pop-Location

Write-Host ""
Write-Host "Built: $out"
Write-Host "Zip:   $ZipOut"
Write-Host "Upload zip contents to pikope.com public_html (main app). Landing site: repo landing/ (backup only)."
Write-Host "See DEPLOY.txt"
