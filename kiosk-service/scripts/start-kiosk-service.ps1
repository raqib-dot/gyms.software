$ErrorActionPreference = 'Stop'

# Runs the kiosk service once and exits with node's exit code.
# Task Scheduler should restart it on failure (see README.md, "Auto-start on Windows").

# Work from the kiosk-service folder (one level above this scripts folder)
$appRoot = Split-Path -Parent $PSScriptRoot
Set-Location -Path $appRoot

# Prefer running node directly for Task Scheduler reliability
$node = Join-Path $env:ProgramFiles 'nodejs\node.exe'
if (-not (Test-Path $node)) {
  $node = 'node'
}

$entryPoint = Join-Path $appRoot 'src\index.mjs'

Write-Host "[kiosk-service] starting at $(Get-Date -Format o)"
& $node $entryPoint
$code = $LASTEXITCODE
Write-Host "[kiosk-service] exited with code $code at $(Get-Date -Format o)"
exit $code
