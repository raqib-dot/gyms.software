<#
.SYNOPSIS
  Builds offline-app.zip: the Gyms Software app a gym's PC runs as its offline database.

.DESCRIPTION
  The KioskServiceDeployer bundle carries this archive when components.database is enabled. It holds
  the committed app (git HEAD) with its production Composer packages and the built front end, ready
  for `php artisan migrate` on the PC. No .env, no storage contents, no tests or other tooling.

  Needs git, PHP 8.2+, Composer on PATH, and the front end built (public\build\manifest.json), or
  -BuildAssets to run `npm run build` first. Runs in Windows PowerShell 5.1 and PowerShell 7.

.EXAMPLE
  .\Build-OfflineApp.ps1
  .\Build-OfflineApp.ps1 -BuildAssets -Output D:\bundles\offline-app.zip
#>
param(
  [string]$RepoRoot = '',
  [string]$Output = '',
  [switch]$BuildAssets
)

$ErrorActionPreference = 'Stop'

function Invoke-Checked {
  param([string]$What, [scriptblock]$Command)
  & $Command
  if ($LASTEXITCODE -ne 0) {
    throw "$What failed with exit code $LASTEXITCODE."
  }
}

if (-not $RepoRoot) {
  $RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
}
if (-not (Test-Path -LiteralPath (Join-Path $RepoRoot 'artisan'))) {
  throw "No Gyms Software app in $RepoRoot (artisan not found). Pass -RepoRoot."
}
$buildDir = Join-Path $RepoRoot 'KS-Auto\KioskServiceDeployer\build'
if (-not $Output) {
  $Output = Join-Path $buildDir 'offline-app.zip'
}
$stage = Join-Path $buildDir 'offline-app-staging'
$gitZip = Join-Path $buildDir 'offline-app-source.zip'
New-Item -ItemType Directory -Force -Path $buildDir | Out-Null

foreach ($tool in @('git', 'php', 'composer')) {
  if (-not (Get-Command $tool -ErrorAction SilentlyContinue)) {
    throw "$tool is not on PATH."
  }
}

# 1. The committed app. Uncommitted changes are left out on purpose: what a gym runs is what is in git.
$dirty = & git -C $RepoRoot status --porcelain --untracked-files=no
if ($dirty) {
  Write-Warning 'The working tree has uncommitted changes; they are NOT in the archive (it is built from HEAD).'
}
$commit = (& git -C $RepoRoot rev-parse --short HEAD).Trim()
Write-Host "Building the offline app from $commit"

if (Test-Path -LiteralPath $stage) {
  Remove-Item -LiteralPath $stage -Recurse -Force
}
New-Item -ItemType Directory -Force -Path $stage | Out-Null
Invoke-Checked 'git archive' { & git -C $RepoRoot archive --format=zip -o $gitZip HEAD }
Invoke-Checked 'Unpacking the source' { & tar.exe -xf $gitZip -C $stage }
Remove-Item -LiteralPath $gitZip -Force

# Not needed on the PC, which serves the kiosks and nothing else. public\assets\images is the stock
# photography for gym websites (over 200 MB); no kiosk screen uses it. relaysdk is the relay board
# vendor's SDK, which the app never loads.
$notNeeded = @(
  'tests', 'KS-Auto', 'FP-Auto', 'android-kiosk-webview', 'kiosk-service', 'relaysdk', 'screenshots', 'output', 'specs',
  'tools', '.github', '.claude', 'public\assets\images'
)
foreach ($leaf in $notNeeded) {
  $path = Join-Path $stage $leaf
  if (Test-Path -LiteralPath $path) {
    Remove-Item -LiteralPath $path -Recurse -Force
  }
}
Get-ChildItem -LiteralPath $stage -Filter '.env*' -Force | Where-Object { $_.Name -ne '.env.example' } | Remove-Item -Force

# 2. Production Composer packages.
Invoke-Checked 'composer install' {
  & composer install --working-dir=$stage --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts
}
# Package discovery normally runs as a Composer script; without it Laravel rebuilds the list on first boot.
& php (Join-Path $stage 'artisan') package:discover --no-interaction 2>&1 | Out-Host
if ($LASTEXITCODE -ne 0) {
  Write-Warning 'package:discover did not finish; the PC rebuilds the package list the first time the app starts.'
}

# 3. The built front end (public\build is not in git).
if ($BuildAssets) {
  Push-Location $RepoRoot
  try {
    Invoke-Checked 'npm run build' { & npm run build }
  }
  finally {
    Pop-Location
  }
}
$assets = Join-Path $RepoRoot 'public\build'
if (-not (Test-Path -LiteralPath (Join-Path $assets 'manifest.json'))) {
  throw 'public\build\manifest.json is missing. Run `npm run build` in the repository (or pass -BuildAssets).'
}
Copy-Item -LiteralPath $assets -Destination (Join-Path $stage 'public') -Recurse -Force

# 4. Nothing cached from this machine may ride along: the PC writes its own.
foreach ($cached in @('bootstrap\cache\config.php', 'bootstrap\cache\routes-v7.php', 'bootstrap\cache\events.php')) {
  $path = Join-Path $stage $cached
  if (Test-Path -LiteralPath $path) {
    Remove-Item -LiteralPath $path -Force
  }
}
Set-Content -LiteralPath (Join-Path $stage 'OFFLINE_APP_VERSION') -Value $commit -Encoding ascii

# 5. The archive: artisan and vendor\autoload.php at its top, as the installer expects.
if (Test-Path -LiteralPath $Output) {
  Remove-Item -LiteralPath $Output -Force
}
Invoke-Checked 'Writing the archive' { & tar.exe -a -c -f $Output -C $stage . }
Remove-Item -LiteralPath $stage -Recurse -Force

$hash = (Get-FileHash -LiteralPath $Output -Algorithm SHA256).Hash.ToLowerInvariant()
$sizeMb = [math]::Round((Get-Item -LiteralPath $Output).Length / 1MB, 1)
Write-Host "Wrote $Output ($sizeMb MB, sha256 $hash) from $commit."
Write-Host 'Generate the bundle next: the configurator packs this archive when the offline database is on.'
