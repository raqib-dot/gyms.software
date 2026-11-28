#pragma once

#include <string>
#include <string_view>
#include <vector>

namespace ks::installer {

// Everything the generated operator scripts need to know about one deployment.
// All strings are UTF-8; paths are embedded single-quoted into PowerShell.
struct ScriptContext {
  std::string installPathUtf8;
  std::string serviceName;
  std::string trayTaskName;                       // empty => "<serviceName>-Tray"
  std::vector<std::string> firewallRuleNames;     // rules the uninstaller deletes (enabled components only)
  bool cloudflaredConfigured{false};              // emits the -RemoveCloudflared block
  std::string hubWebServiceName;                  // offline hub web service ("" = no offline database)
  std::string hubAppDirUtf8;                      // offline hub app folder; kept on uninstall (it holds the gym's data)
  std::string installerExecutable{"KioskServiceInstaller.exe"};
  std::string programDataDir{"C:\\ProgramData\\KioskServiceInstaller"};
};

// Install-GymKioskService.ps1: runs the installer with --no-pause beside the bundle and tails install.log.
[[nodiscard]] std::string BuildInstallLauncherPs1(const ScriptContext& context);
// Install-GymKioskService.bat: runs the .ps1 and pauses so the operator can read the result.
[[nodiscard]] std::string BuildInstallLauncherBat();
// Uninstall-GymKioskService.ps1: param([switch]$RemoveCloudflared) is the first statement.
[[nodiscard]] std::string BuildUninstallPs1(const ScriptContext& context);
// Uninstall-GymKioskService.bat: self-elevates, then runs the .ps1.
[[nodiscard]] std::string BuildUninstallBat();
// README-for-gym.txt.
[[nodiscard]] std::string BuildOperatorReadme(const ScriptContext& context);

// Doubles every single quote so the value can sit inside a PowerShell '...' literal.
[[nodiscard]] std::string EscapePowerShellSingleQuoted(std::string_view value);

} // namespace ks::installer
