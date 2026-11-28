#include "BundleBuilder.h"

#include "ComponentCatalog.h"
#include "OfflineHub.h"
#include "DeploymentScripts.h"
#include "ManifestLoader.h"
#include "PackageFileCatalog.h"
#include "ProductNames.h"
#include "ValidationIssue.h"

#include <Windows.h>

#include <fstream>
#include <map>
#include <set>
#include <string>
#include <system_error>
#include <unordered_map>
#include <utility>
#include <vector>

namespace ks::installer {

namespace {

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

std::string PathUtf8(const std::filesystem::path& path) {
  return WideToUtf8(path.wstring());
}

void Emit(const BundleBuilder::LogSink& sink, const std::string& line) {
  if (sink) {
    sink(line);
  }
}

bool IsRegularFile(const std::filesystem::path& path) {
  std::error_code ec;
  return !path.empty() && std::filesystem::is_regular_file(path, ec);
}

std::filesystem::path ResolveManifestPath(const std::string& value, const std::filesystem::path& repoRoot) {
  std::filesystem::path candidate(Utf8ToWide(value));
  if (candidate.is_absolute() || repoRoot.empty()) {
    return candidate;
  }
  return repoRoot / candidate;
}

std::string ComponentLabel(const std::optional<ComponentId>& id) {
  return id.has_value() ? Component(*id).displayName : std::string("all components");
}

bool EnsureDirectory(const std::filesystem::path& dir, std::string& error) {
  if (dir.empty()) {
    return true;
  }
  std::error_code ec;
  std::filesystem::create_directories(dir, ec);
  if (ec) {
    error = "Failed creating directory " + PathUtf8(dir) + ": " + ec.message();
    return false;
  }
  return true;
}

bool WriteTextFile(const std::filesystem::path& path, const std::string& content, std::string& error) {
  if (!EnsureDirectory(path.parent_path(), error)) {
    return false;
  }
  std::ofstream out(path, std::ios::binary | std::ios::trunc);
  if (!out.is_open()) {
    error = "Failed writing " + PathUtf8(path) + ".";
    return false;
  }
  out.write(content.data(), static_cast<std::streamsize>(content.size()));
  if (!out.good()) {
    error = "Failed writing " + PathUtf8(path) + ".";
    return false;
  }
  return true;
}

bool CopyFileTo(const std::filesystem::path& source, const std::filesystem::path& target, std::string& error) {
  if (!EnsureDirectory(target.parent_path(), error)) {
    return false;
  }
  std::error_code ec;
  std::filesystem::copy_file(source, target, std::filesystem::copy_options::overwrite_existing, ec);
  if (ec) {
    error = "Failed copying " + PathUtf8(source) + " to " + PathUtf8(target) + ": " + ec.message();
    return false;
  }
  return true;
}

std::string JoinPaths(const std::vector<std::filesystem::path>& paths) {
  std::string out;
  for (const auto& path : paths) {
    if (!out.empty()) {
      out += "; ";
    }
    out += PathUtf8(path);
  }
  return out;
}

std::filesystem::path StripTrailingSeparator(std::filesystem::path path) {
  while (!path.empty() && path.filename().empty() && path.has_parent_path() && path.parent_path() != path) {
    path = path.parent_path();
  }
  return path;
}

// Runs "powershell.exe <arguments>" with no window and waits up to timeoutMs. Deliberately not
// ProcessController: its debug console would pop up inside the GUI configurator.
bool RunHiddenPowerShell(const std::wstring& arguments, DWORD timeoutMs, DWORD& exitCode, std::string& error) {
  std::wstring commandLine = L"powershell.exe " + arguments;

  STARTUPINFOW startup{};
  startup.cb = sizeof(startup);
  startup.dwFlags = STARTF_USESHOWWINDOW;
  startup.wShowWindow = SW_HIDE;

  PROCESS_INFORMATION process{};
  if (CreateProcessW(nullptr, commandLine.data(), nullptr, nullptr, FALSE, CREATE_NO_WINDOW, nullptr, nullptr, &startup, &process) == FALSE) {
    error = "CreateProcessW(powershell.exe) failed: Windows error " + std::to_string(GetLastError());
    return false;
  }
  CloseHandle(process.hThread);

  const DWORD wait = WaitForSingleObject(process.hProcess, timeoutMs);
  if (wait != WAIT_OBJECT_0) {
    TerminateProcess(process.hProcess, 0xDEAD);
    CloseHandle(process.hProcess);
    error = (wait == WAIT_TIMEOUT) ? "powershell.exe timed out." : "WaitForSingleObject failed for powershell.exe.";
    return false;
  }

  if (GetExitCodeProcess(process.hProcess, &exitCode) == FALSE) {
    exitCode = static_cast<DWORD>(-1);
  }
  CloseHandle(process.hProcess);
  return true;
}

} // namespace

std::optional<std::filesystem::path> BundleBuilder::FindRepoRoot(const std::vector<std::filesystem::path>& startPoints) {
  for (const auto& start : startPoints) {
    if (start.empty()) {
      continue;
    }

    std::error_code ec;
    std::filesystem::path probe = std::filesystem::absolute(start, ec);
    if (ec) {
      probe = start;
    }
    probe = StripTrailingSeparator(probe.lexically_normal());

    for (int depth = 0; depth <= 7 && !probe.empty(); ++depth) {
      if (IsRegularFile(probe / L"kiosk-service" / L"package.json")) {
        return probe;
      }
      const std::filesystem::path parent = probe.parent_path();
      if (parent.empty() || parent == probe) {
        break;
      }
      probe = parent;
    }
  }
  return std::nullopt;
}

std::optional<std::filesystem::path> BundleBuilder::ResolveHubAppArchive(
    const std::filesystem::path& explicitPath,
    const std::filesystem::path& repoRoot,
    const std::filesystem::path& installerDir,
    std::vector<std::filesystem::path>* lookedIn) {
  std::vector<std::filesystem::path> candidates;
  if (!explicitPath.empty()) {
    candidates.push_back(explicitPath);
  } else {
    if (!installerDir.empty()) {
      candidates.push_back(installerDir / product::kHubAppArchiveName);
    }
    if (!repoRoot.empty()) {
      candidates.push_back(repoRoot / L"KS-Auto" / L"KioskServiceDeployer" / L"build" / product::kHubAppArchiveName);
    }
  }
  if (lookedIn != nullptr) {
    *lookedIn = candidates;
  }
  for (const auto& candidate : candidates) {
    if (IsRegularFile(candidate)) {
      return candidate;
    }
  }
  return std::nullopt;
}

bool BundleBuilder::ResolveFiles(
    const nlohmann::json& manifest,
    const ConfigData& config,
    const std::filesystem::path& repoRoot,
    const std::filesystem::path& installerDir,
    nlohmann::json& resolvedFiles,
    const LogSink& sink,
    std::string& error) {
  resolvedFiles = nlohmann::json::object();

  std::map<std::string, std::string> manifestFiles;   // normalised logical name -> source path text
  if (manifest.is_object() && manifest.contains("files") && !manifest["files"].is_null()) {
    const nlohmann::json& files = manifest["files"];
    if (!files.is_object()) {
      error = "files must map a package path to a source path.";
      return false;
    }
    for (auto it = files.begin(); it != files.end(); ++it) {
      if (!it.value().is_string()) {
        error = "files." + it.key() + " must be a path.";
        return false;
      }
      manifestFiles[NormalizeLogicalName(it.key())] = it.value().get<std::string>();
    }
  }

  std::set<std::string> consumed;
  for (const PackagedFileSpec& spec : PackagedFiles()) {
    const std::string logicalName = NormalizeLogicalName(spec.logicalName);
    const auto manifestIt = manifestFiles.find(logicalName);
    const bool required = !spec.requiredFor.has_value() || config.IsEnabled(*spec.requiredFor);

    if (!required) {
      if (manifestIt != manifestFiles.end()) {
        consumed.insert(logicalName);
        Emit(sink, "Skipping " + logicalName + ": " + ComponentLabel(spec.requiredFor) + " disabled.");
      }
      continue;
    }

    std::vector<std::filesystem::path> candidates;
    if (spec.pinBesideInstaller && !installerDir.empty()) {
      candidates.push_back(installerDir / Utf8ToWide(logicalName));
    }
    if (manifestIt != manifestFiles.end()) {
      consumed.insert(logicalName);
      if (!manifestIt->second.empty()) {
        candidates.push_back(ResolveManifestPath(manifestIt->second, repoRoot));
      }
    }
    if (!spec.repoRelativePath.empty()) {
      candidates.push_back(repoRoot.empty() ? std::filesystem::path(Utf8ToWide(spec.repoRelativePath))
                                            : repoRoot / Utf8ToWide(spec.repoRelativePath));
    }

    const std::filesystem::path* found = nullptr;
    for (const auto& candidate : candidates) {
      if (IsRegularFile(candidate)) {
        found = &candidate;
        break;
      }
    }

    if (found == nullptr) {
      error = "Required file for " + ComponentLabel(spec.requiredFor) + " is missing: " + logicalName +
              " (looked in " + JoinPaths(candidates) + ").";
      return false;
    }

    resolvedFiles[logicalName] = PathUtf8(*found);
  }

  for (const auto& [logicalName, sourceText] : manifestFiles) {
    if (consumed.count(logicalName) != 0) {
      continue;
    }
    if (sourceText.empty()) {
      error = "files." + logicalName + " must be a path.";
      return false;
    }
    const std::filesystem::path source = ResolveManifestPath(sourceText, repoRoot);
    if (!IsRegularFile(source)) {
      error = "File for " + logicalName + " is missing: " + PathUtf8(source) + ".";
      return false;
    }
    resolvedFiles[logicalName] = PathUtf8(source);
  }

  return true;
}

bool BundleBuilder::Build(const BundleRequest& request, const LogSink& sink, std::string& error) {
  ManifestParseResult parsed;
  if (!ParseManifest(request.manifest, parsed, error)) {
    return false;
  }

  // Warnings and infos are the caller's to show (CLI prints them, the GUI validator lists them);
  // only the errors that stop the build are echoed here.
  bool hasErrors = false;
  for (const ValidationIssue& issue : parsed.issues) {
    if (issue.severity != IssueSeverity::Error) {
      continue;
    }
    hasErrors = true;
    Emit(sink, "[ERROR] " + (issue.field.empty() ? std::string() : issue.field + ": ") + issue.message);
  }
  if (hasErrors) {
    error = "The manifest has errors. Fix them and run the build again.";
    return false;
  }

  ConfigData config = parsed.config;
  if (config.installPath.empty()) {
    config.installPath = product::kInstallPathDefault;
  }
  if (config.serviceName.empty()) {
    config.serviceName = product::kServiceNameDefaultUtf8;
  }
  if (!config.AnyComponentEnabled()) {
    error = "Enable at least one component.";
    return false;
  }
  if (request.encryptionKey.size() != 32) {
    error = "Encryption key must decode to exactly 32 bytes for AES-256-GCM.";
    return false;
  }
  if (request.signingPrivateKey.empty() || request.signingPublicKey.empty()) {
    error = "A signing key pair is required.";
    return false;
  }
  if (!IsRegularFile(request.installerBinary)) {
    error = "Installer binary not found: " + PathUtf8(request.installerBinary) + ".";
    return false;
  }
  if (!request.repoRoot.empty()) {
    std::error_code ec;
    if (!std::filesystem::is_directory(request.repoRoot, ec)) {
      error = "Repository root does not exist: " + PathUtf8(request.repoRoot) + ".";
      return false;
    }
  }
  if (request.outputFolder.empty()) {
    error = "Output folder is required.";
    return false;
  }

  nlohmann::json resolvedFiles;
  if (!ResolveFiles(request.manifest, config, request.repoRoot, request.installerBinary.parent_path(), resolvedFiles, sink, error)) {
    return false;
  }

  // The app for the offline database travels beside config.pkg, not inside it: it is hundreds of MB and
  // the package is decrypted in memory. Its hash goes into the signed payload, and the installer refuses
  // an archive that does not match.
  std::filesystem::path hubAppArchive;
  if (config.IsEnabled(ComponentId::Database)) {
    std::vector<std::filesystem::path> lookedIn;
    const auto found = ResolveHubAppArchive(request.hubAppArchive, request.repoRoot, request.installerBinary.parent_path(), &lookedIn);
    if (!found.has_value()) {
      error = "The offline database needs the app archive (" + WideToUtf8(product::kHubAppArchiveName)
          + "). Build it with KS-Auto\\KioskServiceDeployer\\scripts\\Build-OfflineApp.ps1 (looked in " + JoinPaths(lookedIn) + ").";
      return false;
    }
    hubAppArchive = *found;

    std::string hashError;
    if (!crypto::Sha256FileHex(hubAppArchive.wstring(), config.hub.appArchiveSha256, hashError)) {
      error = "Failed hashing " + PathUtf8(hubAppArchive) + ": " + hashError;
      return false;
    }
    Emit(sink, "Offline app archive: " + PathUtf8(hubAppArchive) + " (sha256 " + config.hub.appArchiveSha256 + ").");
  } else {
    config.hub.appArchiveSha256.clear();
  }

  std::unordered_map<std::string, crypto::ByteVector> files;
  std::map<std::string, std::filesystem::path> sourceByLogicalName;
  config.packagedFiles.clear();
  for (auto it = resolvedFiles.begin(); it != resolvedFiles.end(); ++it) {
    const std::string logicalName = it.key();
    const std::filesystem::path source(Utf8ToWide(it.value().get<std::string>()));

    crypto::ByteVector bytes;
    std::string readError;
    if (!crypto::ReadBinaryFile(source.wstring(), bytes, readError)) {
      error = "Failed reading " + logicalName + " (" + PathUtf8(source) + "): " + readError;
      return false;
    }

    files.emplace(logicalName, std::move(bytes));
    config.packagedFiles.push_back(logicalName);
    sourceByLogicalName[logicalName] = source;
  }
  Emit(sink, "Packaging " + std::to_string(files.size()) + " files.");

  if (!EnsureDirectory(request.outputFolder, error)) {
    return false;
  }

  const std::filesystem::path pkgPath = request.outputFolder / L"config.pkg";
  const std::filesystem::path sigPath = request.outputFolder / L"config.sig";
  const std::filesystem::path pubPath = request.outputFolder / L"config.pub";
  const std::filesystem::path keyPath = request.outputFolder / L"config.key";

  std::string packageError;
  if (!ConfigPackageManager::CreateSignedPackage(
          config,
          files,
          request.encryptionKey,
          request.signingPrivateKey,
          request.signingPublicKey,
          pkgPath.wstring(),
          sigPath.wstring(),
          packageError)) {
    error = "Package build failed: " + packageError;
    return false;
  }
  Emit(sink, "Wrote " + PathUtf8(pkgPath));
  Emit(sink, "Wrote " + PathUtf8(sigPath));

  std::string writeError;
  if (!crypto::WriteBinaryFile(pubPath.wstring(), request.signingPublicKey, writeError)) {
    error = "Failed writing config.pub: " + writeError;
    return false;
  }
  Emit(sink, "Wrote " + PathUtf8(pubPath));

  if (request.writeKeyFile) {
    std::string keyB64;
    if (!crypto::Base64Encode(request.encryptionKey, keyB64, writeError)) {
      error = "Failed encoding the encryption key: " + writeError;
      return false;
    }
    if (!WriteTextFile(keyPath, keyB64, error)) {
      return false;
    }
    Emit(sink, "Wrote " + PathUtf8(keyPath));
  } else {
    Emit(sink, "config.key not written (--no-key-file); the kiosk needs " + WideToUtf8(product::kPackageKeyEnvVar) + " set instead.");
  }

  if (!hubAppArchive.empty()) {
    const std::filesystem::path archiveTarget = request.outputFolder / product::kHubAppArchiveName;
    std::error_code sameError;
    if (!std::filesystem::equivalent(hubAppArchive, archiveTarget, sameError)) {
      if (!CopyFileTo(hubAppArchive, archiveTarget, error)) {
        return false;
      }
    }
    Emit(sink, "Wrote " + PathUtf8(archiveTarget));
  }

  const std::filesystem::path installerTarget = request.outputFolder / product::kInstallerExecutable;
  if (!CopyFileTo(request.installerBinary, installerTarget, error)) {
    return false;
  }
  Emit(sink, "Wrote " + PathUtf8(installerTarget));

  const std::filesystem::path fallbackRoot = request.outputFolder / L"service-fallback";
  for (const std::string& logicalName : ServiceFallbackLogicalNames(config.componentEnabled)) {
    const auto sourceIt = sourceByLogicalName.find(NormalizeLogicalName(logicalName));
    if (sourceIt == sourceByLogicalName.end()) {
      error = "Service fallback file was not resolved: " + logicalName;
      return false;
    }
    if (!CopyFileTo(sourceIt->second, fallbackRoot / Utf8ToWide(logicalName), error)) {
      return false;
    }
  }
  Emit(sink, "Wrote " + PathUtf8(fallbackRoot) + "\\");

  ScriptContext scriptContext;
  scriptContext.installPathUtf8 = WideToUtf8(config.installPath);
  scriptContext.serviceName = config.serviceName;
  scriptContext.trayTaskName = config.serviceName + "-Tray";
  scriptContext.cloudflaredConfigured = config.HasCloudflared();
  scriptContext.installerExecutable = WideToUtf8(product::kInstallerExecutable);
  scriptContext.programDataDir = WideToUtf8(product::kProgramDataDir);
  if (config.IsEnabled(ComponentId::Database)) {
    scriptContext.hubWebServiceName = config.serviceName + WideToUtf8(product::kHubWebServiceSuffix);
    scriptContext.hubAppDirUtf8 = WideToUtf8(config.hub.appDir);
    if (config.firewall.manageRules) {
      scriptContext.firewallRuleNames.push_back(hub::HubWebFirewallRuleName(config));
    }
  }
  if (config.firewall.manageRules) {
    for (const ComponentDescriptor& component : Components()) {
      if (!config.IsEnabled(component.id)) {
        continue;
      }
      for (const FirewallRule& rule : BuildFirewallRules(config.serviceName, component, config.env)) {
        scriptContext.firewallRuleNames.push_back(rule.displayName);
      }
    }
  }

  const std::pair<const wchar_t*, std::string> scripts[] = {
    {L"Install-GymKioskService.ps1", BuildInstallLauncherPs1(scriptContext)},
    {L"Install-GymKioskService.bat", BuildInstallLauncherBat()},
    {L"Uninstall-GymKioskService.ps1", BuildUninstallPs1(scriptContext)},
    {L"Uninstall-GymKioskService.bat", BuildUninstallBat()},
    {L"README-for-gym.txt", BuildOperatorReadme(scriptContext)},
  };
  for (const auto& [name, content] : scripts) {
    const std::filesystem::path target = request.outputFolder / name;
    // Windows PowerShell 5.1 decodes a BOM-less .ps1 with the ANSI code page, which mangles a non-ASCII
    // install_path; the BOM makes it read the UTF-8 we wrote. cmd.exe and Notepad take the .bat/.txt as they are.
    const bool powerShell = target.extension() == L".ps1";
    const std::string body = powerShell ? std::string("\xEF\xBB\xBF") + content : content;
    if (!WriteTextFile(target, body, error)) {
      return false;
    }
    Emit(sink, "Wrote " + PathUtf8(target));
  }

  if (request.autoZip) {
    const std::filesystem::path zipPath(request.outputFolder.wstring() + L".zip");
    const std::wstring psCommand =
        L"-NoProfile -ExecutionPolicy Bypass -Command \"Compress-Archive -Path '" +
        Utf8ToWide(EscapePowerShellSingleQuoted(PathUtf8(request.outputFolder / L"*"))) +
        L"' -DestinationPath '" +
        Utf8ToWide(EscapePowerShellSingleQuoted(PathUtf8(zipPath))) +
        L"' -Force\"";

    DWORD zipExitCode = 0;
    std::string zipError;
    if (!RunHiddenPowerShell(psCommand, 120000, zipExitCode, zipError)) {
      Emit(sink, "[WARN] ZIP creation failed; the folder output is complete. " + zipError);
    } else if (zipExitCode != 0) {
      Emit(sink, "[WARN] ZIP creation failed; the folder output is complete. Compress-Archive exit code " + std::to_string(zipExitCode) + ".");
    } else {
      Emit(sink, "Wrote " + PathUtf8(zipPath));
    }
  }

  return true;
}

} // namespace ks::installer
