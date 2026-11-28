#include "DeploymentScripts.h"

#include "ProductNames.h"

#include <cstddef>
#include <string>
#include <string_view>
#include <vector>

namespace ks::installer {

namespace {

constexpr char kUninstallBatName[] = "Uninstall-GymKioskService.bat";
constexpr char kDefaultInstallPath[] = "C:\\GymKioskService";
constexpr char kDefaultInstaller[] = "KioskServiceInstaller.exe";
constexpr char kDefaultProgramDataLeaf[] = "KioskServiceInstaller";

std::string Quoted(std::string_view value) {
  return "'" + EscapePowerShellSingleQuoted(value) + "'";
}

void ReplaceAll(std::string& text, std::string_view token, const std::string& value) {
  std::size_t pos = 0;
  while ((pos = text.find(token, pos)) != std::string::npos) {
    text.replace(pos, token.size(), value);
    pos += value.size();
  }
}

// Last path segment of the ProgramData directory ("KioskServiceInstaller"), so the scripts can
// rebuild the path from %ProgramData% on the kiosk.
std::string ProgramDataLeaf(const std::string& programDataDir) {
  std::string trimmed = programDataDir;
  while (!trimmed.empty() && (trimmed.back() == '\\' || trimmed.back() == '/')) {
    trimmed.pop_back();
  }
  const std::size_t pos = trimmed.find_last_of("\\/");
  const std::string leaf = (pos == std::string::npos) ? trimmed : trimmed.substr(pos + 1);
  return leaf.empty() ? std::string(kDefaultProgramDataLeaf) : leaf;
}

std::string EffectiveInstallPath(const ScriptContext& context) {
  return context.installPathUtf8.empty() ? std::string(kDefaultInstallPath) : context.installPathUtf8;
}

std::string EffectiveServiceName(const ScriptContext& context) {
  return context.serviceName.empty() ? std::string(product::kServiceNameDefaultUtf8) : context.serviceName;
}

std::string EffectiveInstaller(const ScriptContext& context) {
  return context.installerExecutable.empty() ? std::string(kDefaultInstaller) : context.installerExecutable;
}

std::string PowerShellArray(const std::vector<std::string>& items) {
  if (items.empty()) {
    return "@()";
  }
  std::string out = "@(";
  for (std::size_t i = 0; i < items.size(); ++i) {
    if (i != 0) {
      out += ", ";
    }
    out += Quoted(items[i]);
  }
  out += ")";
  return out;
}

constexpr std::string_view kInstallPs1Template = R"PS($ErrorActionPreference = 'Stop'
$BundleRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
$InstallPath = @@INSTALL_PATH@@
$InstallerName = @@INSTALLER@@
$InstallerPath = Join-Path $BundleRoot $InstallerName
if (-not (Test-Path -LiteralPath $InstallerPath)) {
  Write-Host "$InstallerName was not found in: $BundleRoot"
  exit 1
}

$ProgramDataPath = if ($env:ProgramData) { $env:ProgramData } else { 'C:\ProgramData' }
$RuntimeLogDir = Join-Path $ProgramDataPath @@PROGRAM_DATA_LEAF@@
$RuntimeLogPath = Join-Path $RuntimeLogDir 'install.log'
$SessionLogPath = Join-Path $BundleRoot ("install-session-{0}.log" -f (Get-Date -Format 'yyyyMMdd-HHmmss'))

if (-not (Test-Path -LiteralPath $RuntimeLogDir)) {
  New-Item -ItemType Directory -Path $RuntimeLogDir -Force | Out-Null
}

function Write-SessionLine {
  param([string]$Message)

  $line = "[{0}] {1}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Message
  Write-Host $line
  Add-Content -LiteralPath $SessionLogPath -Value $line
}

function Flush-NewRuntimeLog {
  param(
    [string]$Path,
    [ref]$Position
  )

  if (-not (Test-Path -LiteralPath $Path)) {
    return
  }

  $stream = $null
  $reader = $null
  try {
    $stream = New-Object System.IO.FileStream($Path, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare]::ReadWrite)
    if ($Position.Value -gt $stream.Length) {
      $Position.Value = 0
    }

    [void]$stream.Seek($Position.Value, [System.IO.SeekOrigin]::Begin)
    $reader = New-Object System.IO.StreamReader($stream)

    while (-not $reader.EndOfStream) {
      $line = $reader.ReadLine()
      if ($null -ne $line -and $line.Length -gt 0) {
        Write-SessionLine ("[installer] {0}" -f $line)
      }
    }

    $Position.Value = $stream.Position
  }
  finally {
    if ($reader -ne $null) {
      $reader.Dispose()
    } elseif ($stream -ne $null) {
      $stream.Dispose()
    }
  }
}

$startOffset = 0
if (Test-Path -LiteralPath $RuntimeLogPath) {
  $startOffset = (Get-Item -LiteralPath $RuntimeLogPath).Length
}

Write-SessionLine 'Starting the Gym Kiosk Service installer...'
$proc = Start-Process -FilePath $InstallerPath -ArgumentList '--no-pause' -WorkingDirectory $BundleRoot -PassThru
Write-SessionLine ("Installer PID: {0}" -f $proc.Id)

$cursor = $startOffset
while (-not $proc.HasExited) {
  Flush-NewRuntimeLog -Path $RuntimeLogPath -Position ([ref]$cursor)
  Start-Sleep -Milliseconds 350
  $proc.Refresh()
}

Flush-NewRuntimeLog -Path $RuntimeLogPath -Position ([ref]$cursor)
Write-SessionLine ("Installer exited with code {0}" -f $proc.ExitCode)
Write-SessionLine ("Runtime log: {0}" -f $RuntimeLogPath)
Write-SessionLine ("Session log: {0}" -f $SessionLogPath)

# The elevated installer already places the uninstall scripts in the install folder; this copy is a
# fallback for older installers. This script runs with the logged-on user's token and the install folder
# is read-only for standard users, so a failed copy is logged, never treated as an installation failure.
if ($proc.ExitCode -eq 0 -and (Test-Path -LiteralPath $InstallPath)) {
  foreach ($name in @('Uninstall-GymKioskService.ps1', 'Uninstall-GymKioskService.bat')) {
    $source = Join-Path $BundleRoot $name
    $target = Join-Path $InstallPath $name
    if ((Test-Path -LiteralPath $source) -and -not (Test-Path -LiteralPath $target)) {
      try {
        Copy-Item -LiteralPath $source -Destination $target -Force
        Write-SessionLine ("Copied {0} to {1}" -f $name, $InstallPath)
      }
      catch {
        Write-SessionLine ("Could not copy {0} to {1} (it stays in {2}): {3}" -f $name, $InstallPath, $BundleRoot, $_.Exception.Message)
      }
    }
  }
}

exit $proc.ExitCode
)PS";

constexpr std::string_view kInstallBat = R"BAT(@echo off
setlocal
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0Install-GymKioskService.ps1"
set "EXITCODE=%ERRORLEVEL%"
echo.
if not "%EXITCODE%"=="0" (
  echo Installation failed with exit code %EXITCODE%.
) else (
  echo Installation completed successfully.
)
echo Runtime log: %ProgramData%\KioskServiceInstaller\install.log
echo Session log pattern: %~dp0install-session-YYYYMMDD-HHMMSS.log
pause
exit /b %EXITCODE%
)BAT";

constexpr std::string_view kUninstallPs1Head = R"PS(param([switch]$RemoveCloudflared)
$ErrorActionPreference = 'Stop'
$InstallPath = @@INSTALL_PATH@@
$ServiceName = @@SERVICE_NAME@@
$TrayTaskName = @@TRAY_TASK_NAME@@
$FirewallRules = @@FIREWALL_RULES@@
$ProgramDataDir = Join-Path $env:ProgramData @@PROGRAM_DATA_LEAF@@
$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
  throw 'Administrator privileges are required. Run Uninstall-GymKioskService.bat as Administrator.'
}

function Remove-TaskIfPresent {
  param([string]$TaskName)
  if (Get-Command Unregister-ScheduledTask -ErrorAction SilentlyContinue) {
    $task = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    if ($task) {
      Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction Stop
    }
    return
  }
  # No ScheduledTasks module: schtasks.exe reports exit code 1 when the task does not exist, so that is not an error.
  & cmd.exe /c "schtasks.exe /Query /TN ""$TaskName"" >nul 2>nul"
  if ($LASTEXITCODE -eq 0) {
    & cmd.exe /c "schtasks.exe /Delete /TN ""$TaskName"" /F >nul 2>nul"
    if ($LASTEXITCODE -ne 0) {
      throw "Failed deleting scheduled task: $TaskName"
    }
  }
}

# 1. Stop the tray controller.
$trayProcesses = @(Get-CimInstance Win32_Process -Filter "Name='powershell.exe'" -ErrorAction SilentlyContinue)
foreach ($proc in $trayProcesses) {
  if ($proc.CommandLine -and $proc.CommandLine -like '*tray-kiosk-service.ps1*') {
    Stop-Process -Id $proc.ProcessId -Force -ErrorAction SilentlyContinue
  }
}

# 2. Stop and delete the Windows service.
$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($service) {
  if ($service.Status -ne 'Stopped') {
    & sc.exe stop "$ServiceName" | Out-Null
    $deadline = (Get-Date).AddSeconds(15)
    while ((Get-Date) -lt $deadline) {
      $current = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
      if (-not $current -or $current.Status -eq 'Stopped') {
        break
      }
      Start-Sleep -Milliseconds 500
    }
  }
  & sc.exe delete "$ServiceName" | Out-Null
  # 1072 = already marked for deletion (a handle is still open); the service disappears after a reboot.
  if ($LASTEXITCODE -ne 0 -and $LASTEXITCODE -ne 1072) {
    throw "Failed deleting service: $ServiceName"
  }
  $serviceRemoved = $false
  for ($attempt = 1; $attempt -le 6 -and -not $serviceRemoved; $attempt++) {
    Start-Sleep -Milliseconds 500
    if (-not (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue)) {
      $serviceRemoved = $true
    }
  }
  if (-not $serviceRemoved) {
    Write-Host "Service $ServiceName is marked for deletion and disappears after a reboot; continuing with the remaining steps."
  }
}

# 3. Stop a kiosk service process the host may have left behind.
$nodeProcesses = @(Get-CimInstance Win32_Process -Filter "Name='node.exe'" -ErrorAction SilentlyContinue)
foreach ($proc in $nodeProcesses) {
  if ($proc.CommandLine -and $proc.CommandLine -like "*$InstallPath*src\index.mjs*") {
    Stop-Process -Id $proc.ProcessId -Force -ErrorAction SilentlyContinue
  }
}

# 4. Tray auto-start task.
Remove-TaskIfPresent -TaskName $TrayTaskName

# 5. Tray auto-start registry fallback.
Remove-ItemProperty -Path 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Run' -Name $TrayTaskName -ErrorAction SilentlyContinue
Remove-ItemProperty -Path 'HKLM:\Software\Microsoft\Windows\CurrentVersion\Run' -Name $TrayTaskName -ErrorAction SilentlyContinue

# 6. Firewall rules created by the installer (the Mosquitto rule is left in place).
foreach ($rule in $FirewallRules) {
  & netsh advfirewall firewall delete rule name="$rule" | Out-Null
}
)PS";

constexpr std::string_view kUninstallPs1Cloudflared = R"PS(
# 7. Cloudflare tunnel connector (only on request).
if ($RemoveCloudflared) {
  try {
    & cloudflared service uninstall | Out-Null
    Write-Host 'cloudflared service removed.'
  }
  catch {
    Write-Host "cloudflared service uninstall failed: $($_.Exception.Message)"
  }
}
)PS";

constexpr std::string_view kUninstallPs1Hub = R"PS(
# 6b. Offline hub web service (Caddy + PHP). The app folder and its MySQL database stay: they hold
# the gym's copy and anything this PC has not sent up yet.
$HubWebServiceName = @@HUB_WEB_SERVICE@@
$HubAppDir = @@HUB_APP_DIR@@
$hubService = Get-Service -Name $HubWebServiceName -ErrorAction SilentlyContinue
if ($hubService) {
  if ($hubService.Status -ne 'Stopped') {
    & sc.exe stop "$HubWebServiceName" | Out-Null
    $deadline = (Get-Date).AddSeconds(15)
    while ((Get-Date) -lt $deadline) {
      $current = Get-Service -Name $HubWebServiceName -ErrorAction SilentlyContinue
      if (-not $current -or $current.Status -eq 'Stopped') {
        break
      }
      Start-Sleep -Milliseconds 500
    }
  }
  & sc.exe delete "$HubWebServiceName" | Out-Null
  if ($LASTEXITCODE -ne 0 -and $LASTEXITCODE -ne 1072) {
    throw "Failed deleting service: $HubWebServiceName"
  }
}
$hubProcesses = @(Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | Where-Object { $_.Name -in @('php-cgi.exe', 'caddy.exe') })
foreach ($proc in $hubProcesses) {
  if ($proc.CommandLine -and ($proc.CommandLine -like "*$InstallPath*" -or $proc.CommandLine -like "*$HubAppDir*")) {
    Stop-Process -Id $proc.ProcessId -Force -ErrorAction SilentlyContinue
  }
}
Write-Host "Offline database: the app in $HubAppDir and its MySQL database were kept. Delete them by hand only once the gym's server has everything."
)PS";

constexpr std::string_view kUninstallPs1Tail = R"PS(
# 8. Installer metadata.
Remove-Item -LiteralPath (Join-Path $ProgramDataDir 'last_install.json') -Force -ErrorAction SilentlyContinue

# 9. Desktop shortcut created by the tray.
foreach ($folder in @('Desktop', 'CommonDesktopDirectory')) {
  $desktop = [Environment]::GetFolderPath($folder)
  if ($desktop) {
    Remove-Item -LiteralPath (Join-Path $desktop 'Gym Kiosk Service.lnk') -Force -ErrorAction SilentlyContinue
  }
}

# 10. Install folder.
if (Test-Path -LiteralPath $InstallPath) {
  try {
    Set-Location -Path $env:SystemRoot
  }
  catch {
  }

  $removed = $false
  for ($attempt = 1; $attempt -le 5 -and -not $removed; $attempt++) {
    try {
      Remove-Item -LiteralPath $InstallPath -Recurse -Force -ErrorAction Stop
      $removed = $true
    }
    catch {
      Start-Sleep -Milliseconds 1200
    }
  }

  if (-not $removed -and (Test-Path -LiteralPath $InstallPath)) {
    Write-Host "The install folder is in use and could not be removed. Close running programs and delete it by hand: $InstallPath"
  }
}

Write-Host 'Gym Kiosk Service removed. Node.js, Mosquitto, cloudflared and the DigitalPersona SDK were left installed.'
)PS";

constexpr std::string_view kUninstallBat = R"BAT(@echo off
setlocal EnableExtensions
set "SELF=%~f0"
set "SCRIPT=%~dp0Uninstall-GymKioskService.ps1"
set "PS_EXE=%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe"
if not exist "%PS_EXE%" set "PS_EXE=powershell.exe"
if not exist "%SCRIPT%" (
  echo Uninstall script was not found: "%SCRIPT%"
  pause
  exit /b 1
)
if /I "%~1"=="elevated" goto :run
net session >nul 2>nul
if "%ERRORLEVEL%"=="0" goto :run
"%PS_EXE%" -NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -Command "Start-Process -FilePath ""%SELF%"" -ArgumentList ""elevated"" -WorkingDirectory $env:SystemRoot -Verb RunAs" >nul 2>nul
if not "%ERRORLEVEL%"=="0" (
  echo Administrator elevation was cancelled or failed.
  pause
  exit /b 1
)
exit /b 0
:run
rem Leave the install folder before it is deleted: a cmd.exe whose current directory is inside it keeps the folder alive.
cd /d "%SystemRoot%"
"%PS_EXE%" -NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "%SCRIPT%"
set "EXITCODE=%ERRORLEVEL%"
if not "%EXITCODE%"=="0" (
  echo Uninstall failed with exit code %EXITCODE%.
  pause
  exit /b %EXITCODE%
)
echo Uninstall completed.
pause
exit /b 0
)BAT";

} // namespace

std::string EscapePowerShellSingleQuoted(std::string_view value) {
  std::string escaped;
  escaped.reserve(value.size() + 8);
  for (const char ch : value) {
    if (ch == '\'') {
      escaped += "''";
    } else {
      escaped.push_back(ch);
    }
  }
  return escaped;
}

std::string BuildInstallLauncherPs1(const ScriptContext& context) {
  std::string script(kInstallPs1Template);
  ReplaceAll(script, "@@INSTALL_PATH@@", Quoted(EffectiveInstallPath(context)));
  ReplaceAll(script, "@@INSTALLER@@", Quoted(EffectiveInstaller(context)));
  ReplaceAll(script, "@@PROGRAM_DATA_LEAF@@", Quoted(ProgramDataLeaf(context.programDataDir)));
  return script;
}

std::string BuildInstallLauncherBat() {
  return std::string(kInstallBat);
}

std::string BuildUninstallPs1(const ScriptContext& context) {
  std::string script(kUninstallPs1Head);
  ReplaceAll(script, "@@INSTALL_PATH@@", Quoted(EffectiveInstallPath(context)));
  ReplaceAll(script, "@@SERVICE_NAME@@", Quoted(EffectiveServiceName(context)));
  ReplaceAll(script, "@@TRAY_TASK_NAME@@",
             context.trayTaskName.empty() ? std::string("\"$ServiceName-Tray\"") : Quoted(context.trayTaskName));
  ReplaceAll(script, "@@FIREWALL_RULES@@", PowerShellArray(context.firewallRuleNames));
  ReplaceAll(script, "@@PROGRAM_DATA_LEAF@@", Quoted(ProgramDataLeaf(context.programDataDir)));

  if (!context.hubWebServiceName.empty()) {
    std::string hub(kUninstallPs1Hub);
    ReplaceAll(hub, "@@HUB_WEB_SERVICE@@", Quoted(context.hubWebServiceName));
    ReplaceAll(hub, "@@HUB_APP_DIR@@", Quoted(context.hubAppDirUtf8));
    script += hub;
  }
  if (context.cloudflaredConfigured) {
    script += kUninstallPs1Cloudflared;
  }
  script += kUninstallPs1Tail;
  return script;
}

std::string BuildUninstallBat() {
  return std::string(kUninstallBat);
}

std::string BuildOperatorReadme(const ScriptContext& context) {
  std::string readme;
  readme += "Gym Kiosk Service - install\n";
  readme += "\n";
  readme += "1. Keep " + EffectiveInstaller(context) + ", config.pkg, config.sig, config.key and config.pub in the same folder.\n";
  readme += "2. Run Install-GymKioskService.bat. Accept the Windows security prompt.\n";
  readme += "3. The window shows progress. When it is done it prints \"Installer completed successfully.\" followed by\n";
  readme += "   \"Installation completed successfully.\" - press any key to close it.\n";
  readme += "4. Log: %ProgramData%\\" + ProgramDataLeaf(context.programDataDir) + "\\install.log\n";
  readme += "5. A tray icon named \"Gym Kiosk Service\" shows whether the scanner and the turnstile relay are working.\n";
  readme += std::string("6. To remove the service, run ") + kUninstallBatName + " as Administrator.\n";
  if (!context.hubWebServiceName.empty()) {
    readme += "\n";
    readme += "Offline database (this PC keeps the kiosks working when the internet drops)\n";
    readme += "- Keep offline-app.zip in the same folder as the installer. The installer sets up MySQL, PHP and the\n";
    readme += "  Gyms Software app in " + context.hubAppDirUtf8 + ".\n";
    readme += "- If the installer could not connect this PC to the gym (no code, or the code had run out), get a new\n";
    readme += "  code from the gym's Offline mode page and run Activate-OfflineHub.bat in " + EffectiveInstallPath(context) + ".\n";
    readme += "- Uninstalling keeps the app folder and its database: they hold anything not yet sent to the gym's server.\n";
  }
  return readme;
}

} // namespace ks::installer
