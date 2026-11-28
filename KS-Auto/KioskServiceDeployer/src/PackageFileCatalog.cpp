#include "PackageFileCatalog.h"

namespace ks::installer {

namespace {

PackagedFileSpec Always(const char* logicalName, const char* repoRelativePath, bool pinBesideInstaller = false) {
  return PackagedFileSpec{logicalName, repoRelativePath, std::nullopt, true, pinBesideInstaller};
}

PackagedFileSpec FingerprintOnly(const char* logicalName, const char* repoRelativePath, bool inServiceFallback) {
  return PackagedFileSpec{logicalName, repoRelativePath, ComponentId::Fingerprint, inServiceFallback, false};
}

bool ComponentIsEnabled(const std::map<std::string, bool>& componentEnabled, ComponentId id) {
  const ComponentDescriptor& descriptor = Component(id);
  const auto it = componentEnabled.find(descriptor.key);
  if (it == componentEnabled.end()) {
    return descriptor.enabledByDefault;
  }
  return it->second;
}

} // namespace

const std::vector<PackagedFileSpec>& PackagedFiles() {
  static const std::vector<PackagedFileSpec> kFiles = {
      Always("package.json", "kiosk-service/package.json"),
      Always("package-lock.json", "kiosk-service/package-lock.json"),
      Always("src/index.mjs", "kiosk-service/src/index.mjs"),
      Always("src/env.mjs", "kiosk-service/src/env.mjs"),
      Always("src/logger.mjs", "kiosk-service/src/logger.mjs"),
      Always("src/http.mjs", "kiosk-service/src/http.mjs"),
      Always("src/fingerprint/index.mjs", "kiosk-service/src/fingerprint/index.mjs"),
      Always("src/fingerprint/scanner.mjs", "kiosk-service/src/fingerprint/scanner.mjs"),
      Always("src/fingerprint/matching.mjs", "kiosk-service/src/fingerprint/matching.mjs"),
      Always("src/fingerprint/engine.mjs", "kiosk-service/src/fingerprint/engine.mjs"),
      Always("src/fingerprint/websocket.mjs", "kiosk-service/src/fingerprint/websocket.mjs"),
      Always("src/fingerprint/enrollments.mjs", "kiosk-service/src/fingerprint/enrollments.mjs"),
      Always("src/fingerprint/service-logs.mjs", "kiosk-service/src/fingerprint/service-logs.mjs"),
      Always("src/relay/gateway.mjs", "kiosk-service/src/relay/gateway.mjs"),
      // index.mjs imports the database sync statically, so these ship to every install
      // whether or not DATABASE_SYNC_ENABLED is set. Without them the service does not start.
      Always("src/sync/index.mjs", "kiosk-service/src/sync/index.mjs"),
      Always("src/sync/artisan.mjs", "kiosk-service/src/sync/artisan.mjs"),
      Always("scripts/check-addon.cjs", "kiosk-service/scripts/check-addon.cjs"),
      Always("scripts/start-kiosk-service.bat", "kiosk-service/scripts/start-kiosk-service.bat"),
      Always("scripts/start-kiosk-service.ps1", "kiosk-service/scripts/start-kiosk-service.ps1"),
      Always("scripts/configure-mosquitto-lan.ps1", "kiosk-service/scripts/configure-mosquitto-lan.ps1"),
      Always("scripts/tray-kiosk-service.ps1", "kiosk-service/scripts/tray-kiosk-service.ps1"),
      Always("scripts/start-kiosk-tray.bat", "kiosk-service/scripts/start-kiosk-tray.bat"),
      Always("GymKioskServiceHost.exe", "KS-Auto/KioskServiceDeployer/build/Release/GymKioskServiceHost.exe", true),
      Always("images/favicon.ico", "kiosk-service/images/favicon.ico"),
      Always("images/favicon-32x32.png", "kiosk-service/images/favicon-32x32.png"),
      Always("images/favicon-16x16.png", "kiosk-service/images/favicon-16x16.png"),
      FingerprintOnly("build/Release/dpudd-addon.node", "kiosk-service/build/Release/dpudd-addon.node", true),
      FingerprintOnly("SDK/x64/0x0409.ini", "KS-Auto/SDK/x64/0x0409.ini", false),
      FingerprintOnly("SDK/x64/Data1.cab", "KS-Auto/SDK/x64/Data1.cab", false),
      FingerprintOnly("SDK/x64/setup.exe", "KS-Auto/SDK/x64/setup.exe", false),
      FingerprintOnly("SDK/x64/Setup.ini", "KS-Auto/SDK/x64/Setup.ini", false),
      FingerprintOnly("SDK/x64/setup.msi", "KS-Auto/SDK/x64/setup.msi", false),
      FingerprintOnly(
          "SDK/x64/ISSetupPrerequisites/{5193621C-1E00-428D-8F59-9220277BE61E}/LumiDvcSvcWin10_x64_v7.0.34450.exe",
          "KS-Auto/SDK/x64/ISSetupPrerequisites/{5193621C-1E00-428D-8F59-9220277BE61E}/LumiDvcSvcWin10_x64_v7.0.34450.exe",
          false),
      FingerprintOnly("SDK/x86/0x0409.ini", "KS-Auto/SDK/x86/0x0409.ini", false),
      FingerprintOnly("SDK/x86/Data1.cab", "KS-Auto/SDK/x86/Data1.cab", false),
      FingerprintOnly("SDK/x86/setup.exe", "KS-Auto/SDK/x86/setup.exe", false),
      FingerprintOnly("SDK/x86/Setup.ini", "KS-Auto/SDK/x86/Setup.ini", false),
      FingerprintOnly("SDK/x86/setup.msi", "KS-Auto/SDK/x86/setup.msi", false),
  };
  return kFiles;
}

std::vector<std::string> RequiredLogicalNames(const std::map<std::string, bool>& componentEnabled) {
  std::vector<std::string> names;
  for (const auto& spec : PackagedFiles()) {
    if (spec.requiredFor.has_value() && !ComponentIsEnabled(componentEnabled, *spec.requiredFor)) {
      continue;
    }
    names.push_back(spec.logicalName);
  }
  return names;
}

std::vector<std::string> ServiceFallbackLogicalNames(const std::map<std::string, bool>& componentEnabled) {
  std::vector<std::string> names;
  for (const auto& spec : PackagedFiles()) {
    if (!spec.inServiceFallback) {
      continue;
    }
    if (spec.requiredFor.has_value() && !ComponentIsEnabled(componentEnabled, *spec.requiredFor)) {
      continue;
    }
    names.push_back(spec.logicalName);
  }
  return names;
}

std::string NormalizeLogicalName(std::string_view logicalName) {
  std::string out;
  out.reserve(logicalName.size());
  for (const char ch : logicalName) {
    const char normalized = ch == '\\' ? '/' : ch;
    if (normalized == '/' && !out.empty() && out.back() == '/') {
      continue;
    }
    out.push_back(normalized);
  }
  return out;
}

std::vector<std::string> MissingLogicalNames(
    const std::vector<std::string>& required,
    const std::function<bool(const std::string&)>& exists) {
  std::vector<std::string> missing;
  for (const auto& name : required) {
    if (!exists(name)) {
      missing.push_back(name);
    }
  }
  return missing;
}

} // namespace ks::installer
