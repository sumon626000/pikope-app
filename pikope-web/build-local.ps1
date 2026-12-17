# Release web build -> pikope-web/build/web (upload to Hostinger in Phase 4).
$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
$root = Split-Path -Parent $here
$envFile = Join-Path $root '.env'
$define = @()
if (Test-Path $envFile) {
    $define = @('--dart-define-from-file', $envFile)
}

$flutter = 'C:\Users\sumon\Downloads\flutter_windows_3.44.5-stable\flutter\bin\flutter.bat'
if (-not (Test-Path $flutter)) { $flutter = 'flutter' }

Push-Location $root
& (Join-Path $here 'generate-web-icons.ps1')
& $flutter build web --release --pwa-strategy=none @define
if ($LASTEXITCODE -ne 0) { throw 'Web build failed' }
Pop-Location
Write-Host "Output: build\web (shared APK project)"
