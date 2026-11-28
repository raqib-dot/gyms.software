#include "SetupOrchestrator.h"

#include "CryptoUtils.h"
#include "DotEnv.h"
#include "Logger.h"
#include "OfflineHub.h"
#include "PackageFileCatalog.h"
#include "ProductNames.h"
#include "TrayConfig.h"

#include <Windows.h>

#include <algorithm>
#include <cctype>
#include <chrono>
#include <cstdlib>
#include <ctime>
#include <cwctype>
#include <filesystem>
#include <fstream>
#include <iterator>
#include <nlohmann/json.hpp>
#include <thread>

namespace ks::installer {

namespace {

using nlohmann::json;

constexpr std::uint64_t kMinFreeBytes = 1024ull * 1024ull * 1024ull;
constexpr char kInstallerVersion[] = "3.0.0";
constexpr wchar_t kDefaultChocolateyRoot[] = L"C:\\ProgramData\\chocolatey";
constexpr wchar_t kLegacyEntryScriptMarker[] = L"server.js";
constexpr wchar_t kNssmMarker[] = L"nssm";

std::string WideToUtf8(const std::wstring& input) {
  if (input.empty()) {
    return {};
  }

  const int required = WideCharToMultiByte(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), nullptr, 0, nullptr, nullptr);
  if (required <= 0) {
    return {};
  }

  std::string out(static_cast<std::size_t>(required), '\0');
  const int written = WideCharToMultiByte(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), out.data(), required, nullptr, nullptr);
  if (written != required) {
    return {};
  }

  return out;
}

std::wstring Utf8ToWide(const std::string& input) {
  if (input.empty()) {
    return {};
  }

  const int required = MultiByteToWideChar(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), nullptr, 0);
  if (required <= 0) {
    return {};
  }

  std::wstring out(static_cast<std::size_t>(required), L'\0');
  const int written = MultiByteToWideChar(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), out.data(), required);
  if (written != required) {
    return {};
  }

  return out;
}

std::string ToLowerAscii(std::string value) {
  std::transform(value.begin(), value.end(), value.begin(), [](unsigned char c) {
    return static_cast<char>(std::tolower(c));
  });
  return value;
}

std::wstring ToLowerWide(std::wstring value) {
  std::transform(value.begin(), value.end(), value.begin(), [](wchar_t ch) {
    return static_cast<wchar_t>(::towlower(ch));
  });
  return value;
}

bool EqualsIgnoreCase(const std::wstring& a, const std::wstring& b) {
  return _wcsicmp(a.c_str(), b.c_str()) == 0;
}

std::string IsoTimestampNow() {
  const auto now = std::chrono::system_clock::now();
  const auto tt = std::chrono::system_clock::to_time_t(now);
  std::tm tm{};
  gmtime_s(&tm, &tt);

  char buffer[64]{};
  std::strftime(buffer, sizeof(buffer), "%Y-%m-%dT%H:%M:%SZ", &tm);
  return std::string(buffer);
}

std::string LocalDateNow() {
  const auto now = std::chrono::system_clock::now();
  const auto tt = std::chrono::system_clock::to_time_t(now);
  std::tm tm{};
  localtime_s(&tm, &tt);

  char buffer[32]{};
  std::strftime(buffer, sizeof(buffer), "%Y-%m-%d", &tm);
  return std::string(buffer);
}

std::wstring EscapeForSingleQuotedPowerShell(const std::wstring& input) {
  std::wstring out;
  out.reserve(input.size());
  for (const wchar_t ch : input) {
    if (ch == L'\'') {
      out += L"''";
    } else {
      out.push_back(ch);
    }
  }
  return out;
}

std::wstring PowerShellCommandArguments(const std::wstring& psCommand) {
  return L"-NoProfile -ExecutionPolicy Bypass -Command \"" + psCommand + L"\"";
}

bool ReadJsonFile(const std::wstring& path, json& out, std::string& error) {
  std::ifstream in(std::filesystem::path(path), std::ios::binary);
  if (!in.is_open()) {
    error = "Unable to open JSON file: " + WideToUtf8(path);
    return false;
  }

  std::string body((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
  try {
    out = json::parse(body, nullptr, true, true);
  } catch (const std::exception& ex) {
    error = "JSON parse failed: " + std::string(ex.what());
    return false;
  }

  return true;
}

bool ReadFileBinary(const std::filesystem::path& path, std::string& out) {
  std::ifstream in(path, std::ios::binary);
  if (!in.is_open()) {
    return false;
  }
  out.assign((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
  return true;
}

std::string JsonString(const json& object, const char* key, const std::string& fallback) {
  const auto it = object.find(key);
  if (it != object.end() && it->is_string()) {
    return it->get<std::string>();
  }
  return fallback;
}

bool JsonBool(const json& object, const char* key, bool fallback) {
  const auto it = object.find(key);
  if (it != object.end() && it->is_boolean()) {
    return it->get<bool>();
  }
  return fallback;
}

bool ResolveWithWhere(const ProcessController& processController, const std::wstring& executableName, std::wstring& resolvedPath, std::string& error) {
  ProcessResult whereResult{};
  std::string whereError;
  if (!processController.runHidden(L"cmd.exe", L"/c where " + executableName, 15000, whereResult, whereError)) {
    error = whereError;
    return false;
  }

  if (whereResult.exitCode != 0) {
    error = "where " + WideToUtf8(executableName) + " failed with exit code " + std::to_string(whereResult.exitCode);
    return false;
  }

  const auto firstLineEnd = whereResult.stdoutText.find_first_of("\r\n");
  const std::string firstLine = whereResult.stdoutText.substr(0, firstLineEnd);
  resolvedPath = Utf8ToWide(firstLine);
  if (resolvedPath.empty()) {
    error = "where " + WideToUtf8(executableName) + " returned empty output.";
    return false;
  }

  return true;
}

std::string JoinNames(const std::vector<std::string>& names) {
  std::string joined;
  for (std::size_t i = 0; i < names.size(); ++i) {
    if (i > 0) {
      joined += ", ";
    }
    joined += names[i];
  }
  return joined;
}

std::string TrimTrailingNewlines(std::string text) {
  while (!text.empty() && (text.back() == '\r' || text.back() == '\n')) {
    text.pop_back();
  }
  return text;
}

const char* OnOff(bool value) {
  return value ? "on" : "off";
}

std::filesystem::path ProgramDataPath(const wchar_t* fileName) {
  return std::filesystem::path(product::kProgramDataDir) / fileName;
}

std::wstring ChocolateyRoot() {
  wchar_t* value = nullptr;
  std::size_t length = 0;
  std::wstring root;
  if (_wdupenv_s(&value, &length, L"ChocolateyInstall") == 0 && value != nullptr) {
    if (length > 1) {
      root.assign(value);
    }
    std::free(value);
  }
  if (root.empty()) {
    root = kDefaultChocolateyRoot;
  }
  return root;
}

void PreviewFirstLines(const std::filesystem::path& file, const std::string& prefix) {
  std::ifstream in(file, std::ios::binary);
  if (!in.is_open()) {
    Logger::Instance().Warn("Failed opening log for preview: " + WideToUtf8(file.wstring()));
    return;
  }

  Logger::Instance().Info("Preview of " + WideToUtf8(file.filename().wstring()) + " (first 5 lines):");
  std::string line;
  int emitted = 0;
  while (emitted < 5 && std::getline(in, line)) {
    if (!line.empty() && line.back() == '\r') {
      line.pop_back();
    }
    Logger::Instance().Info(prefix + line);
    ++emitted;
  }

  if (emitted == 0) {
    Logger::Instance().Warn("Preview log is currently empty: " + WideToUtf8(file.filename().wstring()));
  }
}

} // namespace

// ---------------------------------------------------------------------------------------------
// Pipeline driver
// ---------------------------------------------------------------------------------------------

const std::vector<SetupOrchestrator::StepEntry>& SetupOrchestrator::Steps() {
  static const std::vector<StepEntry> kSteps = {
    {"Validate environment", &SetupOrchestrator::Step01ValidateEnvironment},
    {"Load and verify package", &SetupOrchestrator::Step02LoadAndVerifyPackage},
    {"Install base tooling", &SetupOrchestrator::Step03InstallBaseTooling},
    {"Retire legacy fingerprint service", &SetupOrchestrator::Step04RetireLegacyFingerprintService},
    {"Prepare install directory", &SetupOrchestrator::Step05PrepareInstallDirectory},
    {"Extract package files", &SetupOrchestrator::Step06ExtractPackageFiles},
    {"Install component prerequisites", &SetupOrchestrator::Step07InstallComponentPrerequisites},
    {"Configure cloudflared", &SetupOrchestrator::Step08ConfigureCloudflared},
    {"Install npm dependencies", &SetupOrchestrator::Step09InstallNpmDependencies},
    {"Set up offline database", &SetupOrchestrator::StepSetUpOfflineDatabase},
    {"Write .env and tray config", &SetupOrchestrator::Step10WriteEnvAndTrayConfig},
    {"Configure firewall", &SetupOrchestrator::Step11ConfigureFirewall},
    {"Register Windows service", &SetupOrchestrator::Step12RegisterWindowsService},
    {"Start service and tray", &SetupOrchestrator::Step13StartServiceAndTray},
    {"Health check", &SetupOrchestrator::Step14HealthCheck},
    {"Write deployment metadata", &SetupOrchestrator::Step15WriteDeploymentMetadata},
    {"Finalize success marker", &SetupOrchestrator::Step16FinalizeSuccessMarker},
  };
  return kSteps;
}

bool SetupOrchestrator::RunStep(std::size_t index, const StepEntry& step, std::string& error) {
  Logger::Instance().Info("Step " + std::to_string(index) + "/" + std::to_string(Steps().size()) + ": " + step.name);

  std::string stepError;
  if (!(this->*step.fn)(stepError)) {
    error = "Step " + std::to_string(index) + " failed (" + step.name + "): " + stepError;
    Logger::Instance().Error(error);
    RollbackNoThrow();
    return false;
  }
  return true;
}

bool SetupOrchestrator::Execute(const std::wstring& packagePath, std::string& error) {
  rollbackActions_.clear();
  nodeExecutable_.clear();
  npmCommand_.clear();
  chocoExecutable_.clear();
  cloudflaredExecutable_.clear();
  createdFirewallRules_.clear();
  firewallRuleNames_.clear();
  resolvedSdkArchitecture_ = "auto";
  isFirstInstall_ = false;
  serviceCreatedThisRun_ = false;
  trayTaskCreatedThisRun_ = false;
  trayTaskViaScheduler_ = false;
  npmManifestChanged_ = false;
  phpDirectory_.clear();
  phpExecutable_.clear();
  phpCgiExecutable_.clear();
  phpIniPath_.clear();
  mysqlExecutable_.clear();
  caddyExecutable_.clear();
  hubLanUrl_.clear();

  packagePath_ = packagePath;
  packageDirectory_ = DefaultPackageDirectory(packagePath_);

  Logger::Instance().Info("SetupOrchestrator: starting deployment pipeline.");

  std::string installedProbeError;
  if (IsAlreadyInstalled(installedProbeError)) {
    Logger::Instance().Info("Detected installed state. Running runtime self-heal flow.");
    if (!EnsureInstalledRuntime(error)) {
      Logger::Instance().Error("Installed-state verify failed: " + error);
      return false;
    }
    Logger::Instance().Info("Installed-state verify completed successfully.");
    return true;
  }

  if (!installedProbeError.empty()) {
    Logger::Instance().Warn("Installed-state probe skipped: " + installedProbeError);
  }

  isFirstInstall_ = true;

  const auto& steps = Steps();
  for (std::size_t i = 0; i < steps.size(); ++i) {
    if (!RunStep(i + 1, steps[i], error)) {
      return false;
    }
  }

  Logger::Instance().Info("SetupOrchestrator: deployment pipeline completed successfully.");
  rollbackActions_.clear();
  return true;
}

bool SetupOrchestrator::IsAlreadyInstalled(std::string& error) {
  error.clear();

  const std::filesystem::path metadataPath = ProgramDataPath(product::kMetadataFileName);
  std::error_code ec;
  if (!std::filesystem::exists(metadataPath, ec)) {
    return false;
  }

  json metadata;
  if (!ReadJsonFile(metadataPath.wstring(), metadata, error)) {
    return false;
  }
  if (!metadata.is_object()) {
    error = "Deployment metadata is not a JSON object.";
    return false;
  }

  const std::string status = JsonString(metadata, "installation_status", {});
  const std::wstring installPath = Utf8ToWide(JsonString(metadata, "install_path", {}));
  if (status != "INSTALLED" || installPath.empty()) {
    return false;
  }

  const std::filesystem::path markerPath = std::filesystem::path(installPath) / product::kSuccessMarkerName;
  if (!std::filesystem::exists(markerPath, ec)) {
    return false;
  }

  // C:\ProgramData lets every local user create sub-folders and files, so the metadata is only trusted
  // when an administrator (or SYSTEM) owns it and the install directory it points at. Anything else runs
  // the full pipeline with the signed package's own install_path.
  if (!IsOwnedByAdministrators(metadataPath, "last_install.json")
      || !IsOwnedByAdministrators(installPath, "install_path")) {
    Logger::Instance().Warn("Ignoring the installed-state metadata; running the full install pipeline instead.");
    return false;
  }

  ConfigData parsed;
  std::string parseError;
  if (ConfigPackageManager::ParsePayload(metadata, false, parsed, parseError)) {
    config_ = std::move(parsed);
  } else {
    Logger::Instance().Warn("Deployment metadata could not be parsed as a v3 payload; using its basic fields only: " + parseError);
    config_ = {};
    config_.serviceName = JsonString(metadata, "service_name", product::kServiceNameDefaultUtf8);
    config_.autoStart = JsonBool(metadata, "auto_start", true);
    config_.cloudflaredToken = JsonString(metadata, "cloudflared_token", {});
    const auto envIt = metadata.find("env");
    if (envIt != metadata.end() && envIt->is_object()) {
      for (auto it = envIt->begin(); it != envIt->end(); ++it) {
        if (it.value().is_string()) {
          config_.env[it.key()] = it.value().get<std::string>();
        }
      }
    }
  }

  config_.installPath = installPath;
  ApplyConfigDefaults();
  installDirectory_ = config_.installPath;
  return true;
}

bool SetupOrchestrator::EnsureInstalledRuntime(std::string& error) {
  if (!HardenProgramDataDirectory(error)) {
    return false;
  }

  bool packageLoaded = false;
  std::error_code ec;
  if (!packagePath_.empty() && std::filesystem::exists(packagePath_, ec)) {
    std::string packageLoadError;
    if (configPackageManager_.Load(packagePath_, packageLoadError)) {
      packageLoaded = true;
      const ConfigData packageConfig = configPackageManager_.GetConfig();

      if (!packageConfig.env.empty()) {
        config_.env = packageConfig.env;
        Logger::Instance().Info("Installed-state self-heal: using env values from the package.");
      } else {
        Logger::Instance().Warn("Installed-state self-heal: package env is empty; keeping metadata env.");
      }

      config_.schemaVersion = packageConfig.schemaVersion;
      config_.cloudflaredToken = packageConfig.cloudflaredToken;
      config_.componentEnabled = packageConfig.componentEnabled;
      config_.sdk = packageConfig.sdk;
      config_.mosquitto = packageConfig.mosquitto;
      config_.hub = packageConfig.hub;
      config_.firewall = packageConfig.firewall;
      config_.overrides = packageConfig.overrides;
      config_.packagedFiles = packageConfig.packagedFiles;

      if (!EqualsIgnoreCase(Utf8ToWide(packageConfig.serviceName), ServiceNameWide())) {
        Logger::Instance().Warn(
            "Installed-state self-heal: package service_name differs from installed metadata; keeping installed service name.");
      }

      if (!packageConfig.installPath.empty() && !EqualsIgnoreCase(packageConfig.installPath, config_.installPath)) {
        Logger::Instance().Warn(
            "Installed-state self-heal: package install_path differs from installed metadata; keeping installed install path.");
      }
    } else {
      Logger::Instance().Warn("Installed-state self-heal: failed loading package overrides, continuing with metadata config: " + packageLoadError);
    }
  } else {
    Logger::Instance().Info("Installed-state self-heal: no config.pkg beside the installer; using metadata config.");
  }

  ApplyConfigDefaults();
  installDirectory_ = config_.installPath;

  if (config_.env.empty()) {
    error = "Package has no env values.";
    return false;
  }
  if (!config_.AnyComponentEnabled()) {
    error = "Package enables no component.";
    return false;
  }

  RegisterRedactedValues();
  LogComponentSummary();

  // Spec §4 self-heal: 3, 7, 8, 6, 9 (npm only when needed), 10-15. With a config.pkg beside the installer
  // this run *applies* that package: the service is stopped first so every packaged file can be rewritten
  // (GymKioskServiceHost.exe is locked while it runs) and Step13 starts it again with the new .env and
  // broker credentials — otherwise a rotated MQTT_PASSWORD or RELAY_GATEWAY_TOKEN would be written to disk
  // while the old process kept authenticating with the stale values. Without a package (metadata-only
  // repair) nothing can be extracted, so only missing files are restored and a running service is left alone.
  std::vector<StepEntry> healSteps = {
    {"Harden install directory", &SetupOrchestrator::HardenInstallDirectoryForHeal},
    {"Install base tooling", &SetupOrchestrator::Step03InstallBaseTooling},
    {"Install component prerequisites", &SetupOrchestrator::Step07InstallComponentPrerequisites},
    {"Configure cloudflared", &SetupOrchestrator::Step08ConfigureCloudflared},
  };
  if (packageLoaded) {
    healSteps.push_back({"Stop service to apply the package", &SetupOrchestrator::StopServiceForPackageApply});
    healSteps.push_back({"Extract package files", &SetupOrchestrator::Step06ExtractPackageFiles});
  } else {
    healSteps.push_back({"Verify package files", &SetupOrchestrator::EnsureServiceRuntimeFilesPresent});
  }
  const std::vector<StepEntry> healTail = {
    {"Verify npm dependencies", &SetupOrchestrator::EnsureNodeModulesPresent},
    {"Set up offline database", &SetupOrchestrator::StepSetUpOfflineDatabase},
    {"Write .env and tray config", &SetupOrchestrator::Step10WriteEnvAndTrayConfig},
    {"Configure firewall", &SetupOrchestrator::Step11ConfigureFirewall},
    {"Register Windows service", &SetupOrchestrator::Step12RegisterWindowsService},
    {"Start service and tray", &SetupOrchestrator::Step13StartServiceAndTray},
    {"Health check", &SetupOrchestrator::Step14HealthCheck},
    {"Write deployment metadata", &SetupOrchestrator::Step15WriteDeploymentMetadata},
  };
  healSteps.insert(healSteps.end(), healTail.begin(), healTail.end());

  for (const auto& step : healSteps) {
    Logger::Instance().Info(std::string("Self-heal: ") + step.name);
    std::string stepError;
    if (!(this->*step.fn)(stepError)) {
      error = std::string(step.name) + ": " + stepError;
      return false;
    }
  }

  rollbackActions_.clear();
  return true;
}

// ---------------------------------------------------------------------------------------------
// Steps
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::Step01ValidateEnvironment(std::string& error) {
  if (!systemDetector_.isAdmin()) {
    error = "Installer must run with administrative privileges.";
    return false;
  }

  Logger::Instance().Info("Detected OS: " + WideToUtf8(systemDetector_.GetWindowsVersion()));
  Logger::Instance().Info("Detected architecture: " + systemDetector_.ProcessorArchitecture());

  return HardenProgramDataDirectory(error);
}

bool SetupOrchestrator::HardenProgramDataDirectory(std::string& error) {
  if (!fileManager_.CreateDirectoryRecursive(product::kProgramDataDir, error)) {
    return false;
  }

  // Owner first: a DACL reset alone leaves the creating user as owner, and an owner can always re-grant
  // themselves access. Users keep read + execute so the unelevated launcher can tail install.log.
  std::string ownerError;
  if (!fileManager_.SetOwnerToAdministrators(product::kProgramDataDir, ownerError)) {
    Logger::Instance().Warn("Could not make Administrators the owner of " + WideToUtf8(product::kProgramDataDir) + ": " + ownerError);
  }
  if (!fileManager_.SetReadableByUsersACL(product::kProgramDataDir, error)) {
    error = "Failed restricting " + WideToUtf8(product::kProgramDataDir) + " to administrators (Users read-only): " + error;
    return false;
  }
  return true;
}

bool SetupOrchestrator::HardenInstallDirectoryForHeal(std::string& error) {
  if (!fileManager_.CreateDirectoryRecursive(installDirectory_, error)) {
    return false;
  }
  std::string ownerError;
  if (!fileManager_.SetOwnerToAdministrators(installDirectory_, ownerError)) {
    Logger::Instance().Warn("Could not make Administrators the owner of " + WideToUtf8(installDirectory_) + ": " + ownerError);
  }
  return fileManager_.SetReadableByUsersACL(installDirectory_, error);
}

bool SetupOrchestrator::IsOwnedByAdministrators(const std::filesystem::path& path, const char* what) const {
  bool owned = false;
  std::string ownerError;
  if (!fileManager_.IsOwnedByAdministratorsOrSystem(path.wstring(), owned, ownerError)) {
    Logger::Instance().Warn(std::string("Could not read the owner of ") + what + " (" + WideToUtf8(path.wstring()) + "): " + ownerError);
    return false;
  }
  if (!owned) {
    Logger::Instance().Warn(std::string(what) + " (" + WideToUtf8(path.wstring())
        + ") is not owned by Administrators or SYSTEM; it could have been planted by a standard user.");
  }
  return owned;
}

bool SetupOrchestrator::EnsureFreeDiskSpace(std::string& error) const {
  const std::filesystem::path installPath(installDirectory_);

  std::wstring root = installPath.root_path().wstring();
  if (root.empty()) {
    root = L"C:\\";
  }
  std::wstring drive = installPath.root_name().wstring();
  if (drive.empty()) {
    drive = L"C:";
  }

  if (systemDetector_.GetFreeDiskSpace(root) < kMinFreeBytes) {
    error = "Insufficient disk space on " + WideToUtf8(drive) + " (minimum 1 GiB required).";
    return false;
  }
  return true;
}

bool SetupOrchestrator::StopServiceForPackageApply(std::string& error) {
  const std::wstring serviceName = ServiceNameWide();
  bool running = false;
  std::string probeError;
  if (IsWindowsServiceRunning(serviceName, running, probeError) && running) {
    Logger::Instance().Info("Stopping " + WideToUtf8(serviceName) + " so the package files and configuration can be applied.");
    if (!StopWindowsService(serviceName, error)) {
      return false;
    }
  }
  std::string killError;
  if (!StopServiceNodeProcesses(killError)) {
    Logger::Instance().Warn("Could not stop a leftover kiosk service process: " + killError);
  }
  return true;
}

bool SetupOrchestrator::StopServiceNodeProcesses(std::string& error) const {
  error.clear();
  if (installDirectory_.empty()) {
    return true;
  }

  const std::wstring targetScript = (std::filesystem::path(installDirectory_) / product::kServiceEntryScript).wstring();
  const std::wstring escapedTarget = EscapeForSingleQuotedPowerShell(targetScript);
  const std::wstring psCommand =
      L"$target='" + escapedTarget + L"'; "
      L"Get-CimInstance Win32_Process -Filter 'Name=''node.exe''' -ErrorAction SilentlyContinue | "
      L"Where-Object { $_.CommandLine -and $_.CommandLine -like ('*'+$target+'*') } | "
      L"ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue; Write-Output ('stopped_node=' + $_.ProcessId) }; "
      L"exit 0";

  ProcessResult result{};
  std::string runError;
  if (!processController_.runHidden(L"powershell.exe", PowerShellCommandArguments(psCommand), 20000, result, runError)) {
    error = runError;
    return false;
  }
  const std::string output = TrimTrailingNewlines(result.stdoutText);
  if (!output.empty()) {
    Logger::Instance().Info("Stopped kiosk service process(es): " + output);
  }
  return true;
}

void SetupOrchestrator::CopyUninstallScriptsIntoInstallDir() const {
  // The elevated installer places them; the unelevated launcher only has read access to the install folder.
  if (packageDirectory_.empty()) {
    return;
  }
  for (const wchar_t* name : product::kUninstallScriptNames) {
    const std::filesystem::path source = std::filesystem::path(packageDirectory_) / name;
    std::error_code ec;
    if (!std::filesystem::is_regular_file(source, ec)) {
      continue;
    }
    const std::filesystem::path target = std::filesystem::path(installDirectory_) / name;
    std::filesystem::copy_file(source, target, std::filesystem::copy_options::overwrite_existing, ec);
    if (ec) {
      Logger::Instance().Warn("Could not copy " + WideToUtf8(name) + " into the install folder: " + ec.message());
    }
  }
}

std::string SetupOrchestrator::NpmManifestFingerprint() const {
  std::string fingerprint;
  for (const wchar_t* name : {L"package.json", L"package-lock.json"}) {
    std::string body;
    if (ReadFileBinary(std::filesystem::path(installDirectory_) / name, body)) {
      fingerprint += std::to_string(body.size()) + ":" + body;
    }
    fingerprint.push_back('\n');
  }
  return fingerprint;
}

std::string SetupOrchestrator::PreserveServiceLogsForDiagnosis() const {
  const std::filesystem::path targetDir = ProgramDataPath(L"failed-install-logs");
  std::error_code ec;
  std::filesystem::create_directories(targetDir, ec);
  if (ec) {
    return {};
  }

  bool copied = false;
  const auto copyOne = [&](const std::filesystem::path& source) {
    std::error_code copyError;
    if (!std::filesystem::is_regular_file(source, copyError)) {
      return;
    }
    std::filesystem::copy_file(source, targetDir / source.filename(), std::filesystem::copy_options::overwrite_existing, copyError);
    copied = copied || !copyError;
  };

  copyOne(ServiceStdoutLogPath());

  const std::filesystem::path logDir = KioskLogDirectory();
  std::filesystem::path newest;
  std::filesystem::file_time_type newestTime{};
  if (std::filesystem::is_directory(logDir, ec)) {
    for (const auto& entry : std::filesystem::directory_iterator(logDir, ec)) {
      if (ec) {
        break;
      }
      const std::wstring fileName = entry.path().filename().wstring();
      if (!entry.is_regular_file(ec) || fileName.rfind(L"kiosk-service-", 0) != 0) {
        continue;
      }
      const auto written = entry.last_write_time(ec);
      if (!ec && (newest.empty() || written > newestTime)) {
        newest = entry.path();
        newestTime = written;
      }
    }
  }
  if (!newest.empty()) {
    copyOne(newest);
  }

  return copied ? WideToUtf8(targetDir.wstring()) : std::string{};
}

bool SetupOrchestrator::Step02LoadAndVerifyPackage(std::string& error) {
  if (!configPackageManager_.Load(packagePath_, error)) {
    return false;
  }

  config_ = configPackageManager_.GetConfig();
  ApplyConfigDefaults();
  // Known from here on so step 3 can probe <installDir>\node.exe; step 5 creates the folder.
  installDirectory_ = config_.installPath;

  if (config_.env.empty()) {
    error = "Package has no env values.";
    return false;
  }
  if (!config_.AnyComponentEnabled()) {
    error = "Package enables no component.";
    return false;
  }

  RegisterRedactedValues();
  LogComponentSummary();

  // Cheap precondition, checked before Chocolatey runs and before Step 4 retires a working legacy service.
  return EnsureFreeDiskSpace(error);
}

bool SetupOrchestrator::Step03InstallBaseTooling(std::string& error) {
  if (!EnsureChocolateyInstalled(error)) {
    return false;
  }
  if (!EnsureChocoPackageInstalled(product::kChocoPackageNode, error)) {
    return false;
  }
  if (config_.HasCloudflared() && !EnsureChocoPackageInstalled(product::kChocoPackageCloudflared, error)) {
    return false;
  }
  if (config_.IsEnabled(ComponentId::Relay) && config_.mosquitto.installViaChoco
      && !EnsureChocoPackageInstalled(product::kChocoPackageMosquitto, error)) {
    return false;
  }
  if (config_.IsEnabled(ComponentId::Database) && !EnsureHubTooling(error)) {
    return false;
  }
  if (!ResolveNodeExecutable(nodeExecutable_, error)) {
    return false;
  }
  if (!ResolveNpmCommand(npmCommand_, error)) {
    return false;
  }
  if (config_.HasCloudflared() && !ResolveCloudflaredExecutable(cloudflaredExecutable_, error)) {
    return false;
  }

  Logger::Instance().Info("Node.js: " + WideToUtf8(nodeExecutable_) + "; npm: " + WideToUtf8(npmCommand_));
  return true;
}

bool SetupOrchestrator::Step04RetireLegacyFingerprintService(std::string& error) {
  if (!isFirstInstall_) {
    Logger::Instance().Info("Legacy fingerprint service retirement runs on first install only; skipped.");
    return true;
  }
  if (!config_.overrides.retireLegacyFingerprintService) {
    Logger::Instance().Info("optional_overrides.retire_legacy_fingerprint_service=false; legacy service left alone.");
    return true;
  }
  return RetireLegacyFingerprintService(error);
}

bool SetupOrchestrator::Step05PrepareInstallDirectory(std::string& error) {
  installDirectory_ = config_.installPath;
  const std::filesystem::path installPath(installDirectory_);

  if (!EnsureFreeDiskSpace(error)) {
    return false;
  }

  std::string cleanupError;
  if (!StopLegacyUninstallCleanupLoops(cleanupError)) {
    Logger::Instance().Warn("Failed to probe/stop legacy uninstall cleanup loops: " + cleanupError);
  }

  // A same-named service can already exist (metadata deleted to force a reinstall, or a run that died
  // between Step 12 and Step 15). Its host executable is locked while it runs, so Step 6 could not
  // overwrite it, and Step 13 would leave the old code and old .env running.
  {
    const std::wstring serviceName = ServiceNameWide();
    bool registered = false;
    std::string probeError;
    if (IsWindowsServiceRegistered(serviceName, registered, probeError) && registered) {
      Logger::Instance().Info(WideToUtf8(serviceName) + " is already registered; stopping it before the files are replaced.");
      if (!StopWindowsService(serviceName, error)) {
        return false;
      }
      std::string killError;
      if (!StopServiceNodeProcesses(killError)) {
        Logger::Instance().Warn("Could not stop a leftover kiosk service process: " + killError);
      }
    }
  }

  std::error_code ec;
  const bool existedBefore = std::filesystem::exists(installPath, ec);

  if (!fileManager_.CreateDirectoryRecursive(installDirectory_, error)) {
    return false;
  }

  std::string ownerError;
  if (!fileManager_.SetOwnerToAdministrators(installDirectory_, ownerError)) {
    Logger::Instance().Warn("Could not make Administrators the owner of " + WideToUtf8(installDirectory_) + ": " + ownerError);
  }
  if (!fileManager_.SetReadableByUsersACL(installDirectory_, error)) {
    return false;
  }

  if (!existedBefore) {
    PushRollback([path = installPath]() {
      std::error_code removeError;
      std::filesystem::remove_all(path, removeError);
    });
  }

  return true;
}

bool SetupOrchestrator::Step06ExtractPackageFiles(std::string& error) {
  const std::string npmBefore = NpmManifestFingerprint();

  for (const auto& relativeName : config_.packagedFiles) {
    const std::filesystem::path target = std::filesystem::path(installDirectory_) / Utf8ToWide(relativeName);
    if (!configPackageManager_.ExtractFileToDisk(relativeName, target.wstring())) {
      error = "Failed extracting packaged file: " + relativeName;
      return false;
    }
  }

  if (NpmManifestFingerprint() != npmBefore) {
    npmManifestChanged_ = true;
  }
  CopyUninstallScriptsIntoInstallDir();

  Logger::Instance().Info("Extracted " + std::to_string(config_.packagedFiles.size()) + " packaged files.");
  return EnsureServiceRuntimeFilesPresent(error);
}

bool SetupOrchestrator::Step07InstallComponentPrerequisites(std::string& error) {
  return EnsureComponentPrerequisites(error);
}

bool SetupOrchestrator::Step08ConfigureCloudflared(std::string& error) {
  if (!config_.HasCloudflared()) {
    Logger::Instance().Info("No tunnel token in package; cloudflared skipped.");
    return true;
  }

  if (cloudflaredExecutable_.empty() && !ResolveCloudflaredExecutable(cloudflaredExecutable_, error)) {
    return false;
  }
  if (!EnsureCloudflaredServiceInstalled(error)) {
    return false;
  }
  return EnsureCloudflaredServiceRunning(error);
}

bool SetupOrchestrator::Step09InstallNpmDependencies(std::string& error) {
  const std::filesystem::path packageJsonPath = std::filesystem::path(installDirectory_) / L"package.json";
  std::error_code ec;
  if (!std::filesystem::exists(packageJsonPath, ec)) {
    error = "Cannot run npm commands: package.json not found in install directory.";
    return false;
  }

  Logger::Instance().Info("Installing npm dependencies in: " + WideToUtf8(installDirectory_));
  if (!RunNpmInstall(error)) {
    return false;
  }
  if (!VerifyNodeModules(error)) {
    return false;
  }

  if (config_.IsEnabled(ComponentId::Fingerprint)) {
    const std::filesystem::path addon = std::filesystem::path(installDirectory_) / L"build" / L"Release" / L"dpudd-addon.node";
    if (!std::filesystem::exists(addon, ec)) {
      Logger::Instance().Warn(
          "build\\Release\\dpudd-addon.node is missing; the fingerprint scanner will not work until it is packaged "
          "(run 'npm run build:addon' in kiosk-service before generating the bundle).");
    }
  }

  Logger::Instance().Info("npm dependencies installed.");
  return true;
}

bool SetupOrchestrator::Step10WriteEnvAndTrayConfig(std::string& error) {
  if (!EnsureEnvFilePresent(error)) {
    return false;
  }
  if (!EnsureTrayConfigPresent(error)) {
    return false;
  }

  Logger::Instance().Info("Wrote .env with " + std::to_string(config_.env.size()) + " keys ("
      + Component(ComponentId::Fingerprint).enableEnvKey + "="
      + EnvStr(config_.env, Component(ComponentId::Fingerprint).enableEnvKey, "") + ", "
      + Component(ComponentId::Relay).enableEnvKey + "="
      + EnvStr(config_.env, Component(ComponentId::Relay).enableEnvKey, "") + ", "
      + Component(ComponentId::Database).enableEnvKey + "="
      + EnvStr(config_.env, Component(ComponentId::Database).enableEnvKey, "") + ").");
  return true;
}

bool SetupOrchestrator::Step11ConfigureFirewall(std::string& error) {
  return EnsureFirewallRules(isFirstInstall_, error);
}

bool SetupOrchestrator::Step12RegisterWindowsService(std::string& error) {
  return EnsureWindowsServiceRegistered(error);
}

bool SetupOrchestrator::Step13StartServiceAndTray(std::string& error) {
  if (config_.overrides.trayEnabled) {
    if (!EnsureTrayTaskRegistered(error)) {
      return false;
    }
  } else {
    Logger::Instance().Info("optional_overrides.tray_enabled=false: tray icon not installed.");
  }

  if (!config_.autoStart) {
    Logger::Instance().Info(config_.overrides.trayEnabled
        ? "auto_start=false: service registered (manual start), not started; tray task registered, not launched."
        : "auto_start=false: service registered (manual start), not started.");
    return true;
  }

  if (!EnsureWindowsServiceRunning(error)) {
    return false;
  }
  if (!EmitServiceLogPreview(error)) {
    return false;
  }
  if (config_.overrides.trayEnabled && !EnsureTrayControllerRunning(error)) {
    return false;
  }
  return true;
}

bool SetupOrchestrator::Step14HealthCheck(std::string& error) {
  return RunHealthChecks(error);
}

bool SetupOrchestrator::Step15WriteDeploymentMetadata(std::string& error) {
  json metadata = ConfigPackageManager::BuildPayload(config_);
  if (!metadata.is_object()) {
    metadata = json::object();
  }

  metadata["schema_version"] = 3;
  metadata["installation_status"] = "INSTALLED";
  metadata["installed_at"] = IsoTimestampNow();
  metadata["installer_version"] = kInstallerVersion;
  metadata["install_path"] = WideToUtf8(installDirectory_);
  metadata["service_name"] = config_.serviceName;
  metadata["service_host_executable"] = WideToUtf8(product::kServiceHostExecutable);
  metadata["auto_start"] = config_.autoStart;
  metadata["package_path"] = WideToUtf8(packagePath_);
  metadata["cloudflared_token"] = config_.cloudflaredToken;

  if (!metadata.contains("firewall") || !metadata["firewall"].is_object()) {
    metadata["firewall"] = json::object();
  }
  metadata["firewall"]["manage_rules"] = config_.firewall.manageRules;
  metadata["firewall"]["rules"] = firewallRuleNames_;

  const std::filesystem::path metadataPath = ProgramDataPath(product::kMetadataFileName);
  if (!fileManager_.WriteUTF8File(metadataPath.wstring(), metadata.dump(2), true, error)) {
    return false;
  }

  // The metadata carries every secret (tunnel token, API key, gateway token, broker password); it must
  // never stay behind readable by the kiosk logon user.
  std::string aclError;
  if (!fileManager_.SetSecureACL(metadataPath.wstring(), aclError)) {
    std::error_code removeError;
    std::filesystem::remove(metadataPath, removeError);
    error = "Failed restricting last_install.json to administrators (file removed): " + aclError;
    return false;
  }
  // IsAlreadyInstalled only trusts metadata owned by Administrators/SYSTEM on the next run.
  std::string ownerError;
  if (!fileManager_.SetOwnerToAdministrators(metadataPath.wstring(), ownerError)) {
    Logger::Instance().Warn("Could not make Administrators the owner of last_install.json: " + ownerError);
  }

  return true;
}

bool SetupOrchestrator::Step16FinalizeSuccessMarker(std::string& error) {
  const std::filesystem::path markerPath = std::filesystem::path(installDirectory_) / product::kSuccessMarkerName;
  return fileManager_.WriteUTF8File(markerPath.wstring(), "ok\n", false, error);
}

// ---------------------------------------------------------------------------------------------
// Config helpers
// ---------------------------------------------------------------------------------------------

void SetupOrchestrator::ApplyConfigDefaults() {
  if (config_.installPath.empty()) {
    config_.installPath = product::kInstallPathDefault;
  }
  if (config_.serviceName.empty()) {
    config_.serviceName = product::kServiceNameDefaultUtf8;
  }
  if (config_.sdk.architecture.empty()) {
    config_.sdk.architecture = "auto";
  }
  if (config_.mosquitto.installDir.empty()) {
    config_.mosquitto.installDir = L"C:\\Program Files\\mosquitto";
  }
  if (config_.mosquitto.bindAddress.empty()) {
    config_.mosquitto.bindAddress = "0.0.0.0";
  }

  OptionalOverrides& overrides = config_.overrides;
  const OptionalOverrides defaults{};
  if (overrides.npmInstallTimeoutSeconds < 1) {
    overrides.npmInstallTimeoutSeconds = defaults.npmInstallTimeoutSeconds;
  }
  if (overrides.chocoInstallTimeoutSeconds < 1) {
    overrides.chocoInstallTimeoutSeconds = defaults.chocoInstallTimeoutSeconds;
  }
  if (overrides.cloudflaredInstallTimeoutSeconds < 1) {
    overrides.cloudflaredInstallTimeoutSeconds = defaults.cloudflaredInstallTimeoutSeconds;
  }
  if (overrides.healthCheckTimeoutSeconds < 1) {
    overrides.healthCheckTimeoutSeconds = defaults.healthCheckTimeoutSeconds;
  }
  if (overrides.serviceStartupDelaySeconds < 0) {
    overrides.serviceStartupDelaySeconds = 0;
  }
}

void SetupOrchestrator::RegisterRedactedValues() const {
  auto redact = [](const std::string& value) {
    if (value.empty()) {
      return;
    }
    Logger::Instance().AddRedactedValue(value);
    ProcessController::AddRedactedValue(Utf8ToWide(value));
  };

  redact(config_.cloudflaredToken);
  for (const auto& component : Components()) {
    for (const auto& key : component.secretEnvKeys) {
      const auto it = config_.env.find(key);
      if (it != config_.env.end()) {
        redact(it->second);
      }
    }
  }
  redact(config_.mosquitto.password);
  redact(config_.hub.mysql.password);
  redact(config_.hub.mysql.rootPassword);
  redact(config_.hub.activationCode);
}

void SetupOrchestrator::LogComponentSummary() const {
  const bool relay = config_.IsEnabled(ComponentId::Relay);
  Logger::Instance().Info(std::string("Components: fingerprint=") + OnOff(config_.IsEnabled(ComponentId::Fingerprint))
      + " relay=" + OnOff(relay)
      + " cloudflared=" + OnOff(config_.HasCloudflared())
      + " mosquitto_install=" + OnOff(relay && config_.mosquitto.installViaChoco)
      + " mosquitto_configure=" + OnOff(relay && config_.mosquitto.configureListener)
      + " offline_database=" + OnOff(config_.IsEnabled(ComponentId::Database)));
}

// ---------------------------------------------------------------------------------------------
// Legacy fingerprint deployment
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::RetireLegacyFingerprintService(std::string& error) {
  error.clear();

  std::vector<std::wstring> names;
  auto addName = [&](const std::wstring& candidate) {
    if (candidate.empty() || EqualsIgnoreCase(candidate, ServiceNameWide())) {
      return;
    }
    for (const auto& existing : names) {
      if (EqualsIgnoreCase(existing, candidate)) {
        return;
      }
    }
    names.push_back(candidate);
  };

  // Only the legacy service's own node process is stopped, never every "node server.js" on the PC.
  std::wstring legacyInstallPath = L"C:\\FingerprintService";
  std::error_code ec;
  if (std::filesystem::exists(product::kLegacyMetadataPath, ec)) {
    json legacy;
    std::string readError;
    if (ReadJsonFile(product::kLegacyMetadataPath, legacy, readError) && legacy.is_object()) {
      addName(Utf8ToWide(JsonString(legacy, "service_name", {})));
      const std::wstring configuredPath = Utf8ToWide(JsonString(legacy, "install_path", {}));
      if (!configuredPath.empty()) {
        legacyInstallPath = configuredPath;
      }
    } else if (!readError.empty()) {
      Logger::Instance().Warn("Legacy fingerprint metadata could not be read: " + readError);
    }
  }
  for (const wchar_t* name : product::kLegacyFingerprintServiceNames) {
    addName(name);
  }

  for (const auto& name : names) {
    const std::string nameUtf8 = WideToUtf8(name);

    bool registered = false;
    std::string probeError;
    if (!IsWindowsServiceRegistered(name, registered, probeError)) {
      Logger::Instance().Warn("Could not probe legacy service '" + nameUtf8 + "': " + probeError);
    } else if (registered) {
      std::wstring pathName;
      std::string pathError;
      if (!QueryWindowsServicePath(name, pathName, pathError)) {
        Logger::Instance().Warn("Could not read the binary path of service '" + nameUtf8 + "': " + pathError);
      } else {
        const std::wstring lowerPath = ToLowerWide(pathName);
        const bool isFingerprintHost = lowerPath.find(Utf8ToWide(product::kLegacyServiceHostMarker)) != std::wstring::npos
            || lowerPath.find(kNssmMarker) != std::wstring::npos;
        if (isFingerprintHost) {
          std::string stopError;
          if (!StopWindowsService(name, stopError)) {
            Logger::Instance().Warn("Failed stopping legacy service '" + nameUtf8 + "': " + stopError);
          }
          std::string deleteError;
          if (!DeleteWindowsService(name, deleteError)) {
            Logger::Instance().Warn("Failed deleting legacy service '" + nameUtf8 + "': " + deleteError);
          } else {
            Logger::Instance().Info("Retired legacy fingerprint service '" + nameUtf8 + "'.");
          }
        } else {
          Logger::Instance().Warn("Service " + nameUtf8 + " exists but is not the Gyms Software fingerprint host; left alone.");
        }
      }
    }

    const std::wstring trayTask = name + L"-Tray";
    std::string taskError;
    if (!startupManager_.DeleteTask(trayTask, taskError)) {
      Logger::Instance().Debug("Legacy tray task '" + WideToUtf8(trayTask) + "' not removed: " + taskError);
    }
    std::string runError;
    if (!startupManager_.DeleteRegistryRunFallback(trayTask, runError)) {
      Logger::Instance().Debug("Legacy tray Run value '" + WideToUtf8(trayTask) + "' not removed: " + runError);
    }
  }

  const std::wstring trayScript = EscapeForSingleQuotedPowerShell(product::kLegacyTrayScriptName);
  const std::wstring entryScript = EscapeForSingleQuotedPowerShell(
      (std::filesystem::path(legacyInstallPath) / kLegacyEntryScriptMarker).wstring());
  const std::wstring psCommand =
      L"$tray='" + trayScript + L"'; $entry='" + entryScript + L"'; "
      L"Get-CimInstance Win32_Process -Filter 'Name=''powershell.exe''' -ErrorAction SilentlyContinue | "
      L"Where-Object { $_.ProcessId -ne $PID -and $_.CommandLine -and $_.CommandLine -like ('*'+$tray+'*') } | "
      L"ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue; Write-Output ('stopped_tray=' + $_.ProcessId) }; "
      L"Get-CimInstance Win32_Process -Filter 'Name=''node.exe''' -ErrorAction SilentlyContinue | "
      L"Where-Object { $_.CommandLine -and $_.CommandLine -like ('*'+$entry+'*') } | "
      L"ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue; Write-Output ('stopped_node=' + $_.ProcessId) }; "
      L"exit 0";

  ProcessResult result{};
  std::string runError;
  if (!processController_.runHidden(L"powershell.exe", PowerShellCommandArguments(psCommand), 15000, result, runError)) {
    Logger::Instance().Warn("Failed stopping legacy fingerprint processes: " + runError);
  } else {
    const std::string output = TrimTrailingNewlines(result.stdoutText);
    if (!output.empty()) {
      Logger::Instance().Info("Stopped legacy fingerprint process(es): " + output);
    }
  }

  return true;
}

bool SetupOrchestrator::StopLegacyUninstallCleanupLoops(std::string& error) const {
  error.clear();
  if (installDirectory_.empty()) {
    return true;
  }

  const std::wstring escapedInstallPath = EscapeForSingleQuotedPowerShell(installDirectory_);
  const std::wstring psCommand =
      L"$installPath='" + escapedInstallPath + L"'; "
      L"$procs=Get-CimInstance Win32_Process -Filter 'Name=''cmd.exe''' -ErrorAction SilentlyContinue | "
      L"Where-Object { "
      L"  $_.CommandLine -and "
      L"  $_.CommandLine -match '(?i)for\\s+/l\\s+%i\\s+in\\s+\\(1,1,600\\)' -and "
      L"  $_.CommandLine -match '(?i)rmdir\\s+/s\\s+/q' -and "
      L"  $_.CommandLine -like ('*'+$installPath+'*') "
      L"}; "
      L"$stopped=0; "
      L"foreach($proc in $procs){ "
      L"  Stop-Process -Id $proc.ProcessId -Force -ErrorAction SilentlyContinue; "
      L"  $stopped++ "
      L"}; "
      L"if($stopped -gt 0){ Write-Output ('stopped_cleanup_loops=' + $stopped) }; "
      L"exit 0";

  ProcessResult result{};
  std::string runError;
  if (!processController_.runHidden(L"powershell.exe", PowerShellCommandArguments(psCommand), 20000, result, runError)) {
    error = "Failed to query cleanup loop processes: " + runError;
    return false;
  }

  const std::string output = TrimTrailingNewlines(result.stdoutText);
  if (!output.empty()) {
    Logger::Instance().Warn("Stopped legacy uninstall cleanup process(es): " + output);
  }

  return true;
}

// ---------------------------------------------------------------------------------------------
// Packaged files
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::ApplyServiceFallbackCopy(std::string& error) const {
  error.clear();
  if (packageDirectory_.empty()) {
    return true;
  }

  const std::filesystem::path fallbackRoot = std::filesystem::path(packageDirectory_) / L"service-fallback";
  std::error_code ec;
  if (!std::filesystem::exists(fallbackRoot, ec) || ec || !std::filesystem::is_directory(fallbackRoot, ec)) {
    return true;
  }

  Logger::Instance().Warn("Applying service-fallback bundle from: " + WideToUtf8(fallbackRoot.wstring()));
  for (const auto& entry : std::filesystem::recursive_directory_iterator(fallbackRoot, ec)) {
    if (ec) {
      error = "Failed enumerating service-fallback directory: " + ec.message();
      return false;
    }

    if (!entry.is_regular_file(ec)) {
      if (ec) {
        error = "Failed probing service-fallback entry: " + ec.message();
        return false;
      }
      continue;
    }

    const std::filesystem::path relative = std::filesystem::relative(entry.path(), fallbackRoot, ec);
    if (ec) {
      error = "Failed resolving service-fallback relative path: " + ec.message();
      return false;
    }

    const std::filesystem::path destination = std::filesystem::path(installDirectory_) / relative;
    std::filesystem::create_directories(destination.parent_path(), ec);
    if (ec) {
      error = "Failed creating destination directory for fallback copy: " + ec.message();
      return false;
    }

    std::filesystem::copy_file(entry.path(), destination, std::filesystem::copy_options::overwrite_existing, ec);
    if (ec) {
      error = "Failed copying fallback file '" + WideToUtf8(relative.wstring()) + "': " + ec.message();
      return false;
    }
  }

  return true;
}

bool SetupOrchestrator::EnsureServiceRuntimeFilesPresent(std::string& error) {
  const std::vector<std::string> required = RequiredLogicalNames(config_.componentEnabled);
  const auto existsInInstallDir = [this](const std::string& logicalName) -> bool {
    std::error_code ec;
    const std::filesystem::path fullPath = std::filesystem::path(installDirectory_) / Utf8ToWide(logicalName);
    return std::filesystem::exists(fullPath, ec) && !ec;
  };

  auto missing = MissingLogicalNames(required, existsInInstallDir);
  if (missing.empty()) {
    return true;
  }

  Logger::Instance().Warn("Missing required service files after extraction: " + JoinNames(missing));
  for (const auto& logicalName : missing) {
    const bool wasPackaged = std::find(config_.packagedFiles.begin(), config_.packagedFiles.end(), logicalName) != config_.packagedFiles.end();
    if (!wasPackaged) {
      continue;
    }

    const std::filesystem::path target = std::filesystem::path(installDirectory_) / Utf8ToWide(logicalName);
    if (!configPackageManager_.ExtractFileToDisk(logicalName, target.wstring())) {
      Logger::Instance().Warn("Failed self-heal extraction for file: " + logicalName);
    }
  }

  missing = MissingLogicalNames(required, existsInInstallDir);
  if (missing.empty()) {
    return true;
  }

  std::string fallbackError;
  if (!ApplyServiceFallbackCopy(fallbackError)) {
    error = fallbackError;
    return false;
  }

  missing = MissingLogicalNames(required, existsInInstallDir);
  if (missing.empty()) {
    return true;
  }

  error = "Required kiosk service files are missing: " + JoinNames(missing);
  return false;
}

// ---------------------------------------------------------------------------------------------
// .env, tray-config.json, node_modules
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::EnsureEnvFilePresent(std::string& error) {
  if (config_.env.empty()) {
    error = "Cannot write .env: the package has no env values.";
    return false;
  }

  const std::filesystem::path envPath = std::filesystem::path(installDirectory_) / L".env";
  if (!envWriter_.Write(envPath.wstring(), config_.env, error)) {
    return false;
  }

  if (!fileManager_.SetSecureACL(envPath.wstring(), error)) {
    return false;
  }

  std::string body;
  if (!ReadFileBinary(envPath, body)) {
    error = ".env verification failed after write (file could not be opened).";
    return false;
  }

  const EnvMap parsed = dotenv::Parse(body);
  for (const auto& [key, value] : config_.env) {
    const auto it = parsed.find(key);
    if (it == parsed.end() || it->second != value) {
      error = ".env verification failed after write (key: " + key + ").";
      return false;
    }
  }

  return true;
}

bool SetupOrchestrator::EnsureTrayConfigPresent(std::string& error) const {
  const json trayConfig = BuildTrayConfigJson(config_, installDirectory_);
  const std::filesystem::path configPath = std::filesystem::path(installDirectory_) / product::kTrayConfigName;
  return fileManager_.WriteUTF8File(configPath.wstring(), trayConfig.dump(2) + "\n", false, error);
}

std::wstring SetupOrchestrator::NpmInstallArguments() const {
  std::wstring arguments = L"/c cd /d " + QuotePath(installDirectory_)
      + L" && " + QuotePath(npmCommand_)
      + L" install --omit=dev --no-fund --no-audit --ignore-scripts";
  if (!config_.overrides.npmRegistry.empty()) {
    arguments += L" --registry " + Utf8ToWide(config_.overrides.npmRegistry);
  }
  return arguments;
}

bool SetupOrchestrator::RunNpmInstall(std::string& error) {
  if (npmCommand_.empty() && !ResolveNpmCommand(npmCommand_, error)) {
    return false;
  }

  const std::wstring arguments = NpmInstallArguments();
  Logger::Instance().Info("Running: cmd.exe " + WideToUtf8(arguments));

  const DWORD timeoutMs = static_cast<DWORD>(config_.overrides.npmInstallTimeoutSeconds) * 1000u;
  ProcessResult result{};
  std::string runError;
  if (!processController_.runWithAutoHeal(L"cmd.exe", arguments, timeoutMs, result, runError)) {
    error = "npm install failed: " + runError;
    return false;
  }
  if (result.exitCode != 0) {
    error = "npm install returned non-zero exit code: " + std::to_string(result.exitCode);
    const std::string output = TrimTrailingNewlines(result.stderrText.empty() ? result.stdoutText : result.stderrText);
    if (!output.empty()) {
      error += " (" + output + ")";
    }
    return false;
  }

  return true;
}

bool SetupOrchestrator::VerifyNodeModules(std::string& error) const {
  const std::filesystem::path nodeModules = std::filesystem::path(installDirectory_) / L"node_modules";
  std::error_code ec;
  const bool mqttPresent = std::filesystem::exists(nodeModules / L"mqtt" / L"package.json", ec);
  const bool wsPresent = std::filesystem::exists(nodeModules / L"ws" / L"package.json", ec);
  if (mqttPresent && wsPresent) {
    return true;
  }

  error = "npm install finished but node_modules is incomplete (mqtt/ws missing).";
  return false;
}

bool SetupOrchestrator::EnsureNodeModulesPresent(std::string& error) {
  std::string verifyError;
  if (npmManifestChanged_) {
    Logger::Instance().Info("package.json / package-lock.json changed with this package; running npm install.");
  } else if (VerifyNodeModules(verifyError)) {
    return true;
  } else {
    Logger::Instance().Warn("node_modules is incomplete; running npm install (self-heal).");
  }
  if (!RunNpmInstall(error)) {
    return false;
  }
  return VerifyNodeModules(error);
}

// ---------------------------------------------------------------------------------------------
// Chocolatey, Node, npm, cloudflared
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::ResolveChocolateyExecutable(std::wstring& chocoPathOut, std::string& error) const {
  const std::vector<std::filesystem::path> candidates = {
    std::filesystem::path(ChocolateyRoot()) / L"bin" / L"choco.exe",
    std::filesystem::path(kDefaultChocolateyRoot) / L"bin" / L"choco.exe",
  };

  std::error_code ec;
  for (const auto& candidate : candidates) {
    if (std::filesystem::exists(candidate, ec)) {
      chocoPathOut = candidate.wstring();
      return true;
    }
  }

  return ResolveWithWhere(processController_, L"choco", chocoPathOut, error);
}

bool SetupOrchestrator::EnsureChocolateyInstalled(std::string& error) {
  std::wstring chocoPath;
  std::string resolveError;
  if (ResolveChocolateyExecutable(chocoPath, resolveError)) {
    chocoExecutable_ = chocoPath;
    Logger::Instance().Info("Chocolatey already installed: " + WideToUtf8(chocoPath));
    return true;
  }

  Logger::Instance().Info("Chocolatey not found. Installing now.");

  const std::wstring installScript =
      L"-NoProfile -ExecutionPolicy Bypass -Command \""
      L"Set-ExecutionPolicy Bypass -Scope Process -Force; "
      L"[System.Net.ServicePointManager]::SecurityProtocol = "
      L"[System.Net.ServicePointManager]::SecurityProtocol -bor 3072; "
      L"iex ((New-Object System.Net.WebClient).DownloadString('https://community.chocolatey.org/install.ps1'))\"";

  ProcessResult installResult{};
  std::string runError;
  if (!processController_.runWithAutoHeal(L"powershell.exe", installScript, 10 * 60 * 1000, installResult, runError) || installResult.exitCode != 0) {
    error = "Chocolatey install failed: " + runError;
    return false;
  }

  if (!ResolveChocolateyExecutable(chocoPath, resolveError)) {
    error = "Chocolatey install completed but executable could not be resolved: " + resolveError;
    return false;
  }

  chocoExecutable_ = chocoPath;
  return true;
}

bool SetupOrchestrator::IsChocoPackageInstalled(const std::string& packageName, bool& installed, std::string& error) const {
  error.clear();

  const std::wstring packageWide = Utf8ToWide(packageName);
  const std::filesystem::path nupkg = std::filesystem::path(ChocolateyRoot()) / L"lib" / packageWide / (packageWide + L".nupkg");

  std::error_code ec;
  installed = std::filesystem::exists(nupkg, ec) && !ec;
  return true;
}

bool SetupOrchestrator::EnsureChocoPackageInstalled(const std::string& packageName, std::string& error) {
  Logger::Instance().Info("Ensuring Chocolatey package is installed: " + packageName);
  bool installed = false;
  if (!IsChocoPackageInstalled(packageName, installed, error)) {
    return false;
  }

  if (installed) {
    Logger::Instance().Info("Package already installed: " + packageName);
    return true;
  }

  std::wstring chocoPath;
  if (!ResolveChocolateyExecutable(chocoPath, error)) {
    return false;
  }

  const std::wstring packageWide = Utf8ToWide(packageName);
  const DWORD timeoutMs = static_cast<DWORD>(config_.overrides.chocoInstallTimeoutSeconds) * 1000u;
  ProcessResult installResult{};
  std::string runError;
  Logger::Instance().Info("Installing package via choco: " + packageName);
  if (!processController_.runWithAutoHeal(chocoPath, L"install " + packageWide + L" -y --no-progress --accept-license", timeoutMs, installResult, runError)
      || installResult.exitCode != 0) {
    error = "Chocolatey package install failed for '" + packageName + "': " + runError;
    return false;
  }

  if (!IsChocoPackageInstalled(packageName, installed, error) || !installed) {
    error = "Chocolatey package verification failed for '" + packageName + "'.";
    return false;
  }

  return true;
}

bool SetupOrchestrator::ResolveCloudflaredExecutable(std::wstring& cloudflaredPathOut, std::string& error) const {
  const std::vector<std::filesystem::path> candidates = {
    std::filesystem::path(L"C:\\Program Files\\cloudflared\\cloudflared.exe"),
    std::filesystem::path(L"C:\\Program Files (x86)\\cloudflared\\cloudflared.exe"),
    std::filesystem::path(ChocolateyRoot()) / L"bin" / L"cloudflared.exe",
    std::filesystem::path(kDefaultChocolateyRoot) / L"bin" / L"cloudflared.exe",
  };

  std::error_code ec;
  for (const auto& candidate : candidates) {
    if (std::filesystem::exists(candidate, ec)) {
      cloudflaredPathOut = candidate.wstring();
      return true;
    }
  }

  return ResolveWithWhere(processController_, L"cloudflared", cloudflaredPathOut, error);
}

bool SetupOrchestrator::ResolveNodeExecutable(std::wstring& nodePathOut, std::string& error) const {
  std::vector<std::filesystem::path> candidates;
  if (!installDirectory_.empty()) {
    candidates.emplace_back(std::filesystem::path(installDirectory_) / L"node.exe");
  }
  candidates.emplace_back(L"C:\\Program Files\\nodejs\\node.exe");
  candidates.emplace_back(L"C:\\Program Files (x86)\\nodejs\\node.exe");

  std::error_code ec;
  for (const auto& candidate : candidates) {
    if (std::filesystem::exists(candidate, ec)) {
      nodePathOut = candidate.wstring();
      return true;
    }
  }

  return ResolveWithWhere(processController_, L"node", nodePathOut, error);
}

bool SetupOrchestrator::ResolveNpmCommand(std::wstring& npmPathOut, std::string& error) const {
  std::error_code ec;
  if (!nodeExecutable_.empty()) {
    const std::filesystem::path candidate = std::filesystem::path(nodeExecutable_).parent_path() / L"npm.cmd";
    if (std::filesystem::exists(candidate, ec)) {
      npmPathOut = candidate.wstring();
      return true;
    }
  }

  std::string whereError;
  if (ResolveWithWhere(processController_, L"npm.cmd", npmPathOut, whereError)) {
    return true;
  }

  error = "Unable to locate npm.cmd next to node.exe.";
  return false;
}

// ---------------------------------------------------------------------------------------------
// Component prerequisites (DigitalPersona SDK, Mosquitto)
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::EnsureComponentPrerequisites(std::string& error) {
  for (const auto& component : Components()) {
    if (!config_.IsEnabled(component.id)) {
      continue;
    }

    switch (component.prerequisite) {
      case PrerequisiteKind::DigitalPersonaSdk:
        if (!config_.sdk.install) {
          Logger::Instance().Info(component.displayName + ": SDK installation disabled by the package (components.fingerprint.sdk.install=false).");
          break;
        }
        if (!ResolveTargetSdkArchitecture(error)) {
          return false;
        }
        if (!EnsureFingerprintSdkInstalled(error)) {
          return false;
        }
        break;

      case PrerequisiteKind::MosquittoBroker:
        if (!config_.mosquitto.configureListener) {
          Logger::Instance().Info(component.displayName + ": Mosquitto listener configuration disabled by the package (configure_listener=false).");
          break;
        }
        Logger::Instance().Info("Configuring the Mosquitto listener for " + component.displayName + ".");
        if (!mosquitto_.Apply(config_.mosquitto, firewallManager_, error)) {
          return false;
        }
        break;

      case PrerequisiteKind::OfflineHub:
        // MySQL, PHP and the app are set up in their own step, after npm: the app swap has to stop the
        // kiosk service (its sync runs PHP in the app folder), which is only safe once files are in place.
        break;

      case PrerequisiteKind::None:
        break;
    }
  }

  return true;
}

bool SetupOrchestrator::ResolveTargetSdkArchitecture(std::string& error) {
  std::string requested = ToLowerAscii(config_.sdk.architecture);

  if (requested.empty() || requested == "auto") {
    requested = systemDetector_.ProcessorArchitecture();
    Logger::Instance().Info("sdk.architecture=auto resolved to " + requested + ".");
  } else {
    Logger::Instance().Info("Using explicit sdk.architecture override: " + requested + ".");
  }

  if (requested == "arm64") {
    error = "DigitalPersona SDK is not available for ARM64.";
    return false;
  }

  if (requested != "x64" && requested != "x86") {
    error = "Unsupported sdk.architecture value: " + requested;
    return false;
  }

  resolvedSdkArchitecture_ = requested;
  return true;
}

bool SetupOrchestrator::EnsureFingerprintSdkInstalled(std::string& error) {
  Logger::Instance().Info("Checking existing DigitalPersona SDK installation...");
  if (IsFingerprintSdkInstalled()) {
    Logger::Instance().Debug("SKIPPED SDK INSTALL SDK ALREADY INSTALLED");
    WriteSdkInstallMarker();
    return true;
  }

  if (HasSdkInstallMarker()) {
    Logger::Instance().Debug("SKIPPED SDK INSTALL MARKER FOUND");
    return true;
  }

  Logger::Instance().Info("DigitalPersona SDK not detected. Starting bundled SDK installer.");
  if (!InstallBundledSdk(error)) {
    return false;
  }
  WriteSdkInstallMarker();
  if (!IsFingerprintSdkInstalled()) {
    Logger::Instance().Warn("DigitalPersona SDK installer completed, but verification markers are not visible yet. Continuing installation (reboot may be required).");
    return true;
  }

  Logger::Instance().Info("DigitalPersona SDK verification succeeded after installation.");
  return true;
}

bool SetupOrchestrator::IsFingerprintSdkInstalled() const {
  std::vector<std::filesystem::path> binDirs;

  wchar_t* dpuddPath = nullptr;
  std::size_t dpuddPathLength = 0;
  if (_wdupenv_s(&dpuddPath, &dpuddPathLength, L"DPUDD_PATH") == 0 && dpuddPath != nullptr) {
    if (dpuddPathLength > 1) {
      binDirs.emplace_back(dpuddPath);
    }
    std::free(dpuddPath);
  }

  const auto configuredDpudd = config_.env.find("DPUDD_PATH");
  if (configuredDpudd != config_.env.end() && !configuredDpudd->second.empty()) {
    binDirs.emplace_back(Utf8ToWide(configuredDpudd->second));
  }

  binDirs.emplace_back(L"C:\\Program Files\\DigitalPersona\\Bin");
  binDirs.emplace_back(L"C:\\Program Files (x86)\\DigitalPersona\\Bin");
  binDirs.emplace_back(L"C:\\Program Files\\DigitalPersona\\U.are.U SDK\\Bin");
  binDirs.emplace_back(L"C:\\Program Files\\DigitalPersona\\U.are.U SDK\\Windows\\Bin");
  binDirs.emplace_back(L"C:\\Program Files (x86)\\DigitalPersona\\U.are.U SDK\\Bin");
  binDirs.emplace_back(L"C:\\Program Files (x86)\\DigitalPersona\\U.are.U SDK\\Windows\\Bin");

  auto hasRuntimeCore = [](const std::filesystem::path& binDir) -> bool {
    const std::vector<std::filesystem::path> coreCandidates = {
      binDir / L"DPDeviceLumidigmVcom.dll",
      binDir / L"DPFPEngineDP.dll",
      binDir / L"DPWebFP.dll",
      binDir / L"DPDevice2.dll",
      binDir / L"DPDevice5.dll",
      binDir / L"DPJasPer.dll",
    };

    int found = 0;
    std::error_code ec;
    for (const auto& candidate : coreCandidates) {
      if (std::filesystem::exists(candidate, ec)) {
        ++found;
      }
    }

    // Require at least two runtime DLL markers to avoid false positives.
    return found >= 2;
  };

  auto hasLegacyApiDlls = [](const std::filesystem::path& binDir) -> bool {
    std::error_code ec;
    return std::filesystem::exists(binDir / L"dpfpdd.dll", ec)
        && std::filesystem::exists(binDir / L"dpfj.dll", ec);
  };

  auto hasDpuddRuntime = [](const std::filesystem::path& binDir) -> bool {
    const std::vector<std::filesystem::path> directCandidates = {
      binDir / L"dpuddu.dll",
      binDir / L"dpudd.dll",
      binDir / L"DPUDDU.DLL",
      binDir / L"DPUDD.DLL",
    };

    std::error_code ec;
    for (const auto& candidate : directCandidates) {
      if (std::filesystem::exists(candidate, ec)) {
        return true;
      }
    }

    if (!std::filesystem::exists(binDir, ec) || ec || !std::filesystem::is_directory(binDir, ec)) {
      return false;
    }

    for (const auto& entry : std::filesystem::directory_iterator(binDir, ec)) {
      if (ec || !entry.is_regular_file()) {
        continue;
      }

      const auto ext = entry.path().extension().wstring();
      if (_wcsicmp(ext.c_str(), L".dll") != 0) {
        continue;
      }

      const std::wstring name = ToLowerWide(entry.path().filename().wstring());
      if (name.find(L"dpudd") != std::wstring::npos) {
        return true;
      }
    }

    return false;
  };

  std::error_code ec;
  for (const auto& binDir : binDirs) {
    if (!std::filesystem::exists(binDir, ec) || !std::filesystem::is_directory(binDir, ec)) {
      continue;
    }

    const bool coreReady = hasLegacyApiDlls(binDir) || hasRuntimeCore(binDir);
    if (!coreReady) {
      continue;
    }

    // dpudd runtime is preferred when available; if not shipped by this SDK,
    // accept core runtime markers.
    if (hasDpuddRuntime(binDir) || hasRuntimeCore(binDir)) {
      return true;
    }
  }

  return false;
}

bool SetupOrchestrator::HasSdkInstallMarker() const {
  std::error_code ec;
  const std::filesystem::path markerPath = ProgramDataPath(product::kSdkMarkerFileName);
  if (!std::filesystem::exists(markerPath, ec)) {
    return false;
  }
  // A marker a standard user dropped into ProgramData must not skip the SDK install.
  return IsOwnedByAdministrators(markerPath, "sdk_installed.marker");
}

void SetupOrchestrator::WriteSdkInstallMarker() const {
  const std::filesystem::path markerPath = ProgramDataPath(product::kSdkMarkerFileName);
  std::error_code ec;
  std::filesystem::create_directories(markerPath.parent_path(), ec);
  if (ec) {
    Logger::Instance().Warn("Failed creating SDK marker directory: " + ec.message());
    return;
  }

  {
    std::ofstream marker(markerPath, std::ios::binary | std::ios::trunc);
    if (!marker.is_open()) {
      Logger::Instance().Warn("Failed writing SDK install marker.");
      return;
    }
    marker << IsoTimestampNow() << "\n";
  }

  // HasSdkInstallMarker only trusts a marker owned by Administrators/SYSTEM (a domain admin's token may
  // default the owner to their own account, so set it explicitly).
  std::string ownerError;
  if (!fileManager_.SetOwnerToAdministrators(markerPath.wstring(), ownerError)) {
    Logger::Instance().Warn("Could not make Administrators the owner of the SDK marker: " + ownerError);
  }
}

bool SetupOrchestrator::InstallBundledSdk(std::string& error) {
  const std::wstring arch = Utf8ToWide(resolvedSdkArchitecture_);
  const std::vector<std::filesystem::path> candidates = {
    std::filesystem::path(packageDirectory_) / L"SDK" / arch / L"setup.msi",
    std::filesystem::path(packageDirectory_) / L"SDK" / arch / L"setup.exe",
    std::filesystem::path(installDirectory_) / L"SDK" / arch / L"setup.msi",
    std::filesystem::path(installDirectory_) / L"SDK" / arch / L"setup.exe",
  };

  std::filesystem::path installerPath;
  std::error_code ec;
  for (const auto& candidate : candidates) {
    if (std::filesystem::exists(candidate, ec)) {
      installerPath = candidate;
      break;
    }
  }

  if (installerPath.empty()) {
    error = "DigitalPersona SDK is required for the fingerprint scanner, but no bundled SDK installer was found for architecture "
        + resolvedSdkArchitecture_ + ".";
    return false;
  }

  std::wstring executable = installerPath.wstring();
  std::wstring args;
  if (installerPath.extension() == L".msi") {
    executable = L"msiexec.exe";
    args = L"/i " + QuotePath(installerPath.wstring()) + L" /qn /norestart";
  } else {
    args = L"/s";
  }

  auto isSdkSuccessExitCode = [](DWORD code) -> bool {
    // 0    = success
    // 3010 = success, reboot required
    // 1641 = success, reboot initiated
    return code == 0 || code == 3010 || code == 1641;
  };

  Logger::Instance().Info("Installing bundled DigitalPersona SDK: " + WideToUtf8(executable) + " " + WideToUtf8(args));

  ProcessResult installResult{};
  std::string runError;
  if (!processController_.runHidden(executable, args, 20 * 60 * 1000, installResult, runError)) {
    Logger::Instance().Warn("SDK install (hidden) failed to launch/complete, retrying elevated once: " + runError);
    ProcessResult elevatedResult{};
    std::string elevatedError;
    if (!processController_.runElevated(executable, args, 20 * 60 * 1000, elevatedResult, elevatedError)) {
      error = "DigitalPersona SDK installation failed: " + elevatedError;
      return false;
    }
    installResult = elevatedResult;
  }

  if (!isSdkSuccessExitCode(installResult.exitCode)) {
    error = "DigitalPersona SDK installation failed with exit code " + std::to_string(installResult.exitCode) + ".";
    return false;
  }

  if (installResult.exitCode == 3010 || installResult.exitCode == 1641) {
    Logger::Instance().Warn("DigitalPersona SDK installed successfully, but a system reboot is required (exit code " + std::to_string(installResult.exitCode) + ").");
  }

  return true;
}

// ---------------------------------------------------------------------------------------------
// cloudflared / mosquitto services
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::EnsureCloudflaredServiceInstalled(std::string& error) {
  if (!config_.HasCloudflared()) {
    error = "No tunnel token in package.";
    return false;
  }

  bool registered = false;
  if (!IsWindowsServiceRegistered(product::kCloudflaredServiceName, registered, error)) {
    return false;
  }
  if (registered) {
    if (!isFirstInstall_) {
      Logger::Instance().Debug("SKIPPED CLOUDFLARED SERVICE INSTALL ALREADY REGISTERED");
      return true;
    }
    // On a fresh install, uninstall first so the current token is always applied.
    // A stale registration from a previous partial install would otherwise silently
    // keep the old (possibly wrong) tunnel token.
    Logger::Instance().Info("Cloudflared service already registered; uninstalling to apply the new token.");
    if (cloudflaredExecutable_.empty()) {
      std::string resolveErr;
      if (!ResolveCloudflaredExecutable(cloudflaredExecutable_, resolveErr)) {
        Logger::Instance().Warn("Unable to resolve cloudflared for service reinstall: " + resolveErr);
      }
    }
    if (!cloudflaredExecutable_.empty()) {
      ProcessResult uninstallResult{};
      std::string uninstallErr;
      const bool uninstallStarted = processController_.runElevated(cloudflaredExecutable_, L"service uninstall", 60000, uninstallResult, uninstallErr);
      if (!uninstallStarted || uninstallResult.exitCode != 0) {
        Logger::Instance().Warn("cloudflared service uninstall attempt did not complete cleanly: " + uninstallErr);
      }
    }
    registered = false;
    if (!IsWindowsServiceRegistered(product::kCloudflaredServiceName, registered, error)) {
      return false;
    }
    if (registered) {
      Logger::Instance().Warn("Cloudflared service still registered after uninstall attempt; proceeding.");
      return true;
    }
  }

  if (cloudflaredExecutable_.empty() && !ResolveCloudflaredExecutable(cloudflaredExecutable_, error)) {
    return false;
  }

  const std::wstring tokenWide = Utf8ToWide(config_.cloudflaredToken);
  const DWORD timeoutMs = static_cast<DWORD>(config_.overrides.cloudflaredInstallTimeoutSeconds) * 1000u;
  ProcessResult result{};
  std::string runError;
  Logger::Instance().Info("Installing cloudflared service token with administrative elevation.");
  if (!processController_.runElevated(cloudflaredExecutable_, L"service install " + QuotePath(tokenWide), timeoutMs, result, runError) || result.exitCode != 0) {
    error = "cloudflared service install failed: " + runError;
    return false;
  }

  if (!IsWindowsServiceRegistered(product::kCloudflaredServiceName, registered, error) || !registered) {
    error = "cloudflared service install ran, but service is not registered.";
    return false;
  }

  return true;
}

bool SetupOrchestrator::EnsureCloudflaredServiceRunning(std::string& error) {
  bool running = false;
  if (!IsWindowsServiceRunning(product::kCloudflaredServiceName, running, error)) {
    return false;
  }

  if (!running) {
    if (!StartWindowsService(product::kCloudflaredServiceName, error)) {
      return false;
    }
    std::this_thread::sleep_for(std::chrono::seconds(2));
    if (!IsWindowsServiceRunning(product::kCloudflaredServiceName, running, error) || !running) {
      error = "cloudflared service failed to reach running state.";
      return false;
    }
  }

  return true;
}

bool SetupOrchestrator::EnsureMosquittoServiceRunning(std::string& error) {
  bool running = false;
  if (!IsWindowsServiceRunning(product::kMosquittoServiceName, running, error)) {
    return false;
  }
  if (running) {
    return true;
  }

  Logger::Instance().Info("Mosquitto service is not running; starting it.");
  std::string startError;
  if (!StartWindowsService(product::kMosquittoServiceName, startError)) {
    error = "Mosquitto service '" + WideToUtf8(product::kMosquittoServiceName) + "' is not running: " + startError;
    return false;
  }
  std::this_thread::sleep_for(std::chrono::seconds(2));
  if (!IsWindowsServiceRunning(product::kMosquittoServiceName, running, error)) {
    return false;
  }
  if (!running) {
    error = "Mosquitto service '" + WideToUtf8(product::kMosquittoServiceName) + "' did not reach the running state.";
    return false;
  }
  return true;
}

// ---------------------------------------------------------------------------------------------
// Firewall
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::EnsureFirewallRules(bool firstInstall, std::string& error) {
  firewallRuleNames_.clear();

  if (!config_.firewall.manageRules) {
    Logger::Instance().Info("firewall.manage_rules=false: Windows Firewall rules left untouched.");
    return true;
  }

  for (const auto& component : Components()) {
    if (!config_.IsEnabled(component.id)) {
      continue;
    }

    for (const auto& rule : BuildFirewallRules(config_.serviceName, component, config_.env)) {
      const std::wstring name = Utf8ToWide(rule.displayName);
      bool created = false;
      std::string firewallError;
      if (!firewallManager_.EnsureInboundTcpRule(name, rule.port, created, firewallError)) {
        Logger::Instance().Warn("netsh reported: " + firewallError);
        error = "Failed creating firewall rule '" + rule.displayName + "'.";
        return false;
      }

      firewallRuleNames_.push_back(rule.displayName);
      Logger::Instance().Info(created
          ? "Created firewall rule '" + rule.displayName + "'."
          : "Firewall rule '" + rule.displayName + "' already present; port confirmed.");

      if (created && firstInstall) {
        createdFirewallRules_.push_back(name);
        PushRollback([this, name]() {
          std::string ignored;
          (void)firewallManager_.DeleteRule(name, ignored);
        });
      }
    }
  }

  // The tablets reach the offline hub's web server over the LAN.
  if (config_.IsEnabled(ComponentId::Database)) {
    const std::string ruleName = hub::HubWebFirewallRuleName(config_);
    const std::wstring name = Utf8ToWide(ruleName);
    bool created = false;
    std::string firewallError;
    if (!firewallManager_.EnsureInboundTcpRule(name, config_.hub.httpPort, created, firewallError)) {
      Logger::Instance().Warn("netsh reported: " + firewallError);
      error = "Failed creating firewall rule '" + ruleName + "'.";
      return false;
    }
    firewallRuleNames_.push_back(ruleName);
    Logger::Instance().Info(created ? "Created firewall rule '" + ruleName + "'." : "Firewall rule '" + ruleName + "' already present; port confirmed.");
    if (created && firstInstall) {
      createdFirewallRules_.push_back(name);
      PushRollback([this, name]() {
        std::string ignored;
        (void)firewallManager_.DeleteRule(name, ignored);
      });
    }
  }

  if (firewallRuleNames_.empty()) {
    Logger::Instance().Info("No firewall rules needed: every enabled listener binds to loopback.");
  }
  return true;
}

// ---------------------------------------------------------------------------------------------
// Windows service (GymKioskServiceHost.exe)
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::EnsureWindowsServiceRegistered(std::string& error) {
  const std::wstring serviceName = ServiceNameWide();
  const std::string serviceNameUtf8 = WideToUtf8(serviceName);

  if (nodeExecutable_.empty() && !ResolveNodeExecutable(nodeExecutable_, error)) {
    return false;
  }

  std::error_code ec;
  const std::filesystem::path serviceHostPath = std::filesystem::path(installDirectory_) / product::kServiceHostExecutable;
  if (!std::filesystem::exists(serviceHostPath, ec)) {
    error = "Cannot register " + serviceNameUtf8 + ": " + WideToUtf8(product::kServiceHostExecutable) + " not found.";
    return false;
  }

  const std::filesystem::path scriptPath = std::filesystem::path(installDirectory_) / product::kServiceEntryScript;
  if (!std::filesystem::exists(scriptPath, ec)) {
    error = "Cannot register " + serviceNameUtf8 + ": " + WideToUtf8(product::kServiceEntryScript) + " not found.";
    return false;
  }

  if (!EnsureServiceHostConfigPresent(error)) {
    return false;
  }

  const std::wstring startMode = config_.autoStart ? L"auto" : L"demand";

  bool registered = false;
  if (!IsWindowsServiceRegistered(serviceName, registered, error)) {
    return false;
  }

  if (registered) {
    std::wstring currentPath;
    if (!QueryWindowsServicePath(serviceName, currentPath, error)) {
      return false;
    }

    const std::string currentPathLower = ToLowerAscii(WideToUtf8(currentPath));
    if (currentPathLower.find(product::kServiceHostOwnershipMarker) != std::string::npos) {
      Logger::Instance().Info(serviceNameUtf8 + " is already registered to " + WideToUtf8(product::kServiceHostExecutable) + ".");

      ProcessResult configResult{};
      std::string configError;
      if (!processController_.runHidden(L"sc.exe", L"config " + QuotePath(serviceName) + L" start= " + startMode, 30000, configResult, configError)
          || configResult.exitCode != 0) {
        Logger::Instance().Warn("sc.exe config start= " + WideToUtf8(startMode) + " failed for " + serviceNameUtf8 + ": " + configError);
      }
      return true;
    }

    // Only a Gyms Software fingerprint host (or its nssm wrapper) is ours to replace; service_name is
    // operator-typed, so a collision with a vendor service must not delete that service.
    const bool legacyGymHost = currentPathLower.find(product::kLegacyServiceHostMarker) != std::string::npos
        || currentPathLower.find(WideToUtf8(kNssmMarker)) != std::string::npos;
    if (!legacyGymHost) {
      error = "Service " + serviceNameUtf8 + " exists and is not a Gyms Software host (" + WideToUtf8(currentPath)
          + "); choose another service_name.";
      return false;
    }

    Logger::Instance().Warn(serviceNameUtf8 + " is registered to a different host (" + WideToUtf8(currentPath)
        + "). Recreating the service with " + WideToUtf8(product::kServiceHostExecutable) + ".");
    if (!DeleteWindowsService(serviceName, error)) {
      return false;
    }
  }

  const std::filesystem::path serviceLogPath = ServiceStdoutLogPath();
  std::filesystem::create_directories(serviceLogPath.parent_path(), ec);
  if (ec) {
    error = "Failed creating service log directory: " + ec.message();
    return false;
  }

  ProcessResult result{};
  std::string runError;
  const std::wstring createArgs =
      L"create " + QuotePath(serviceName)
      + L" binPath= " + QuotePath(serviceHostPath.wstring())
      + L" start= " + startMode
      + L" DisplayName= " + QuotePath(serviceName);

  if (!processController_.runWithAutoHeal(L"sc.exe", createArgs, 120000, result, runError) || result.exitCode != 0) {
    error = "sc.exe create failed for " + serviceNameUtf8 + ": " + runError;
    const std::string output = TrimTrailingNewlines(result.stderrText.empty() ? result.stdoutText : result.stderrText);
    if (!output.empty()) {
      error += " (" + output + ")";
    }
    return false;
  }

  serviceCreatedThisRun_ = true;
  if (isFirstInstall_) {
    PushRollback([this, serviceName]() {
      std::string ignored;
      (void)DeleteWindowsService(serviceName, ignored);
    });
  }

  if (!processController_.runWithAutoHeal(L"sc.exe", L"description " + QuotePath(serviceName) + L" " + QuotePath(product::kServiceDescription), 30000, result, runError)
      || result.exitCode != 0) {
    Logger::Instance().Warn("sc.exe description failed for " + serviceNameUtf8 + ": " + runError);
  }

  if (!processController_.runWithAutoHeal(
          L"sc.exe",
          L"failure " + QuotePath(serviceName) + L" reset= 86400 actions= restart/5000/restart/10000/restart/30000",
          30000,
          result,
          runError)
      || result.exitCode != 0) {
    Logger::Instance().Warn("sc.exe failure (recovery actions) failed for " + serviceNameUtf8 + ": " + runError);
  }

  if (!IsWindowsServiceRegistered(serviceName, registered, error) || !registered) {
    error = serviceNameUtf8 + " registration verification failed.";
    return false;
  }

  Logger::Instance().Info("Registered Windows service " + serviceNameUtf8 + " (start= " + WideToUtf8(startMode) + ").");
  return true;
}

bool SetupOrchestrator::EnsureServiceHostConfigPresent(std::string& error) const {
  if (nodeExecutable_.empty()) {
    error = "Cannot write service host config: node executable is not resolved.";
    return false;
  }

  const std::filesystem::path scriptPath = std::filesystem::path(installDirectory_) / product::kServiceEntryScript;
  const std::filesystem::path configPath = std::filesystem::path(installDirectory_) / product::kServiceHostConfigName;

  json hostConfig;
  hostConfig["service_name"] = config_.serviceName;
  hostConfig["node_executable"] = WideToUtf8(nodeExecutable_);
  hostConfig["script_path"] = WideToUtf8(scriptPath.wstring());
  hostConfig["working_directory"] = WideToUtf8(installDirectory_);
  hostConfig["log_path"] = WideToUtf8(ServiceStdoutLogPath().wstring());

  return fileManager_.WriteUTF8File(configPath.wstring(), hostConfig.dump(2), true, error);
}

void SetupOrchestrator::WarnOnPortsInUse() const {
  std::vector<int> checked;
  for (const auto& component : Components()) {
    if (!config_.IsEnabled(component.id)) {
      continue;
    }
    for (const auto& spec : component.firewallRules) {
      const int port = EnvInt(config_.env, spec.portEnvKey, spec.defaultPort);
      if (port < 1 || port > 65535) {
        continue;
      }
      if (std::find(checked.begin(), checked.end(), port) != checked.end()) {
        continue;
      }
      checked.push_back(port);
      if (systemDetector_.IsTcpPortListening(static_cast<std::uint16_t>(port))) {
        Logger::Instance().Warn("Port " + std::to_string(port) + " is already in use; the kiosk service may fail to bind it.");
      }
    }
  }
}

bool SetupOrchestrator::EnsureWindowsServiceRunning(std::string& error) {
  const std::wstring serviceName = ServiceNameWide();
  const std::string serviceNameUtf8 = WideToUtf8(serviceName);

  bool registered = false;
  if (!IsWindowsServiceRegistered(serviceName, registered, error)) {
    return false;
  }
  if (!registered) {
    error = serviceNameUtf8 + " is not registered.";
    return false;
  }

  bool running = false;
  if (!IsWindowsServiceRunning(serviceName, running, error)) {
    return false;
  }
  if (running) {
    Logger::Instance().Info(serviceNameUtf8 + " is already running.");
    return true;
  }

  WarnOnPortsInUse();

  const std::filesystem::path serviceLogPath = ServiceStdoutLogPath();
  std::error_code ec;
  std::filesystem::create_directories(serviceLogPath.parent_path(), ec);
  if (ec) {
    error = "Failed creating service log directory: " + ec.message();
    return false;
  }
  {
    std::ofstream clearLog(serviceLogPath, std::ios::trunc);
  }

  if (!StartWindowsService(serviceName, error)) {
    return false;
  }
  Logger::Instance().Info("Started " + serviceNameUtf8 + "; waiting " + std::to_string(config_.overrides.serviceStartupDelaySeconds) + " s for startup.");
  std::this_thread::sleep_for(std::chrono::seconds(config_.overrides.serviceStartupDelaySeconds));
  return true;
}

// ---------------------------------------------------------------------------------------------
// Tray controller
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::EnsureTrayTaskRegistered(std::string& error) {
  const std::filesystem::path trayLauncher = std::filesystem::path(installDirectory_) / product::kTrayLauncherRelative;
  const std::filesystem::path trayScript = std::filesystem::path(installDirectory_) / product::kTrayScriptRelative;
  std::error_code ec;
  if (!std::filesystem::exists(trayLauncher, ec) || !std::filesystem::exists(trayScript, ec)) {
    error = "Tray launcher files are missing from install directory (" + WideToUtf8(product::kTrayLauncherRelative)
        + ", " + WideToUtf8(product::kTrayScriptRelative) + ").";
    return false;
  }

  const std::filesystem::path imagesDir = std::filesystem::path(installDirectory_) / L"images";
  if (!std::filesystem::exists(imagesDir / L"favicon.ico", ec)
      || !std::filesystem::exists(imagesDir / L"favicon-32x32.png", ec)
      || !std::filesystem::exists(imagesDir / L"favicon-16x16.png", ec)) {
    error = "Tray icon files are missing (expected images\\favicon.ico, images\\favicon-32x32.png and images\\favicon-16x16.png).";
    return false;
  }

  const std::wstring trayExecutable = L"cmd.exe";
  const std::wstring trayArgs = L"/c " + QuotePath(trayLauncher.wstring());
  const std::wstring trayTaskName = TrayTaskName();

  std::string taskError;
  const bool taskConfigured = startupManager_.UpdateTask(trayTaskName, trayExecutable, trayArgs, taskError);
  if (!taskConfigured) {
    Logger::Instance().Warn("Tray startup task registration failed: " + taskError);
  }

  bool regConfigured = false;
  if (taskConfigured) {
    std::string regCleanupError;
    if (!startupManager_.DeleteRegistryRunFallback(trayTaskName, regCleanupError)) {
      Logger::Instance().Debug("Tray registry startup fallback not removed: " + regCleanupError);
    }
  } else {
    std::string regError;
    regConfigured = startupManager_.CreateRegistryRunFallback(trayTaskName, trayExecutable, trayArgs, regError);
    if (!regConfigured) {
      Logger::Instance().Warn("Tray registry startup fallback failed: " + regError);
    }
  }

  if (!taskConfigured && !regConfigured) {
    error = "Failed to register tray auto-start (task and registry fallback both failed).";
    return false;
  }

  trayTaskViaScheduler_ = taskConfigured;

  if (isFirstInstall_ && !trayTaskCreatedThisRun_) {
    trayTaskCreatedThisRun_ = true;
    PushRollback([this, trayTaskName]() {
      std::string ignored;
      (void)startupManager_.DeleteTask(trayTaskName, ignored);
      (void)startupManager_.DeleteRegistryRunFallback(trayTaskName, ignored);
    });
  }

  Logger::Instance().Info("Tray auto-start registered as " + WideToUtf8(trayTaskName)
      + (taskConfigured ? " (scheduled task)." : " (registry Run value)."));
  return true;
}

bool SetupOrchestrator::EnsureTrayControllerRunning(std::string& error) {
  const std::filesystem::path trayLauncher = std::filesystem::path(installDirectory_) / product::kTrayLauncherRelative;
  const std::filesystem::path trayScript = std::filesystem::path(installDirectory_) / product::kTrayScriptRelative;
  const std::wstring trayTaskName = TrayTaskName();

  auto waitForTrayProcess = [&](int retries, int sleepMs) -> bool {
    bool processRunning = false;
    for (int i = 0; i < retries; ++i) {
      std::this_thread::sleep_for(std::chrono::milliseconds(sleepMs));
      if (!IsTrayControllerRunning(processRunning, error)) {
        return false;
      }
      if (processRunning) {
        return true;
      }
    }
    return false;
  };

  bool running = false;
  if (!IsTrayControllerRunning(running, error)) {
    return false;
  }

  if (!running) {
    if (trayTaskViaScheduler_) {
      Logger::Instance().Info("Starting tray controller through scheduled task.");
      ProcessResult taskRunResult{};
      std::string taskRunError;
      if (!processController_.runHidden(L"schtasks.exe", L"/Run /TN " + QuotePath(trayTaskName), 30000, taskRunResult, taskRunError) || taskRunResult.exitCode != 0) {
        Logger::Instance().Warn("Tray scheduled task run failed: " + taskRunError);
      } else if (waitForTrayProcess(30, 500)) {
        running = true;
      }
    }

    if (!running) {
      Logger::Instance().Info("Starting tray controller with direct PowerShell.");
      ProcessResult result{};
      std::string runError;
      const std::wstring directArgs = L"-NoProfile -ExecutionPolicy Bypass -STA -WindowStyle Hidden -File " + QuotePath(trayScript.wstring());
      if (!processController_.runServiceMode(L"powershell.exe", directArgs, result, runError)) {
        Logger::Instance().Warn("Direct tray launch failed: " + runError);
      } else if (waitForTrayProcess(30, 500)) {
        running = true;
      }
    }

    if (!running) {
      Logger::Instance().Warn("Tray controller not detected after primary launch. Retrying with batch launcher.");
      ProcessResult fallbackResult{};
      std::string runError;
      const std::wstring fallbackArgs = L"/c start \"\" " + QuotePath(trayLauncher.wstring());
      if (!processController_.runServiceMode(L"cmd.exe", fallbackArgs, fallbackResult, runError)) {
        error = "Failed fallback tray launch: " + runError;
        return false;
      }

      running = waitForTrayProcess(30, 500);

      if (!running) {
        error = "Tray controller process did not stay running.";
        return false;
      }
    }
  }

  Logger::Instance().Info("Tray controller is running.");
  return true;
}

bool SetupOrchestrator::IsTrayControllerRunning(bool& running, std::string& error) const {
  running = false;
  const std::wstring psCommand =
      L"$self=$PID; "
      L"$found=Get-CimInstance Win32_Process -Filter 'Name=''powershell.exe''' -ErrorAction SilentlyContinue | "
      L"Where-Object { "
      L"  $_.ProcessId -ne $self -and "
      L"  $_.CommandLine -and "
      // \x22 is the double quote: a literal " inside the -Command "..." body would be eaten by argument parsing.
      L"  $_.CommandLine -match '(?i)(?:^|\\s)-File\\s+\\x22?.*tray-kiosk-service\\.ps1(?:\\x22|\\s|$)' "
      L"}; "
      L"if ($found) { exit 0 } else { exit 1 }";

  ProcessResult result{};
  std::string runError;
  if (!processController_.runHidden(L"powershell.exe", PowerShellCommandArguments(psCommand), 15000, result, runError)) {
    error = "Failed to query tray controller process: " + runError;
    return false;
  }

  running = (result.exitCode == 0);
  return true;
}

// ---------------------------------------------------------------------------------------------
// Logs and health
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::EmitServiceLogPreview(std::string& error) const {
  error.clear();

  const std::filesystem::path serviceLogPath = ServiceStdoutLogPath();
  for (int i = 0; i < 20; ++i) {
    std::error_code ec;
    if (std::filesystem::exists(serviceLogPath, ec)) {
      const auto size = std::filesystem::file_size(serviceLogPath, ec);
      if (!ec && size > 0) {
        break;
      }
    }
    std::this_thread::sleep_for(std::chrono::milliseconds(250));
  }

  std::error_code ec;
  if (!std::filesystem::exists(serviceLogPath, ec)) {
    Logger::Instance().Warn("Service stdout log not found for preview: " + WideToUtf8(serviceLogPath.wstring()));
  } else {
    PreviewFirstLines(serviceLogPath, "[service] ");
  }

  const std::filesystem::path logDir = KioskLogDirectory();
  std::filesystem::path newest;
  std::filesystem::file_time_type newestTime{};
  if (std::filesystem::exists(logDir, ec) && std::filesystem::is_directory(logDir, ec)) {
    for (const auto& entry : std::filesystem::directory_iterator(logDir, ec)) {
      if (ec) {
        break;
      }
      if (!entry.is_regular_file(ec)) {
        continue;
      }
      const std::wstring fileName = entry.path().filename().wstring();
      if (fileName.rfind(L"kiosk-service-", 0) != 0 || _wcsicmp(entry.path().extension().wstring().c_str(), L".log") != 0) {
        continue;
      }
      const auto written = entry.last_write_time(ec);
      if (ec) {
        continue;
      }
      if (newest.empty() || written > newestTime) {
        newest = entry.path();
        newestTime = written;
      }
    }
  }

  if (!newest.empty()) {
    PreviewFirstLines(newest, "[kiosk-service] ");
  }

  return true;
}

bool SetupOrchestrator::RunHealthChecks(std::string& error) {
  if (!config_.autoStart) {
    Logger::Instance().Info("auto_start=false: health check skipped.");
    return true;
  }

  if (config_.HasCloudflared() && !EnsureCloudflaredServiceRunning(error)) {
    return false;
  }

  if (config_.IsEnabled(ComponentId::Relay)
      && (config_.mosquitto.installViaChoco || config_.mosquitto.configureListener)
      && !EnsureMosquittoServiceRunning(error)) {
    return false;
  }

  std::string processError;
  if (!IsServiceNodeProcessRunning(processError)) {
    error = "Kiosk service process not detected.";
    if (!processError.empty()) {
      error += " " + processError;
    }
    return false;
  }

  for (const auto& component : Components()) {
    if (!config_.IsEnabled(component.id)) {
      continue;
    }

    HealthResult result;
    if (!ProbeComponentUntilHealthy(component, result, error)) {
      return false;
    }

    if (result.state == HealthState::Healthy) {
      Logger::Instance().Info(component.displayName + " is healthy.");
    } else if (component.id == ComponentId::Database) {
      Logger::Instance().Warn(component.displayName + ": the gym's server is not answering yet (" + result.detail
          + "). The kiosks can use this PC meanwhile; if the PC has not been activated, run "
          + WideToUtf8(product::kHubActivateLauncherName) + " in " + WideToUtf8(installDirectory_) + ".");
    } else if (component.id == ComponentId::Relay) {
      // The broker is on this PC and this installer provisioned its credentials; a gateway that cannot
      // connect almost always means MQTT_USERNAME/MQTT_PASSWORD in .env and the broker password file disagree.
      Logger::Instance().Warn(component.displayName + " is up but " + result.detail
          + ". Check that MQTT_USERNAME/MQTT_PASSWORD in .env match the broker's password file and that MQTT_HOST/MQTT_URL point at it; "
            "the turnstile cannot be opened until mqtt_connected is true.");
    } else {
      Logger::Instance().Warn(component.displayName + " is up but " + result.detail + ".");
    }
  }

  return true;
}

bool SetupOrchestrator::ProbeComponentUntilHealthy(const ComponentDescriptor& component, HealthResult& result, std::string& error) {
  const HealthProbe probe = BuildHealthProbe(component, config_.env);

  std::vector<std::pair<std::wstring, std::wstring>> headers;
  if (!probe.authorizationHeader.empty()) {
    headers.emplace_back(L"Authorization", Utf8ToWide(probe.authorizationHeader));
  }

  const int timeoutSeconds = config_.overrides.healthCheckTimeoutSeconds;
  Logger::Instance().Info("Probing " + component.displayName + " at " + probe.url + " (up to " + std::to_string(timeoutSeconds) + " s).");

  const auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(timeoutSeconds);
  std::string lastDetail = "no response yet";
  bool sawDegraded = false;

  for (;;) {
    HttpResponse response;
    std::string probeError;
    if (!httpProbe_.Get(Utf8ToWide(probe.url), headers, 2000, response, probeError)) {
      result = HealthResult{};
      lastDetail = probeError;
    } else {
      result = EvaluateHealth(component, response.status, response.body);
      if (result.state == HealthState::Healthy) {
        return true;
      }
      if (result.state == HealthState::Degraded) {
        // A scanner that is not plugged in stays Degraded, so the fingerprint engine is reported as-is.
        // The relay's first MQTT connect can still be in flight right after service start; keep polling
        // so a transient is not reported as a credential problem.
        if (component.id != ComponentId::Relay) {
          return true;
        }
        sawDegraded = true;
      }
      lastDetail = result.detail;
    }

    if (std::chrono::steady_clock::now() >= deadline) {
      break;
    }
    std::this_thread::sleep_for(std::chrono::milliseconds(1000));
  }

  if (sawDegraded && result.state == HealthState::Degraded) {
    return true;   // RunHealthChecks logs the Degraded detail as a warning
  }

  const std::filesystem::path kioskLog = KioskLogDirectory() / (L"kiosk-service-" + Utf8ToWide(LocalDateNow()) + L".log");
  error = component.displayName + " health check failed after " + std::to_string(timeoutSeconds) + "s: " + lastDetail
      + " (see " + WideToUtf8(ServiceStdoutLogPath().wstring()) + " and " + WideToUtf8(kioskLog.wstring());
  if (isFirstInstall_) {
    // The rollback that follows removes the install folder together with those logs.
    const std::string preserved = PreserveServiceLogsForDiagnosis();
    if (!preserved.empty()) {
      error += "; copies kept in " + preserved;
    }
  }
  error += ").";
  return false;
}

// ---------------------------------------------------------------------------------------------
// Windows service primitives
// ---------------------------------------------------------------------------------------------

bool SetupOrchestrator::IsWindowsServiceRegistered(const std::wstring& serviceName, bool& registered, std::string& error) const {
  registered = false;

  ProcessResult result{};
  std::string runError;
  if (!processController_.runHidden(L"sc.exe", L"query " + QuotePath(serviceName), 15000, result, runError)) {
    error = "Failed to query Windows service '" + WideToUtf8(serviceName) + "': " + runError;
    return false;
  }

  registered = (result.exitCode == 0);
  return true;
}

bool SetupOrchestrator::IsWindowsServiceRunning(const std::wstring& serviceName, bool& running, std::string& error) const {
  running = false;

  const std::wstring escapedService = EscapeForSingleQuotedPowerShell(serviceName);
  const std::wstring psCommand =
      L"$svc=Get-Service -Name '" + escapedService + L"' -ErrorAction SilentlyContinue; "
      L"if($svc -and $svc.Status -eq 'Running'){ exit 0 } else { exit 1 }";

  ProcessResult result{};
  std::string runError;
  if (!processController_.runHidden(L"powershell.exe", PowerShellCommandArguments(psCommand), 15000, result, runError)) {
    error = "Failed to query Windows service status for '" + WideToUtf8(serviceName) + "': " + runError;
    return false;
  }

  running = (result.exitCode == 0);
  return true;
}

bool SetupOrchestrator::QueryWindowsServicePath(const std::wstring& serviceName, std::wstring& pathName, std::string& error) const {
  pathName.clear();

  const std::wstring escapedService = EscapeForSingleQuotedPowerShell(serviceName);
  const std::wstring psCommand =
      L"$name='" + escapedService + L"'; "
      L"[Console]::OutputEncoding=[System.Text.UTF8Encoding]::new($false); "
      L"$svc=Get-CimInstance Win32_Service -ErrorAction Stop | Where-Object { $_.Name -eq $name } | Select-Object -First 1; "
      L"if($svc){ Write-Output $svc.PathName; exit 0 } else { exit 1 }";

  ProcessResult result{};
  std::string runError;
  if (!processController_.runHidden(L"powershell.exe", PowerShellCommandArguments(psCommand), 30000, result, runError)) {
    error = "Failed to query Windows service path for '" + WideToUtf8(serviceName) + "': " + runError;
    return false;
  }

  if (result.exitCode != 0) {
    error = "Windows service path not found for '" + WideToUtf8(serviceName) + "'.";
    return false;
  }

  pathName = Utf8ToWide(TrimTrailingNewlines(result.stdoutText));
  return !pathName.empty();
}

bool SetupOrchestrator::StartWindowsService(const std::wstring& serviceName, std::string& error) const {
  const std::wstring escapedService = EscapeForSingleQuotedPowerShell(serviceName);
  const std::wstring psCommand =
      L"$name='" + escapedService + L"'; "
      L"$svc=Get-Service -Name $name -ErrorAction Stop; "
      L"if($svc.Status -ne 'Running'){ Start-Service -Name $name -ErrorAction Stop }";

  ProcessResult result{};
  std::string runError;
  if (!processController_.runWithAutoHeal(L"powershell.exe", PowerShellCommandArguments(psCommand), 60000, result, runError) || result.exitCode != 0) {
    error = "Failed to start Windows service '" + WideToUtf8(serviceName) + "': " + runError;
    return false;
  }

  return true;
}

bool SetupOrchestrator::StopWindowsService(const std::wstring& serviceName, std::string& error) const {
  bool registered = false;
  if (!IsWindowsServiceRegistered(serviceName, registered, error)) {
    return false;
  }
  if (!registered) {
    return true;
  }

  bool running = false;
  if (!IsWindowsServiceRunning(serviceName, running, error)) {
    return false;
  }
  if (!running) {
    return true;
  }

  const std::wstring escapedService = EscapeForSingleQuotedPowerShell(serviceName);
  const std::wstring psCommand =
      L"$name='" + escapedService + L"'; "
      L"Stop-Service -Name $name -Force -ErrorAction Stop; "
      L"for($i=0; $i -lt 30; $i++){ "
      L"  $svc=Get-Service -Name $name -ErrorAction SilentlyContinue; "
      L"  if(!$svc -or $svc.Status -eq 'Stopped'){ exit 0 } "
      L"  Start-Sleep -Milliseconds 500 "
      L"}; "
      L"exit 1";

  ProcessResult result{};
  std::string runError;
  if (!processController_.runWithAutoHeal(L"powershell.exe", PowerShellCommandArguments(psCommand), 60000, result, runError) || result.exitCode != 0) {
    error = "Failed to stop Windows service '" + WideToUtf8(serviceName) + "': " + runError;
    return false;
  }

  return true;
}

bool SetupOrchestrator::DeleteWindowsService(const std::wstring& serviceName, std::string& error) const {
  bool registered = false;
  if (!IsWindowsServiceRegistered(serviceName, registered, error)) {
    return false;
  }
  if (!registered) {
    return true;
  }

  if (!StopWindowsService(serviceName, error)) {
    return false;
  }

  ProcessResult result{};
  std::string runError;
  if (!processController_.runWithAutoHeal(L"sc.exe", L"delete " + QuotePath(serviceName), 60000, result, runError) || result.exitCode != 0) {
    error = "Failed to delete Windows service '" + WideToUtf8(serviceName) + "': " + runError;
    return false;
  }

  for (int i = 0; i < 30; ++i) {
    if (!IsWindowsServiceRegistered(serviceName, registered, error)) {
      return false;
    }
    if (!registered) {
      return true;
    }
    std::this_thread::sleep_for(std::chrono::milliseconds(500));
  }

  error = "Windows service '" + WideToUtf8(serviceName) + "' is still registered after delete.";
  return false;
}

bool SetupOrchestrator::IsServiceNodeProcessRunning(std::string& outError) const {
  outError.clear();
  if (installDirectory_.empty()) {
    outError = "installDirectory is empty.";
    return false;
  }

  const std::wstring targetScript = (std::filesystem::path(installDirectory_) / product::kServiceEntryScript).wstring();
  const std::wstring escapedTarget = EscapeForSingleQuotedPowerShell(targetScript);
  const std::wstring psCommand =
      L"$target='" + escapedTarget + L"'; "
      L"$found=Get-CimInstance Win32_Process -Filter 'Name=''node.exe''' | "
      L"Where-Object { $_.CommandLine -and $_.CommandLine -like ('*'+$target+'*') }; "
      L"if ($found) { exit 0 } else { exit 1 }";

  ProcessResult result{};
  if (!processController_.runHidden(L"powershell.exe", PowerShellCommandArguments(psCommand), 15000, result, outError)) {
    return false;
  }

  return result.exitCode == 0;
}

// ---------------------------------------------------------------------------------------------
// Offline database (components.database): this PC as the gym's offline hub
// ---------------------------------------------------------------------------------------------
//
// MySQL, PHP and Caddy come from Chocolatey; the app from offline-app.zip beside the installer,
// checked against the hash signed into config.pkg. The app's .env is merged, never replaced: the
// hub identity `php artisan offline:activate` wrote there, APP_KEY and anything an operator added
// survive a reinstall. The app folder and the database are never removed by this installer.

bool SetupOrchestrator::StepSetUpOfflineDatabase(std::string& error) {
  if (!config_.IsEnabled(ComponentId::Database)) {
    // A PC that ran the hub before and has it switched off now keeps the app and data; only the
    // web service stops serving tablets.
    bool registered = false;
    std::string probeError;
    if (IsWindowsServiceRegistered(HubWebServiceName(), registered, probeError) && registered) {
      Logger::Instance().Info("Offline database is off in this package; stopping " + WideToUtf8(HubWebServiceName()) + ".");
      std::string stopError;
      if (!StopWindowsService(HubWebServiceName(), stopError)) {
        Logger::Instance().Warn(stopError);
      }
      ProcessResult configResult{};
      (void)processController_.runHidden(L"sc.exe", L"config " + QuotePath(HubWebServiceName()) + L" start= demand", 30000, configResult, probeError);
    }
    config_.env.erase("DATABASE_SYNC_APP_DIR");
    config_.env.erase("DATABASE_SYNC_PHP_PATH");
    return true;
  }

  if (!ResolveHubTools(error)) {
    return false;
  }
  if (!ConfigureHubMysql(error)) {
    return false;
  }
  if (!ConfigureHubPhp(error)) {
    return false;
  }
  if (!EnsureHubAppFiles(error)) {
    return false;
  }
  if (!WriteHubAppEnv(error)) {
    return false;
  }
  if (!MigrateHubDatabase(error)) {
    return false;
  }
  if (!EnsureHubWebService(error)) {
    return false;
  }

  WriteHubActivateScripts();
  ActivateHubIfConfigured();

  // The kiosk service's database sync runs `php artisan offline:sync` in this app.
  config_.env["DATABASE_SYNC_APP_DIR"] = WideToUtf8(config_.hub.appDir);
  config_.env["DATABASE_SYNC_PHP_PATH"] = WideToUtf8(phpExecutable_);
  return true;
}

bool SetupOrchestrator::EnsureHubTooling(std::string& error) {
  if (!config_.hub.installViaChoco) {
    Logger::Instance().Info("components.database.install_via_choco=false: MySQL, PHP and Caddy must already be installed.");
    return true;
  }
  for (const char* package : {product::kChocoPackageMysql, product::kChocoPackagePhp, product::kChocoPackageCaddy}) {
    if (!EnsureChocoPackageInstalled(package, error)) {
      return false;
    }
  }
  return true;
}

bool SetupOrchestrator::ResolveHubTools(std::string& error) {
  if (!ResolvePhp(error)) {
    return false;
  }
  std::wstring mysqlServicePath;
  if (!ResolveMysql(mysqlServicePath, error)) {
    return false;
  }
  if (!ResolveCaddy(error)) {
    return false;
  }
  Logger::Instance().Info("Offline database tools: PHP " + WideToUtf8(phpExecutable_) + "; MySQL " + WideToUtf8(mysqlExecutable_)
      + "; Caddy " + WideToUtf8(caddyExecutable_) + ".");

  // A service running as SYSTEM executes these; a folder a standard user can write to would let them
  // swap php.exe for anything. Chocolatey's tools folder inherits C:\'s "Users may create" rights.
  for (const std::wstring& folder : {phpDirectory_, std::filesystem::path(mysqlExecutable_).parent_path().parent_path().wstring()}) {
    std::string ownerError;
    if (!fileManager_.SetOwnerToAdministrators(folder, ownerError)) {
      Logger::Instance().Warn("Could not make Administrators the owner of " + WideToUtf8(folder) + ": " + ownerError);
    }
    std::string aclError;
    if (!fileManager_.SetReadableByUsersACL(folder, aclError)) {
      Logger::Instance().Warn("Could not restrict " + WideToUtf8(folder) + " to administrators: " + aclError);
    }
  }
  return true;
}

bool SetupOrchestrator::ResolvePhp(std::string& error) {
  std::vector<std::filesystem::path> roots;
  wchar_t* toolsValue = nullptr;
  std::size_t toolsLength = 0;
  if (_wdupenv_s(&toolsValue, &toolsLength, L"ChocolateyToolsLocation") == 0 && toolsValue != nullptr) {
    if (toolsLength > 1) {
      roots.emplace_back(toolsValue);
    }
    std::free(toolsValue);
  }
  // Chocolatey sets ChocolateyToolsLocation machine-wide; a process started before it existed only
  // sees the registry copy.
  {
    HKEY key = nullptr;
    if (RegOpenKeyExW(HKEY_LOCAL_MACHINE, L"SYSTEM\\CurrentControlSet\\Control\\Session Manager\\Environment", 0, KEY_READ, &key) == ERROR_SUCCESS) {
      wchar_t buffer[MAX_PATH]{};
      DWORD size = sizeof(buffer);
      DWORD type = 0;
      if (RegQueryValueExW(key, L"ChocolateyToolsLocation", nullptr, &type, reinterpret_cast<LPBYTE>(buffer), &size) == ERROR_SUCCESS
          && (type == REG_SZ || type == REG_EXPAND_SZ) && buffer[0] != L'\0') {
        roots.emplace_back(buffer);
      }
      RegCloseKey(key);
    }
  }
  roots.emplace_back(L"C:\\tools");

  std::filesystem::path best;
  std::error_code ec;
  for (const auto& root : roots) {
    if (!std::filesystem::is_directory(root, ec)) {
      continue;
    }
    for (const auto& entry : std::filesystem::directory_iterator(root, ec)) {
      if (ec) {
        break;
      }
      const std::wstring name = ToLowerWide(entry.path().filename().wstring());
      if (!entry.is_directory(ec) || name.rfind(L"php", 0) != 0) {
        continue;
      }
      if (!std::filesystem::exists(entry.path() / L"php.exe", ec) || !std::filesystem::exists(entry.path() / L"php-cgi.exe", ec)) {
        continue;
      }
      // php84 < php85: the newest Chocolatey install wins.
      if (best.empty() || ToLowerWide(best.filename().wstring()) < name) {
        best = entry.path();
      }
    }
    if (!best.empty()) {
      break;
    }
  }

  if (best.empty()) {
    std::wstring viaPath;
    std::string whereError;
    if (ResolveWithWhere(processController_, L"php-cgi.exe", viaPath, whereError)) {
      best = std::filesystem::path(viaPath).parent_path();
    }
  }
  if (best.empty() || !std::filesystem::exists(best / L"php.exe", ec) || !std::filesystem::exists(best / L"php-cgi.exe", ec)) {
    error = "PHP was not found (looked for php.exe and php-cgi.exe under C:\\tools\\php*). Install it with Chocolatey (choco install php) "
            "or set components.database.install_via_choco to true.";
    return false;
  }

  phpDirectory_ = best.wstring();
  phpExecutable_ = (best / L"php.exe").wstring();
  phpCgiExecutable_ = (best / L"php-cgi.exe").wstring();
  phpIniPath_ = (best / L"php.ini").wstring();
  return true;
}

bool SetupOrchestrator::ResolveMysql(std::wstring& servicePath, std::string& error) {
  bool registered = false;
  if (!IsWindowsServiceRegistered(product::kMysqlServiceName, registered, error)) {
    return false;
  }
  if (!registered) {
    error = "The MySQL Windows service ('" + WideToUtf8(product::kMysqlServiceName) + "') is not installed. Install MySQL with Chocolatey "
            "(choco install mysql) or set components.database.install_via_choco to true.";
    return false;
  }
  if (!QueryWindowsServicePath(product::kMysqlServiceName, servicePath, error)) {
    return false;
  }

  const std::filesystem::path mysqld(hub::ExecutableFromServicePath(servicePath));
  const std::filesystem::path client = mysqld.parent_path() / L"mysql.exe";
  std::error_code ec;
  if (!std::filesystem::exists(client, ec)) {
    error = "mysql.exe was not found next to the MySQL server (" + WideToUtf8(mysqld.wstring()) + ").";
    return false;
  }
  mysqlExecutable_ = client.wstring();
  return true;
}

bool SetupOrchestrator::ResolveCaddy(std::string& error) {
  // The real caddy.exe, never Chocolatey's shim in bin\: stopping a shim leaves Caddy running with the port.
  const std::filesystem::path lib = std::filesystem::path(ChocolateyRoot()) / L"lib" / L"caddy";
  std::error_code ec;
  if (std::filesystem::is_directory(lib, ec)) {
    for (auto it = std::filesystem::recursive_directory_iterator(lib, ec); !ec && it != std::filesystem::recursive_directory_iterator(); it.increment(ec)) {
      if (it->is_regular_file(ec) && ToLowerWide(it->path().filename().wstring()) == L"caddy.exe") {
        caddyExecutable_ = it->path().wstring();
        return true;
      }
    }
  }

  std::wstring viaPath;
  if (ResolveWithWhere(processController_, L"caddy.exe", viaPath, error)
      && ToLowerWide(viaPath).find(ToLowerWide(ChocolateyRoot() + L"\\bin")) == std::wstring::npos) {
    caddyExecutable_ = viaPath;
    return true;
  }
  error = "Caddy was not found. Install it with Chocolatey (choco install caddy) or set components.database.install_via_choco to true.";
  return false;
}

// ----- MySQL -----

bool SetupOrchestrator::ConfigureHubMysql(std::string& error) {
  const HubMysqlOptions& mysql = config_.hub.mysql;

  std::wstring servicePath;
  if (!QueryWindowsServicePath(product::kMysqlServiceName, servicePath, error)) {
    return false;
  }
  std::filesystem::path iniPath(hub::DefaultsFileFromServicePath(servicePath));
  if (iniPath.empty()) {
    // mysqld reads <basedir>\my.ini when the service names no defaults file.
    iniPath = std::filesystem::path(hub::ExecutableFromServicePath(servicePath)).parent_path().parent_path() / L"my.ini";
  }

  std::string ini;
  (void)ReadFileBinary(iniPath, ini);
  const std::string updated = hub::UpsertMysqldOptions(ini, mysql.port);
  bool restart = false;
  if (updated != ini) {
    std::error_code ec;
    const std::filesystem::path backup = iniPath.wstring() + L".before-gym-software";
    if (!ini.empty() && !std::filesystem::exists(backup, ec)) {
      std::filesystem::copy_file(iniPath, backup, ec);
    }
    if (!fileManager_.WriteUTF8File(iniPath.wstring(), updated, false, error)) {
      error = "Failed writing " + WideToUtf8(iniPath.wstring()) + ": " + error;
      return false;
    }
    Logger::Instance().Info("MySQL now listens on 127.0.0.1:" + std::to_string(mysql.port) + " only (" + WideToUtf8(iniPath.wstring()) + ").");
    restart = true;
  }

  ProcessResult configResult{};
  std::string configError;
  if (!processController_.runHidden(L"sc.exe", L"config " + QuotePath(product::kMysqlServiceName) + L" start= auto", 30000, configResult, configError)
      || configResult.exitCode != 0) {
    Logger::Instance().Warn("Could not set the MySQL service to start with Windows: " + configError);
  }

  if (restart) {
    std::string stopError;
    if (!StopWindowsService(product::kMysqlServiceName, stopError)) {
      Logger::Instance().Warn(stopError);
    }
  }
  if (!StartWindowsService(product::kMysqlServiceName, error)) {
    return false;
  }
  if (!WaitForMysql(error)) {
    return false;
  }

  // Root: the password from the package, or blank on a fresh Chocolatey install (then it gets that password).
  ProcessResult probe{};
  std::string probeError;
  const bool rootWithPassword = RunMysql("root", mysql.rootPassword, "SELECT 1;", probe, probeError) && probe.exitCode == 0;
  if (!rootWithPassword) {
    ProcessResult blank{};
    if (!RunMysql("root", "", "SELECT 1;", blank, probeError) || blank.exitCode != 0) {
      error = "MySQL refused root with components.database.mysql.root_password and with no password. Put this PC's MySQL root "
              "password in root_password, or reset it, then run the installer again.";
      return false;
    }
    ProcessResult setRoot{};
    if (!RunMysql("root", "", hub::BuildRootPasswordSql(mysql.rootPassword), setRoot, error) || setRoot.exitCode != 0) {
      error = "Failed setting the MySQL root password: " + (error.empty() ? TrimTrailingNewlines(setRoot.stderrText) : error);
      return false;
    }
    Logger::Instance().Info("MySQL root had no password; it now has components.database.mysql.root_password.");
  }

  ProcessResult provision{};
  if (!RunMysql("root", mysql.rootPassword, hub::BuildProvisionSql(mysql), provision, error) || provision.exitCode != 0) {
    error = "Failed creating the database and login for the app: " + (error.empty() ? TrimTrailingNewlines(provision.stderrText) : error);
    return false;
  }

  ProcessResult asApp{};
  if (!RunMysql(mysql.username, mysql.password, "USE `" + mysql.database + "`; SELECT 1;", asApp, error) || asApp.exitCode != 0) {
    error = "The app's MySQL login does not work: " + (error.empty() ? TrimTrailingNewlines(asApp.stderrText) : error);
    return false;
  }
  Logger::Instance().Info("MySQL database '" + mysql.database + "' and login '" + mysql.username + "' are ready.");
  return true;
}

bool SetupOrchestrator::WaitForMysql(std::string& error) const {
  // Access denied (1045) still means the server is up; only "cannot connect" (2002/2003) is waited out.
  const auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(std::max(60, config_.overrides.healthCheckTimeoutSeconds));
  std::string last;
  for (;;) {
    ProcessResult result{};
    std::string runError;
    if (RunMysql("root", config_.hub.mysql.rootPassword, "SELECT 1;", result, runError)) {
      const std::string output = result.stderrText + result.stdoutText;
      if (result.exitCode == 0 || output.find("ERROR 1045") != std::string::npos) {
        return true;
      }
      last = TrimTrailingNewlines(output);
    } else {
      last = runError;
    }
    if (std::chrono::steady_clock::now() >= deadline) {
      error = "MySQL did not start accepting connections on 127.0.0.1:" + std::to_string(config_.hub.mysql.port) + ": " + last;
      return false;
    }
    std::this_thread::sleep_for(std::chrono::seconds(2));
  }
}

bool SetupOrchestrator::RunMysql(const std::string& user, const std::string& password, const std::string& sql,
                                 ProcessResult& result, std::string& error) const {
  // Credentials and SQL (which carries the app's password) go through files only Administrators and
  // SYSTEM can read, never through a command line another process could list.
  const std::filesystem::path dir = ProgramDataPath(L"hub-mysql");
  if (!fileManager_.CreateDirectoryRecursive(dir.wstring(), error)) {
    return false;
  }
  std::string aclError;
  (void)fileManager_.SetSecureACL(dir.wstring(), aclError);

  const std::filesystem::path options = dir / L"client.cnf";
  const std::filesystem::path script = dir / L"script.sql";
  const auto cleanup = [&]() {
    std::error_code ec;
    std::filesystem::remove(options, ec);
    std::filesystem::remove(script, ec);
  };

  if (!fileManager_.WriteUTF8File(options.wstring(), hub::BuildMysqlClientOptions(user, password, config_.hub.mysql.port), false, error)
      || !fileManager_.WriteUTF8File(script.wstring(), sql, false, error)) {
    cleanup();
    return false;
  }

  std::wstring scriptForward = script.wstring();
  std::replace(scriptForward.begin(), scriptForward.end(), L'\\', L'/');
  const std::wstring arguments = L"--defaults-extra-file=" + QuotePath(options.wstring())
      + L" --batch --connect-timeout=5 -e " + QuotePath(L"source " + scriptForward);
  const bool ran = processController_.runHidden(mysqlExecutable_, arguments, 120000, result, error);
  cleanup();
  return ran;
}

// ----- PHP -----

bool SetupOrchestrator::ConfigureHubPhp(std::string& error) {
  const std::filesystem::path phpDir(phpDirectory_);
  std::error_code ec;

  std::string ini;
  if (!ReadFileBinary(phpIniPath_, ini)) {
    // Chocolatey's PHP ships php.ini-production; start from it.
    (void)ReadFileBinary(phpDir / L"php.ini-production", ini);
  }

  std::vector<std::string> extensions;
  for (const auto& name : hub::WantedPhpExtensions()) {
    if (std::filesystem::exists(phpDir / L"ext" / (L"php_" + Utf8ToWide(name) + L".dll"), ec)) {
      extensions.push_back(name);
    }
  }
  const bool opcache = std::filesystem::exists(phpDir / L"ext" / L"php_opcache.dll", ec);
  const std::string block = hub::BuildPhpIniBlock(WideToUtf8((phpDir / L"ext").wstring()), extensions, opcache);
  const std::string updated = hub::UpsertPhpIniBlock(ini, block, hub::WantedPhpExtensions());
  if (updated != ini) {
    if (!fileManager_.WriteUTF8File(phpIniPath_, updated, false, error)) {
      error = "Failed writing " + WideToUtf8(phpIniPath_) + ": " + error;
      return false;
    }
    Logger::Instance().Info("Configured " + WideToUtf8(phpIniPath_) + " (" + std::to_string(extensions.size()) + " extensions).");
  }

  ProcessResult modules{};
  if (!processController_.runHidden(phpExecutable_, L"-c " + QuotePath(phpIniPath_) + L" -m", 60000, modules, error) || modules.exitCode != 0) {
    error = "PHP does not start: " + (error.empty() ? TrimTrailingNewlines(modules.stderrText + modules.stdoutText) : error);
    return false;
  }
  const std::string loaded = ToLowerAscii(modules.stdoutText);
  for (const char* required : {"pdo_mysql", "openssl", "mbstring", "fileinfo", "curl"}) {
    if (loaded.find(std::string("\n") + required) == std::string::npos && loaded.rfind(required, 0) != 0) {
      error = std::string("PHP is missing the ") + required + " extension (" + WideToUtf8(phpDirectory_) + "\\ext).";
      return false;
    }
  }
  return true;
}

// ----- The app -----

bool SetupOrchestrator::EnsureHubAppFiles(std::string& error) {
  const std::filesystem::path appDir(config_.hub.appDir);
  const std::filesystem::path marker = appDir / product::kHubAppArchiveMarkerName;
  const std::string expected = config_.hub.appArchiveSha256;
  std::error_code ec;

  std::string installed;
  (void)ReadFileBinary(marker, installed);
  installed = TrimTrailingNewlines(installed);
  const bool appPresent = std::filesystem::exists(appDir / L"artisan", ec);
  if (appPresent && !expected.empty() && installed == expected) {
    Logger::Instance().Info("The app in " + WideToUtf8(appDir.wstring()) + " is already this version.");
    return true;
  }

  const std::filesystem::path archive = std::filesystem::path(packageDirectory_) / product::kHubAppArchiveName;
  if (packageDirectory_.empty() || !std::filesystem::is_regular_file(archive, ec)) {
    if (appPresent) {
      Logger::Instance().Warn(WideToUtf8(product::kHubAppArchiveName) + " is not beside the installer; keeping the app already in "
          + WideToUtf8(appDir.wstring()) + ".");
      return true;
    }
    error = "The offline database needs " + WideToUtf8(product::kHubAppArchiveName) + " in the same folder as the installer.";
    return false;
  }
  if (expected.empty()) {
    error = "This package does not say which app archive it was built with; generate the bundle again.";
    return false;
  }

  Logger::Instance().Info("Checking " + WideToUtf8(archive.wstring()) + "...");
  std::string actual;
  if (!crypto::Sha256FileHex(archive.wstring(), actual, error)) {
    return false;
  }
  if (actual != expected) {
    error = WideToUtf8(product::kHubAppArchiveName) + " is not the one this package was built with (sha256 " + actual
        + ", expected " + expected + "). Copy the whole bundle folder again.";
    return false;
  }

  // Unpacked next to the app folder, so the swap is a rename on one volume.
  const std::filesystem::path staging = appDir.wstring() + L".new";
  std::filesystem::remove_all(staging, ec);
  if (!fileManager_.CreateDirectoryRecursive(staging.wstring(), error)) {
    return false;
  }
  wchar_t systemDir[MAX_PATH]{};
  const UINT systemLength = GetSystemDirectoryW(systemDir, MAX_PATH);
  const std::wstring tar = (systemLength > 0 && systemLength < MAX_PATH) ? std::wstring(systemDir) + L"\\tar.exe" : L"tar.exe";
  Logger::Instance().Info("Unpacking the app (this can take a few minutes)...");
  ProcessResult unpack{};
  if (!processController_.runHidden(tar, L"-xf " + QuotePath(archive.wstring()) + L" -C " + QuotePath(staging.wstring()), 30 * 60 * 1000, unpack, error)
      || unpack.exitCode != 0) {
    error = "Unpacking " + WideToUtf8(product::kHubAppArchiveName) + " failed: "
        + (error.empty() ? TrimTrailingNewlines(unpack.stderrText) : error);
    std::filesystem::remove_all(staging, ec);
    return false;
  }
  if (!std::filesystem::exists(staging / L"artisan", ec) || !std::filesystem::exists(staging / L"vendor" / L"autoload.php", ec)) {
    std::filesystem::remove_all(staging, ec);
    error = WideToUtf8(product::kHubAppArchiveName) + " does not hold the app (artisan and vendor\\autoload.php at its top). Build it with Build-OfflineApp.ps1.";
    return false;
  }

  if (!SwapInHubApp(staging, error)) {
    return false;
  }

  for (const wchar_t* relative : {L"storage\\app\\public", L"storage\\framework\\cache\\data", L"storage\\framework\\sessions",
                                  L"storage\\framework\\views", L"storage\\logs", L"bootstrap\\cache"}) {
    std::filesystem::create_directories(appDir / relative, ec);
  }

  std::string ownerError;
  if (!fileManager_.SetOwnerToAdministrators(appDir.wstring(), ownerError)) {
    Logger::Instance().Warn("Could not make Administrators the owner of " + WideToUtf8(appDir.wstring()) + ": " + ownerError);
  }
  if (!fileManager_.SetReadableByUsersACL(appDir.wstring(), error)) {
    error = "Failed restricting " + WideToUtf8(appDir.wstring()) + " to administrators: " + error;
    return false;
  }
  if (!fileManager_.WriteUTF8File(marker.wstring(), expected + "\n", false, error)) {
    return false;
  }
  Logger::Instance().Info("The app is in " + WideToUtf8(appDir.wstring()) + ".");
  return true;
}

bool SetupOrchestrator::StopHubServicesForAppSwap(std::string& error) {
  // The web service's PHP and the kiosk service's database sync both run from the app folder.
  for (const std::wstring& name : {HubWebServiceName(), ServiceNameWide()}) {
    std::string stopError;
    if (!StopWindowsService(name, stopError)) {
      error = stopError;
      return false;
    }
  }
  std::string killError;
  if (!StopServiceNodeProcesses(killError)) {
    Logger::Instance().Warn("Could not stop a leftover kiosk service process: " + killError);
  }
  const std::wstring app = EscapeForSingleQuotedPowerShell(config_.hub.appDir);
  const std::wstring psCommand =
      L"$app='" + app + L"'; "
      L"Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | "
      L"Where-Object { $_.Name -in @('php.exe','php-cgi.exe') -and $_.CommandLine -and $_.CommandLine -like ('*'+$app+'*') } | "
      L"ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }; exit 0";
  ProcessResult result{};
  std::string runError;
  (void)processController_.runHidden(L"powershell.exe", PowerShellCommandArguments(psCommand), 20000, result, runError);
  return true;
}

bool SetupOrchestrator::SwapInHubApp(const std::filesystem::path& staging, std::string& error) {
  const std::filesystem::path appDir(config_.hub.appDir);
  std::error_code ec;

  if (!std::filesystem::exists(appDir, ec)) {
    std::filesystem::create_directories(appDir.parent_path(), ec);
    std::filesystem::rename(staging, appDir, ec);
    if (ec) {
      error = "Failed moving the app into " + WideToUtf8(appDir.wstring()) + ": " + ec.message();
      return false;
    }
    PushRollback([appDir]() {
      std::error_code removeError;
      std::filesystem::remove_all(appDir, removeError);
    });
    return true;
  }

  if (!StopHubServicesForAppSwap(error)) {
    return false;
  }

  // The previous version steps aside whole; its .env (the hub's identity) and storage (logs, uploads,
  // sessions) move into the new one; then it goes. A failure before the new one is in place puts it back.
  const std::filesystem::path previous = appDir.wstring() + L".previous";
  std::filesystem::remove_all(previous, ec);
  std::filesystem::rename(appDir, previous, ec);
  if (ec) {
    error = "Failed moving the old app aside (is a file in " + WideToUtf8(appDir.wstring()) + " open?): " + ec.message();
    return false;
  }
  std::filesystem::rename(staging, appDir, ec);
  if (ec) {
    std::error_code restoreError;
    std::filesystem::rename(previous, appDir, restoreError);
    error = "Failed moving the new app into place: " + ec.message();
    return false;
  }

  if (std::filesystem::exists(previous / L".env", ec)) {
    std::filesystem::copy_file(previous / L".env", appDir / L".env", std::filesystem::copy_options::overwrite_existing, ec);
    if (ec) {
      error = "Failed carrying the app's .env over to the new version: " + ec.message() + ". The old app is in "
          + WideToUtf8(previous.wstring()) + ".";
      return false;
    }
  }
  if (std::filesystem::exists(previous / L"storage", ec)) {
    std::filesystem::remove_all(appDir / L"storage", ec);
    std::filesystem::rename(previous / L"storage", appDir / L"storage", ec);
    if (ec) {
      error = "Failed carrying storage\\ over to the new version: " + ec.message() + ". The old app is in " + WideToUtf8(previous.wstring()) + ".";
      return false;
    }
  }

  std::filesystem::remove_all(previous, ec);
  if (ec) {
    Logger::Instance().Warn("The previous app version could not be removed: " + WideToUtf8(previous.wstring()) + " (" + ec.message() + ").");
  }
  Logger::Instance().Info("Replaced the app in " + WideToUtf8(appDir.wstring()) + "; kept its .env and storage.");
  return true;
}

bool SetupOrchestrator::WriteHubAppEnv(std::string& error) {
  const std::filesystem::path envPath = std::filesystem::path(config_.hub.appDir) / L".env";

  const std::string lanIpv4 = hub::PickLanIpv4(systemDetector_.LocalIpv4Addresses());
  hubLanUrl_ = hub::ResolveLanUrl(config_.hub.lanUrl, lanIpv4, config_.hub.httpPort);
  if (hubLanUrl_.empty()) {
    Logger::Instance().Warn("No LAN address found for this PC; the tablets cannot be told where it is. Set components.database.lan_url.");
    hubLanUrl_ = "http://127.0.0.1:" + std::to_string(config_.hub.httpPort);
  } else {
    Logger::Instance().Info("The tablets will reach this PC at " + hubLanUrl_ + ".");
  }
  if (config_.hub.lanUrl.empty() && !lanIpv4.empty()) {
    Logger::Instance().Info("Give this PC a fixed IP address (a DHCP reservation on the router) so " + lanIpv4 + " does not change.");
  }

  std::string fingerprintUrl;
  std::string fingerprintKey;
  if (config_.IsEnabled(ComponentId::Fingerprint)) {
    fingerprintUrl = "http://127.0.0.1:" + std::to_string(EnvInt(config_.env, "FINGERPRINT_ENGINE_PORT", 8766));
    fingerprintKey = EnvStr(config_.env, "FINGERPRINT_ENGINE_API_KEY", "");
  }

  std::string existing;
  (void)ReadFileBinary(envPath, existing);

  crypto::ByteVector keyBytes;
  if (!crypto::GenerateRandomBytes(32, keyBytes, error)) {
    return false;
  }
  const hub::EnvPairs ifMissing = {
      {"APP_NAME", "Gyms Software"},
      {"APP_KEY", hub::FormatAppKey(std::vector<unsigned char>(keyBytes.begin(), keyBytes.end()))},
      // Mail is the gym's server's job; a PC that sent it too would send everything twice.
      {"MAIL_MAILER", "log"},
  };

  std::string updated;
  if (!hub::UpsertAppEnv(existing, hub::BuildAppEnv(config_.hub, hubLanUrl_, fingerprintUrl, fingerprintKey), ifMissing, updated, error)) {
    error = "Cannot write the app's .env: " + error;
    return false;
  }
  if (!fileManager_.WriteUTF8File(envPath.wstring(), updated, false, error)) {
    return false;
  }
  // DB password, APP_KEY and (after activation) the hub token: administrators and SYSTEM only.
  if (!fileManager_.SetSecureACL(envPath.wstring(), error)) {
    return false;
  }
  return true;
}

bool SetupOrchestrator::RunArtisan(const std::wstring& arguments, DWORD timeoutMs, ProcessResult& result, std::string& error) const {
  const std::wstring artisan = (std::filesystem::path(config_.hub.appDir) / L"artisan").wstring();
  return processController_.runHidden(phpExecutable_, L"-c " + QuotePath(phpIniPath_) + L" " + QuotePath(artisan) + L" " + arguments,
                                      timeoutMs, result, error);
}

bool SetupOrchestrator::MigrateHubDatabase(std::string& error) {
  ProcessResult result{};
  std::string runError;
  // A package built with cached config would ignore the .env just written.
  if (!RunArtisan(L"optimize:clear --no-interaction", 120000, result, runError) || result.exitCode != 0) {
    Logger::Instance().Warn("php artisan optimize:clear did not finish cleanly: " + TrimTrailingNewlines(runError.empty() ? result.stderrText : runError));
  }

  Logger::Instance().Info("Migrating the offline database...");
  ProcessResult migrate{};
  if (!RunArtisan(L"migrate --force --no-interaction", 30 * 60 * 1000, migrate, error) || migrate.exitCode != 0) {
    const std::string output = TrimTrailingNewlines(migrate.stderrText.empty() ? migrate.stdoutText : migrate.stderrText);
    error = "php artisan migrate failed: " + (error.empty() ? output : error);
    return false;
  }

  ProcessResult link{};
  std::string linkError;
  if (!RunArtisan(L"storage:link --no-interaction", 60000, link, linkError) || link.exitCode != 0) {
    Logger::Instance().Debug("php artisan storage:link: " + TrimTrailingNewlines(link.stdoutText + link.stderrText));
  }
  return true;
}

// ----- Web service (Caddy + php-cgi under a second GymKioskServiceHost.exe) -----

std::wstring SetupOrchestrator::HubWebServiceName() const {
  return ServiceNameWide() + product::kHubWebServiceSuffix;
}

std::filesystem::path SetupOrchestrator::HubWebHostDirectory() const {
  return std::filesystem::path(installDirectory_) / product::kHubWebHostDirRelative;
}

bool SetupOrchestrator::EnsureHubWebService(std::string& error) {
  const std::wstring serviceName = HubWebServiceName();
  const std::string serviceNameUtf8 = WideToUtf8(serviceName);
  const std::filesystem::path hostDir = HubWebHostDirectory();
  const std::filesystem::path logDir = std::filesystem::path(installDirectory_) / L"logs";
  std::error_code ec;

  bool registered = false;
  if (!IsWindowsServiceRegistered(serviceName, registered, error)) {
    return false;
  }
  if (registered) {
    std::wstring currentPath;
    if (!QueryWindowsServicePath(serviceName, currentPath, error)) {
      return false;
    }
    if (ToLowerAscii(WideToUtf8(currentPath)).find(product::kServiceHostOwnershipMarker) == std::string::npos) {
      error = "Service " + serviceNameUtf8 + " exists and is not a Gyms Software host (" + WideToUtf8(currentPath) + "); choose another service_name.";
      return false;
    }
    // Its host executable is locked while it runs.
    if (!StopWindowsService(serviceName, error)) {
      return false;
    }
  }

  if (!fileManager_.CreateDirectoryRecursive(hostDir.wstring(), error) || !fileManager_.CreateDirectoryRecursive(logDir.wstring(), error)) {
    return false;
  }
  std::filesystem::copy_file(std::filesystem::path(installDirectory_) / product::kServiceHostExecutable,
                             hostDir / product::kServiceHostExecutable, std::filesystem::copy_options::overwrite_existing, ec);
  if (ec) {
    error = "Failed copying " + WideToUtf8(product::kServiceHostExecutable) + " for the web service: " + ec.message();
    return false;
  }

  hub::CaddySite site;
  site.appDir = config_.hub.appDir;
  site.httpPort = config_.hub.httpPort;
  site.firstFastcgiPort = config_.hub.phpFastcgiPort;
  site.workers = config_.hub.phpWorkers;
  site.accessLogPath = (logDir / L"hub-web-access.log").wstring();
  const std::filesystem::path caddyfile = hostDir / product::kHubCaddyfileName;
  if (!fileManager_.WriteUTF8File(caddyfile.wstring(), hub::BuildCaddyfile(site), false, error)) {
    return false;
  }
  ProcessResult validate{};
  if (!processController_.runHidden(caddyExecutable_, L"validate --config " + QuotePath(caddyfile.wstring()) + L" --adapter caddyfile", 60000, validate, error)
      || validate.exitCode != 0) {
    error = "Caddy rejected " + WideToUtf8(caddyfile.wstring()) + ": " + (error.empty() ? TrimTrailingNewlines(validate.stderrText + validate.stdoutText) : error);
    return false;
  }

  hub::WebHostLayout layout;
  layout.serviceName = serviceNameUtf8;
  layout.phpCgiExecutable = phpCgiExecutable_;
  layout.phpIniPath = phpIniPath_;
  layout.caddyExecutable = caddyExecutable_;
  layout.caddyfilePath = caddyfile.wstring();
  layout.appDir = config_.hub.appDir;
  layout.logDirectory = logDir.wstring();
  layout.hostLogPath = (std::filesystem::path(installDirectory_) / product::kHubWebStdoutLogRelative).wstring();
  layout.firstFastcgiPort = config_.hub.phpFastcgiPort;
  layout.workers = config_.hub.phpWorkers;
  if (!fileManager_.WriteUTF8File((hostDir / product::kServiceHostConfigName).wstring(), hub::BuildWebHostConfig(layout).dump(2), true, error)) {
    return false;
  }

  const std::wstring startMode = config_.autoStart ? L"auto" : L"demand";
  ProcessResult result{};
  std::string runError;
  if (!registered) {
    const std::wstring createArgs = L"create " + QuotePath(serviceName)
        + L" binPath= " + QuotePath((hostDir / product::kServiceHostExecutable).wstring())
        + L" start= " + startMode
        + L" DisplayName= " + QuotePath(serviceName);
    if (!processController_.runWithAutoHeal(L"sc.exe", createArgs, 120000, result, runError) || result.exitCode != 0) {
      error = "sc.exe create failed for " + serviceNameUtf8 + ": " + runError;
      return false;
    }
    if (isFirstInstall_) {
      PushRollback([this, serviceName]() {
        std::string ignored;
        (void)DeleteWindowsService(serviceName, ignored);
      });
    }
    (void)processController_.runWithAutoHeal(L"sc.exe", L"description " + QuotePath(serviceName) + L" " + QuotePath(product::kHubWebServiceDescription), 30000, result, runError);
    (void)processController_.runWithAutoHeal(L"sc.exe", L"failure " + QuotePath(serviceName) + L" reset= 86400 actions= restart/5000/restart/10000/restart/30000", 30000, result, runError);
    // MySQL first: the app has nothing to answer with before it.
    (void)processController_.runWithAutoHeal(L"sc.exe", L"config " + QuotePath(serviceName) + L" depend= " + product::kMysqlServiceName, 30000, result, runError);
    Logger::Instance().Info("Registered Windows service " + serviceNameUtf8 + ".");
  } else {
    (void)processController_.runHidden(L"sc.exe", L"config " + QuotePath(serviceName) + L" start= " + startMode, 30000, result, runError);
  }

  if (!config_.autoStart) {
    Logger::Instance().Info("auto_start=false: " + serviceNameUtf8 + " registered, not started.");
    return true;
  }
  if (systemDetector_.IsTcpPortListening(static_cast<std::uint16_t>(config_.hub.httpPort))) {
    Logger::Instance().Warn("Port " + std::to_string(config_.hub.httpPort) + " is already in use; Caddy may not be able to serve the tablets.");
  }
  if (!StartWindowsService(serviceName, error)) {
    return false;
  }
  return ProbeHubWeb(error);
}

bool SetupOrchestrator::ProbeHubWeb(std::string& error) {
  // Laravel's health route: 200 once PHP, the app and its database all answer.
  const std::wstring url = L"http://127.0.0.1:" + std::to_wstring(config_.hub.httpPort) + L"/up";
  const auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(std::max(60, config_.overrides.healthCheckTimeoutSeconds));
  std::string last = "no response yet";
  for (;;) {
    HttpResponse response;
    std::string probeError;
    if (httpProbe_.Get(url, {}, 5000, response, probeError)) {
      if (response.status == 200) {
        Logger::Instance().Info("The app answers on port " + std::to_string(config_.hub.httpPort) + ".");
        return true;
      }
      last = "HTTP " + std::to_string(response.status);
    } else {
      last = probeError;
    }
    if (std::chrono::steady_clock::now() >= deadline) {
      error = "The app did not answer on " + WideToUtf8(url) + " (" + last + "). See " + WideToUtf8(installDirectory_)
          + "\\logs\\hub-*.log and " + WideToUtf8(config_.hub.appDir) + "\\storage\\logs.";
      return false;
    }
    std::this_thread::sleep_for(std::chrono::seconds(2));
  }
}

// ----- Activation -----

void SetupOrchestrator::WriteHubActivateScripts() const {
  hub::ActivateScriptContext context;
  context.phpExecutable = phpExecutable_;
  context.appDir = config_.hub.appDir;
  context.cloudUrl = config_.hub.cloudUrl;
  context.lanUrl = hubLanUrl_;
  context.label = config_.hub.label;

  std::string error;
  const std::filesystem::path dir(installDirectory_);
  if (!fileManager_.WriteUTF8File((dir / product::kHubActivateScriptName).wstring(), hub::BuildActivateScript(context), true, error)
      || !fileManager_.WriteUTF8File((dir / product::kHubActivateLauncherName).wstring(), hub::BuildActivateLauncher(), false, error)) {
    Logger::Instance().Warn("Could not write the Activate-OfflineHub scripts: " + error);
  }
}

void SetupOrchestrator::ActivateHubIfConfigured() {
  const std::string envText = [&]() {
    std::string text;
    (void)ReadFileBinary(std::filesystem::path(config_.hub.appDir) / L".env", text);
    return text;
  }();
  const std::string launcher = WideToUtf8((std::filesystem::path(installDirectory_) / product::kHubActivateLauncherName).wstring());

  if (!hub::AppEnvValue(envText, "OFFLINE_HUB_TOKEN").empty()) {
    Logger::Instance().Info("This PC is already connected to gym #" + hub::AppEnvValue(envText, "OFFLINE_HUB_GYM_ID") + ".");
    return;
  }
  if (config_.hub.cloudUrl.empty() || config_.hub.activationCode.empty()) {
    Logger::Instance().Warn("This PC is not connected to the gym yet. Get a code from the gym's Offline mode page and run " + launcher + ".");
    return;
  }

  std::wstring arguments = L"offline:activate --no-interaction --cloud=" + QuotePath(Utf8ToWide(config_.hub.cloudUrl))
      + L" --code=" + QuotePath(Utf8ToWide(config_.hub.activationCode))
      + L" --lan=" + QuotePath(Utf8ToWide(hubLanUrl_));
  if (!config_.hub.label.empty()) {
    arguments += L" --label=" + QuotePath(Utf8ToWide(config_.hub.label));
  }
  ProcessResult result{};
  std::string runError;
  if (RunArtisan(arguments, 120000, result, runError) && result.exitCode == 0) {
    Logger::Instance().Info("Connected this PC to the gym: " + TrimTrailingNewlines(result.stdoutText));
    return;
  }
  // Codes last 30 minutes; a bundle built earlier often carries one that has run out. Everything else is
  // in place, so this is the operator's next step rather than a failed install.
  Logger::Instance().Warn("This PC could not be connected to the gym ("
      + TrimTrailingNewlines(runError.empty() ? result.stdoutText + result.stderrText : runError)
      + "). Get a new code from the gym's Offline mode page and run " + launcher + ".");
}

// ---------------------------------------------------------------------------------------------
// Rollback and paths
// ---------------------------------------------------------------------------------------------

void SetupOrchestrator::PushRollback(std::function<void()> fn) {
  if (!isFirstInstall_) {
    return;
  }
  rollbackActions_.push_back(std::move(fn));
}

void SetupOrchestrator::RollbackNoThrow() noexcept {
  if (!rollbackActions_.empty()) {
    Logger::Instance().Warn("Rolling back " + std::to_string(rollbackActions_.size()) + " change(s) made by this run.");
  }
  for (auto it = rollbackActions_.rbegin(); it != rollbackActions_.rend(); ++it) {
    try {
      (*it)();
    } catch (...) {
      // best-effort rollback only
    }
  }
  rollbackActions_.clear();
}

std::wstring SetupOrchestrator::QuotePath(const std::wstring& path) {
  return L"\"" + path + L"\"";
}

std::wstring SetupOrchestrator::DefaultPackageDirectory(const std::wstring& packagePath) {
  return std::filesystem::path(packagePath).parent_path().wstring();
}

std::wstring SetupOrchestrator::ServiceNameWide() const {
  std::wstring serviceName = Utf8ToWide(config_.serviceName);
  if (serviceName.empty()) {
    serviceName = product::kServiceNameDefault;
  }
  return serviceName;
}

std::wstring SetupOrchestrator::TrayTaskName() const {
  return ServiceNameWide() + L"-Tray";
}

std::filesystem::path SetupOrchestrator::ServiceStdoutLogPath() const {
  return std::filesystem::path(installDirectory_) / product::kHostStdoutLogRelative;
}

std::filesystem::path SetupOrchestrator::KioskLogDirectory() const {
  // Same fallback chain as kiosk-service/src/index.mjs (FINGERPRINT_LOG_DIR is the legacy alias).
  const std::string configured = EnvStr(config_.env, "KIOSK_SERVICE_LOG_DIR", EnvStr(config_.env, "FINGERPRINT_LOG_DIR", ""));
  if (!configured.empty()) {
    return std::filesystem::path(Utf8ToWide(configured));
  }
  return std::filesystem::path(installDirectory_) / L"logs";
}

} // namespace ks::installer
