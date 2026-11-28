#include "DeploymentScripts.h"

#include <gtest/gtest.h>

#include <string>
#include <string_view>
#include <vector>

namespace ks::installer {

namespace {

ScriptContext MakeContext(bool cloudflaredConfigured) {
  ScriptContext context;
  context.installPathUtf8 = "C:\\GymKioskService";
  context.serviceName = "GymKioskService";
  context.trayTaskName = "GymKioskService-Tray";
  context.firewallRuleNames = {"GymKioskService Relay Gateway 8787", "GymKioskService Fingerprint Engine 8766"};
  context.cloudflaredConfigured = cloudflaredConfigured;
  return context;
}

bool Contains(std::string_view text, std::string_view needle) {
  return text.find(needle) != std::string_view::npos;
}

// First line that is neither blank nor a '#' comment (a UTF-8 BOM on the first line is tolerated).
std::string FirstStatement(std::string_view text) {
  if (text.size() >= 3
      && static_cast<unsigned char>(text[0]) == 0xEF
      && static_cast<unsigned char>(text[1]) == 0xBB
      && static_cast<unsigned char>(text[2]) == 0xBF) {
    text.remove_prefix(3);
  }

  std::size_t position = 0;
  while (position <= text.size()) {
    const auto newline = text.find('\n', position);
    std::string_view line = newline == std::string_view::npos ? text.substr(position) : text.substr(position, newline - position);
    while (!line.empty() && (line.back() == '\r' || line.back() == ' ' || line.back() == '\t')) {
      line.remove_suffix(1);
    }
    while (!line.empty() && (line.front() == ' ' || line.front() == '\t')) {
      line.remove_prefix(1);
    }
    if (!line.empty() && line.front() != '#') {
      return std::string(line);
    }
    if (newline == std::string_view::npos) {
      break;
    }
    position = newline + 1;
  }
  return {};
}

} // namespace

TEST(DeploymentScriptsTests, UninstallPs1_ParamIsFirstStatement) {
  const std::string script = BuildUninstallPs1(MakeContext(true));

  EXPECT_EQ(FirstStatement(script), "param([switch]$RemoveCloudflared)");

  // param() must come before any other statement, in particular before $ErrorActionPreference.
  const auto paramPos = script.find("param(");
  const auto preferencePos = script.find("$ErrorActionPreference");
  ASSERT_NE(paramPos, std::string::npos);
  ASSERT_NE(preferencePos, std::string::npos);
  EXPECT_LT(paramPos, preferencePos);
}

TEST(DeploymentScriptsTests, UninstallPs1_ContainsServiceTrayAndRules) {
  const std::string withTunnel = BuildUninstallPs1(MakeContext(true));

  EXPECT_TRUE(Contains(withTunnel, "$InstallPath = 'C:\\GymKioskService'"));
  EXPECT_TRUE(Contains(withTunnel, "$ServiceName = 'GymKioskService'"));
  EXPECT_TRUE(Contains(withTunnel, "-Tray"));
  EXPECT_TRUE(Contains(withTunnel, "'GymKioskService Relay Gateway 8787'"));
  EXPECT_TRUE(Contains(withTunnel, "'GymKioskService Fingerprint Engine 8766'"));
  EXPECT_TRUE(Contains(withTunnel, "netsh advfirewall firewall delete rule"));
  EXPECT_TRUE(Contains(withTunnel, "tray-kiosk-service.ps1"));
  EXPECT_TRUE(Contains(withTunnel, "KioskServiceInstaller"));
  EXPECT_TRUE(Contains(withTunnel, "last_install.json"));
  EXPECT_TRUE(Contains(withTunnel, "Gym Kiosk Service.lnk"));
  EXPECT_TRUE(Contains(withTunnel, "Administrator privileges are required. Run Uninstall-GymKioskService.bat as Administrator."));
  EXPECT_TRUE(Contains(withTunnel, "Gym Kiosk Service removed. Node.js, Mosquitto, cloudflared and the DigitalPersona SDK were left installed."));
  EXPECT_TRUE(Contains(withTunnel, "cloudflared service uninstall")) << "emitted when a tunnel was configured";
  EXPECT_FALSE(Contains(withTunnel, "Mosquitto MQTT")) << "the broker rule is never removed";

  const std::string withoutTunnel = BuildUninstallPs1(MakeContext(false));
  EXPECT_FALSE(Contains(withoutTunnel, "cloudflared service uninstall"));
  EXPECT_EQ(FirstStatement(withoutTunnel), "param([switch]$RemoveCloudflared)");

  // Rules are listed for enabled components only: an empty list yields an empty array, not a broken one.
  ScriptContext noRules = MakeContext(false);
  noRules.firewallRuleNames.clear();
  const std::string bare = BuildUninstallPs1(noRules);
  EXPECT_TRUE(Contains(bare, "$FirewallRules = @("));
  EXPECT_FALSE(Contains(bare, "Relay Gateway"));

  // Single quotes inside the service name or path are escaped for PowerShell.
  ScriptContext quoted = MakeContext(false);
  quoted.installPathUtf8 = "C:\\Gym's Kiosk";
  const std::string escaped = BuildUninstallPs1(quoted);
  EXPECT_TRUE(Contains(escaped, "'C:\\Gym''s Kiosk'"));
}

TEST(DeploymentScriptsTests, UninstallPs1_KillsIndexMjsNotServerJs) {
  const std::string script = BuildUninstallPs1(MakeContext(false));

  EXPECT_TRUE(Contains(script, "src\\index.mjs"));
  EXPECT_FALSE(Contains(script, "server.js"));
  EXPECT_FALSE(Contains(script, "tray-fingerprint-service"));
  EXPECT_FALSE(Contains(script, "FingerprintService"));
}

TEST(DeploymentScriptsTests, InstallPs1_UsesNoPauseAndParenthesisedTestPath) {
  const std::string script = BuildInstallLauncherPs1(MakeContext(false));

  EXPECT_TRUE(Contains(script, "--no-pause"));
  EXPECT_TRUE(Contains(script, "(Test-Path -LiteralPath $InstallPath)"));
  EXPECT_FALSE(Contains(script, "-and Test-Path")) << "the FP '-and' binding bug must not come back";
  EXPECT_TRUE(Contains(script, "KioskServiceInstaller.exe"));
  EXPECT_TRUE(Contains(script, "install.log"));
  EXPECT_TRUE(Contains(script, "install-session-"));
  EXPECT_TRUE(Contains(script, "Uninstall-GymKioskService.ps1"));
  EXPECT_TRUE(Contains(script, "Uninstall-GymKioskService.bat"));
  // The launcher runs unelevated; a failed copy into the (Users: read-only) install folder must not turn
  // a successful install into exit code 1.
  const auto copyPosition = script.find("Copy-Item -LiteralPath $source");
  ASSERT_NE(copyPosition, std::string::npos);
  const auto tryPosition = script.rfind("try {", copyPosition);
  ASSERT_NE(tryPosition, std::string::npos) << "Copy-Item must sit inside try/catch";
  EXPECT_NE(script.find("catch {", copyPosition), std::string::npos);
  EXPECT_TRUE(Contains(script, "exit $proc.ExitCode"));
  EXPECT_FALSE(Contains(script, "server.js"));
  EXPECT_FALSE(Contains(script, "dpudd-addon.node")) << "the launcher copies no addon";

  const std::string installBat = BuildInstallLauncherBat();
  EXPECT_TRUE(Contains(installBat, "Runtime log:"));
  EXPECT_TRUE(Contains(installBat, "install.log"));
  EXPECT_TRUE(Contains(installBat, "Install-GymKioskService.ps1"));

  const std::string uninstallBat = BuildUninstallBat();
  EXPECT_TRUE(Contains(uninstallBat, "Uninstall-GymKioskService.ps1"));
  EXPECT_TRUE(Contains(uninstallBat, "RunAs"));
  EXPECT_TRUE(Contains(uninstallBat, "net session"));
  EXPECT_TRUE(Contains(uninstallBat, "cd /d \"%SystemRoot%\"")) << "cmd.exe must not hold the install folder open while it is removed";
  EXPECT_TRUE(Contains(uninstallBat, "-WorkingDirectory $env:SystemRoot"));
}

TEST(DeploymentScriptsTests, Readme_NamesInstallerAndUninstaller) {
  const std::string readme = BuildOperatorReadme(MakeContext(false));

  EXPECT_TRUE(Contains(readme, "Gym Kiosk Service - install"));
  EXPECT_TRUE(Contains(readme, "KioskServiceInstaller.exe"));
  EXPECT_TRUE(Contains(readme, "config.pkg"));
  EXPECT_TRUE(Contains(readme, "config.sig"));
  EXPECT_TRUE(Contains(readme, "config.key"));
  EXPECT_TRUE(Contains(readme, "config.pub"));
  EXPECT_TRUE(Contains(readme, "Install-GymKioskService.bat"));
  EXPECT_TRUE(Contains(readme, "Uninstall-GymKioskService.bat"));
  EXPECT_TRUE(Contains(readme, "install.log"));
  EXPECT_TRUE(Contains(readme, "Installer completed successfully."));
  EXPECT_TRUE(Contains(readme, "Gym Kiosk Service"));
  EXPECT_FALSE(Contains(readme, "Fingerprint Service"));
  EXPECT_FALSE(Contains(readme, "FingerprintInstaller"));
}

TEST(DeploymentScriptsTests, EscapePowerShellSingleQuoted_DoublesQuotes) {
  EXPECT_EQ(EscapePowerShellSingleQuoted("it's"), "it''s");
  EXPECT_EQ(EscapePowerShellSingleQuoted("'"), "''");
  EXPECT_EQ(EscapePowerShellSingleQuoted("''"), "''''");
  EXPECT_EQ(EscapePowerShellSingleQuoted("plain"), "plain");
  EXPECT_EQ(EscapePowerShellSingleQuoted(""), "");
  EXPECT_EQ(EscapePowerShellSingleQuoted("C:\\Gym Kiosk\\x"), "C:\\Gym Kiosk\\x") << "backslashes are literal inside single quotes";
  EXPECT_EQ(EscapePowerShellSingleQuoted("say \"hi\""), "say \"hi\"") << "double quotes need no escaping";
}

TEST(DeploymentScriptsTests, UninstallRemovesTheOfflineHubWebServiceButKeepsTheGymsData) {
  ScriptContext context;
  context.installPathUtf8 = "C:\\GymKioskService";
  context.serviceName = "GymKioskService";
  context.hubWebServiceName = "GymKioskService-Web";
  context.hubAppDirUtf8 = "C:\\GymSoftware\\app";
  context.firewallRuleNames = {"GymKioskService Offline Hub Web 8080"};

  const std::string script = BuildUninstallPs1(context);
  EXPECT_NE(script.find("$HubWebServiceName = 'GymKioskService-Web'"), std::string::npos);
  EXPECT_NE(script.find("& sc.exe delete \"$HubWebServiceName\""), std::string::npos);
  EXPECT_NE(script.find("'GymKioskService Offline Hub Web 8080'"), std::string::npos);
  EXPECT_NE(script.find("were kept"), std::string::npos);
  EXPECT_EQ(script.find("Remove-Item -LiteralPath $HubAppDir"), std::string::npos) << "the app folder holds unsent data";

  const std::string readme = BuildOperatorReadme(context);
  EXPECT_NE(readme.find("offline-app.zip"), std::string::npos);
  EXPECT_NE(readme.find("Activate-OfflineHub.bat"), std::string::npos);

  ScriptContext without;
  EXPECT_EQ(BuildUninstallPs1(without).find("HubWebServiceName"), std::string::npos);
  EXPECT_EQ(BuildOperatorReadme(without).find("offline-app.zip"), std::string::npos);
}

} // namespace ks::installer
