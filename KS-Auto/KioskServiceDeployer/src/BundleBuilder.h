#pragma once

#include "ConfigPackageManager.h"
#include "CryptoUtils.h"

#include <nlohmann/json.hpp>

#include <filesystem>
#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace ks::installer {

struct BundleRequest {
  nlohmann::json manifest;                     // v3 (or legacy) manifest, parsed via ManifestLoader
  std::filesystem::path repoRoot;              // directory containing kiosk-service/package.json
  std::filesystem::path installerBinary;       // KioskServiceInstaller.exe to copy into the bundle
  std::filesystem::path outputFolder;          // created if missing
  crypto::ByteVector encryptionKey;            // 32 bytes (AES-256-GCM)
  crypto::ByteVector signingPrivateKey;        // BCRYPT_RSAFULLPRIVATE_BLOB
  crypto::ByteVector signingPublicKey;         // BCRYPT_RSAPUBLIC_BLOB
  bool writeKeyFile{true};                     // config.key (base64, no newline)
  bool autoZip{false};                         // <outputFolder>.zip via Compress-Archive, warn-only
  // offline-app.zip for components.database (scripts/Build-OfflineApp.ps1). Empty: ResolveHubAppArchive's
  // defaults. Ignored when the offline database is off.
  std::filesystem::path hubAppArchive;
};

class BundleBuilder {
public:
  using LogSink = std::function<void(const std::string&)>;

  // First start point (or one of its parents, up to 7 levels) that contains kiosk-service/package.json.
  [[nodiscard]] static std::optional<std::filesystem::path> FindRepoRoot(const std::vector<std::filesystem::path>& startPoints);

  // Maps every logical name to an existing source path. Catalog rows required for the enabled components
  // resolve manifest path -> repoRoot/repoRelativePath (pinBesideInstaller rows try installerDir first);
  // rows for disabled components are dropped; extra manifest entries are packaged verbatim.
  [[nodiscard]] static bool ResolveFiles(
      const nlohmann::json& manifest,
      const ConfigData& config,
      const std::filesystem::path& repoRoot,
      const std::filesystem::path& installerDir,
      nlohmann::json& resolvedFiles,
      const LogSink& sink,
      std::string& error);

  // The app archive for the offline database: `explicitPath` when given, else offline-app.zip beside the
  // installer, else <repoRoot>/KS-Auto/KioskServiceDeployer/build/offline-app.zip. nullopt when none exists.
  [[nodiscard]] static std::optional<std::filesystem::path> ResolveHubAppArchive(
      const std::filesystem::path& explicitPath,
      const std::filesystem::path& repoRoot,
      const std::filesystem::path& installerDir,
      std::vector<std::filesystem::path>* lookedIn = nullptr);

  // Writes config.pkg, config.sig, config.key, config.pub, KioskServiceInstaller.exe, service-fallback/,
  // offline-app.zip (offline database only; its SHA-256 is signed inside config.pkg),
  // Install-/Uninstall-GymKioskService.ps1/.bat, README-for-gym.txt and optionally <outputFolder>.zip.
  [[nodiscard]] static bool Build(const BundleRequest& request, const LogSink& sink, std::string& error);
};

} // namespace ks::installer
