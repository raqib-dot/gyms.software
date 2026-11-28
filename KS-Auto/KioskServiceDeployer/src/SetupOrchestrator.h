#pragma once

#include "ComponentCatalog.h"
#include "ConfigPackageManager.h"
#include "EnvWriter.h"
#include "FileManager.h"
#include "FirewallManager.h"
#include "HttpProbe.h"
#include "MosquittoConfigurator.h"
#include "ProcessController.h"
#include "StartupManager.h"
#include "SystemDetector.h"

#include <cstddef>
#include <filesystem>
#include <functional>
#include <string>
#include <vector>

namespace ks::installer {

// The 17-step zero-touch pipeline for the Gym Kiosk Service (deploy spec §4) plus the
// installed-state self-heal subset. Every step is a member function taking only the error
// string; the table in Steps() fixes names and order.
class SetupOrchestrator {
public:
  SetupOrchestrator() = default;

  [[nodiscard]] bool Execute(const std::wstring& packagePath, std::string& error);

private:
  using StepFn = bool (SetupOrchestrator::*)(std::string&);

  struct StepEntry {
    const char* name;
    StepFn fn;
  };

  [[nodiscard]] static const std::vector<StepEntry>& Steps();
  [[nodiscard]] bool RunStep(std::size_t index, const StepEntry& step, std::string& error);

  [[nodiscard]] bool IsAlreadyInstalled(std::string& error);
  [[nodiscard]] bool EnsureInstalledRuntime(std::string& error);

  [[nodiscard]] bool Step01ValidateEnvironment(std::string& error);
  [[nodiscard]] bool Step02LoadAndVerifyPackage(std::string& error);
  [[nodiscard]] bool Step03InstallBaseTooling(std::string& error);
  [[nodiscard]] bool Step04RetireLegacyFingerprintService(std::string& error);
  [[nodiscard]] bool Step05PrepareInstallDirectory(std::string& error);
  [[nodiscard]] bool Step06ExtractPackageFiles(std::string& error);
  [[nodiscard]] bool Step07InstallComponentPrerequisites(std::string& error);
  [[nodiscard]] bool Step08ConfigureCloudflared(std::string& error);
  [[nodiscard]] bool Step09InstallNpmDependencies(std::string& error);
  // components.database: MySQL, PHP, the app, its .env and migrations, the web service, activation.
  // Runs after npm and before the kiosk .env is written, which needs the PHP it finds.
  [[nodiscard]] bool StepSetUpOfflineDatabase(std::string& error);
  [[nodiscard]] bool Step10WriteEnvAndTrayConfig(std::string& error);
  [[nodiscard]] bool Step11ConfigureFirewall(std::string& error);
  [[nodiscard]] bool Step12RegisterWindowsService(std::string& error);
  [[nodiscard]] bool Step13StartServiceAndTray(std::string& error);
  [[nodiscard]] bool Step14HealthCheck(std::string& error);
  [[nodiscard]] bool Step15WriteDeploymentMetadata(std::string& error);
  [[nodiscard]] bool Step16FinalizeSuccessMarker(std::string& error);

  void ApplyConfigDefaults();
  void RegisterRedactedValues() const;
  void LogComponentSummary() const;

  // Owner = Administrators + protected DACL (Admins/SYSTEM full, Users read) on %ProgramData%\KioskServiceInstaller,
  // so a standard user cannot pre-create last_install.json / sdk_installed.marker that a later elevated run trusts.
  [[nodiscard]] bool HardenProgramDataDirectory(std::string& error);
  // Self-heal counterpart of Step05: re-tightens owner and DACL of the install directory before .env is written.
  [[nodiscard]] bool HardenInstallDirectoryForHeal(std::string& error);
  // Self-heal with a config.pkg beside the installer: stops the service (and any node index.mjs it left) so the
  // new files, .env and broker credentials are picked up when Step13 starts it again.
  [[nodiscard]] bool StopServiceForPackageApply(std::string& error);
  [[nodiscard]] bool StopServiceNodeProcesses(std::string& error) const;
  [[nodiscard]] bool EnsureFreeDiskSpace(std::string& error) const;
  [[nodiscard]] bool IsOwnedByAdministrators(const std::filesystem::path& path, const char* what) const;
  void CopyUninstallScriptsIntoInstallDir() const;
  [[nodiscard]] std::string NpmManifestFingerprint() const;
  // Copies service-stdout.log and the newest kiosk-service-*.log into %ProgramData% before a first-install
  // rollback deletes the install folder; returns the folder they were copied to ("" when nothing was copied).
  [[nodiscard]] std::string PreserveServiceLogsForDiagnosis() const;

  [[nodiscard]] bool RetireLegacyFingerprintService(std::string& error);
  [[nodiscard]] bool StopLegacyUninstallCleanupLoops(std::string& error) const;
  [[nodiscard]] bool EnsureServiceRuntimeFilesPresent(std::string& error);
  [[nodiscard]] bool ApplyServiceFallbackCopy(std::string& error) const;
  [[nodiscard]] bool EnsureEnvFilePresent(std::string& error);
  [[nodiscard]] bool EnsureTrayConfigPresent(std::string& error) const;
  [[nodiscard]] bool EnsureNodeModulesPresent(std::string& error);
  [[nodiscard]] bool RunNpmInstall(std::string& error);
  [[nodiscard]] bool VerifyNodeModules(std::string& error) const;
  [[nodiscard]] std::wstring NpmInstallArguments() const;
  [[nodiscard]] bool EnsureChocolateyInstalled(std::string& error);
  [[nodiscard]] bool EnsureChocoPackageInstalled(const std::string& packageName, std::string& error);
  [[nodiscard]] bool IsChocoPackageInstalled(const std::string& packageName, bool& installed, std::string& error) const;
  [[nodiscard]] bool ResolveChocolateyExecutable(std::wstring& chocoPathOut, std::string& error) const;
  [[nodiscard]] bool ResolveCloudflaredExecutable(std::wstring& cloudflaredPathOut, std::string& error) const;
  [[nodiscard]] bool ResolveNodeExecutable(std::wstring& nodePathOut, std::string& error) const;
  [[nodiscard]] bool ResolveNpmCommand(std::wstring& npmPathOut, std::string& error) const;
  [[nodiscard]] bool EnsureComponentPrerequisites(std::string& error);
  [[nodiscard]] bool ResolveTargetSdkArchitecture(std::string& error);
  [[nodiscard]] bool EnsureFingerprintSdkInstalled(std::string& error);
  [[nodiscard]] bool IsFingerprintSdkInstalled() const;
  [[nodiscard]] bool HasSdkInstallMarker() const;
  void WriteSdkInstallMarker() const;
  [[nodiscard]] bool InstallBundledSdk(std::string& error);
  [[nodiscard]] bool EnsureCloudflaredServiceInstalled(std::string& error);
  [[nodiscard]] bool EnsureCloudflaredServiceRunning(std::string& error);
  [[nodiscard]] bool EnsureMosquittoServiceRunning(std::string& error);
  [[nodiscard]] bool EnsureFirewallRules(bool firstInstall, std::string& error);
  [[nodiscard]] bool EnsureWindowsServiceRegistered(std::string& error);
  [[nodiscard]] bool EnsureServiceHostConfigPresent(std::string& error) const;
  [[nodiscard]] bool EnsureWindowsServiceRunning(std::string& error);
  void WarnOnPortsInUse() const;
  [[nodiscard]] bool EnsureTrayTaskRegistered(std::string& error);
  [[nodiscard]] bool EnsureTrayControllerRunning(std::string& error);
  [[nodiscard]] bool IsTrayControllerRunning(bool& running, std::string& error) const;
  [[nodiscard]] bool EmitServiceLogPreview(std::string& error) const;
  [[nodiscard]] bool RunHealthChecks(std::string& error);
  [[nodiscard]] bool ProbeComponentUntilHealthy(const ComponentDescriptor& component, HealthResult& result, std::string& error);
  [[nodiscard]] bool IsWindowsServiceRegistered(const std::wstring& serviceName, bool& registered, std::string& error) const;
  [[nodiscard]] bool IsWindowsServiceRunning(const std::wstring& serviceName, bool& running, std::string& error) const;
  [[nodiscard]] bool QueryWindowsServicePath(const std::wstring& serviceName, std::wstring& pathName, std::string& error) const;
  [[nodiscard]] bool StartWindowsService(const std::wstring& serviceName, std::string& error) const;
  [[nodiscard]] bool StopWindowsService(const std::wstring& serviceName, std::string& error) const;
  [[nodiscard]] bool DeleteWindowsService(const std::wstring& serviceName, std::string& error) const;
  [[nodiscard]] bool IsServiceNodeProcessRunning(std::string& outError) const;

  // Offline database (SetupOrchestrator.cpp, "Offline database" section).
  [[nodiscard]] bool EnsureHubTooling(std::string& error);
  [[nodiscard]] bool ResolveHubTools(std::string& error);
  [[nodiscard]] bool ResolvePhp(std::string& error);
  [[nodiscard]] bool ResolveMysql(std::wstring& servicePath, std::string& error);
  [[nodiscard]] bool ResolveCaddy(std::string& error);
  [[nodiscard]] bool ConfigureHubMysql(std::string& error);
  [[nodiscard]] bool RunMysql(const std::string& user, const std::string& password, const std::string& sql,
                              ProcessResult& result, std::string& error) const;
  [[nodiscard]] bool WaitForMysql(std::string& error) const;
  [[nodiscard]] bool ConfigureHubPhp(std::string& error);
  [[nodiscard]] bool EnsureHubAppFiles(std::string& error);
  [[nodiscard]] bool SwapInHubApp(const std::filesystem::path& staging, std::string& error);
  [[nodiscard]] bool WriteHubAppEnv(std::string& error);
  [[nodiscard]] bool RunArtisan(const std::wstring& arguments, DWORD timeoutMs, ProcessResult& result, std::string& error) const;
  [[nodiscard]] bool MigrateHubDatabase(std::string& error);
  [[nodiscard]] bool EnsureHubWebService(std::string& error);
  [[nodiscard]] bool ProbeHubWeb(std::string& error);
  void ActivateHubIfConfigured();
  void WriteHubActivateScripts() const;
  [[nodiscard]] bool StopHubServicesForAppSwap(std::string& error);
  [[nodiscard]] std::wstring HubWebServiceName() const;
  [[nodiscard]] std::filesystem::path HubWebHostDirectory() const;

  void PushRollback(std::function<void()> fn);
  void RollbackNoThrow() noexcept;

  [[nodiscard]] static std::wstring QuotePath(const std::wstring& path);
  [[nodiscard]] static std::wstring DefaultPackageDirectory(const std::wstring& packagePath);
  [[nodiscard]] std::wstring ServiceNameWide() const;
  [[nodiscard]] std::wstring TrayTaskName() const;
  [[nodiscard]] std::filesystem::path ServiceStdoutLogPath() const;
  [[nodiscard]] std::filesystem::path KioskLogDirectory() const;

  ConfigPackageManager configPackageManager_;
  ProcessController processController_;
  SystemDetector systemDetector_;
  FileManager fileManager_;
  EnvWriter envWriter_;
  StartupManager startupManager_;
  HttpProbe httpProbe_;
  FirewallManager firewallManager_;
  MosquittoConfigurator mosquitto_;

  ConfigData config_;
  std::wstring packagePath_;
  std::wstring packageDirectory_;
  std::wstring installDirectory_;
  std::wstring nodeExecutable_;
  std::wstring npmCommand_;
  std::wstring chocoExecutable_;
  std::wstring cloudflaredExecutable_;
  std::string resolvedSdkArchitecture_{"auto"};
  bool isFirstInstall_{false};
  bool serviceCreatedThisRun_{false};
  bool trayTaskCreatedThisRun_{false};
  bool trayTaskViaScheduler_{false};
  bool npmManifestChanged_{false};   // package.json / package-lock.json differ after extraction (self-heal)
  std::vector<std::wstring> createdFirewallRules_;

  // Offline database
  std::wstring phpDirectory_;
  std::wstring phpExecutable_;
  std::wstring phpCgiExecutable_;
  std::wstring phpIniPath_;
  std::wstring mysqlExecutable_;
  std::wstring caddyExecutable_;
  std::string hubLanUrl_;
  std::vector<std::string> firewallRuleNames_;

  std::vector<std::function<void()>> rollbackActions_;
};

} // namespace ks::installer
