#pragma once

#include "Types.h"

#include <cstdint>
#include <filesystem>
#include <map>
#include <mutex>
#include <nlohmann/json.hpp>
#include <string>
#include <vector>

namespace ks::configurator {

class GuiState {
public:
  enum class SecretFormat {
    Hex32Bytes,        // 32 random bytes -> 64 lowercase hex characters (engine API key)
    Base64Url32Bytes,  // 32 random bytes -> base64url without padding (gateway token)
    Password,          // 24 characters from [A-Za-z0-9_-] (broker password; safe on a command line and in .env)
  };

  GuiState();

  void ResetToTemplate();

  bool LoadTemplateFromFile(const std::filesystem::path& path, std::string& error);
  bool SaveTemplateToFile(const std::filesystem::path& path, std::string& error) const;

  bool ApplyRawJsonToModel(std::string& error);
  void RefreshRawJsonFromModel();

  void OnModelMutated();

  void PushUndoSnapshot();
  bool CanUndo() const;
  bool CanRedo() const;
  bool Undo();
  bool Redo();

  void ClearSecrets();

  void AddRecentFile(const std::filesystem::path& path);
  void LoadRecentFiles();
  void SaveRecentFiles() const;

  void RunSecretScan();

  // Keeps envRowOrder[group] aligned with model.env.<group>: known keys keep their position,
  // new keys are appended, removed keys drop out. Safe to call at any time.
  void SyncEnvRowOrder();

  // Preview & Generate: ParseManifest + BundleBuilder::ResolveFiles dry run. RefreshPreviewIfStale
  // recomputes only after a model, repository-root or installer-path change.
  void RefreshPreviewIfStale();
  void RefreshPreview();

  [[nodiscard]] bool RefreshSigningKeyStatus(std::string& error);
  [[nodiscard]] bool GenerateSigningKeyPair(bool overwrite, std::string& error);
  [[nodiscard]] bool ExportPublicKey(const std::filesystem::path& destinationFolder, std::string& error) const;

  [[nodiscard]] std::string GetMaskedPrivateKeyPath() const;
  [[nodiscard]] std::string GetMaskedManagedKeysDirectory() const;

  void SetStatus(std::string status);
  [[nodiscard]] std::string GetStatus() const;

  [[nodiscard]] std::vector<std::string> GetSecretScanFindings() const;

  // Random secrets for the Generate key / token / password buttons (CryptoUtils random bytes).
  [[nodiscard]] static bool GenerateSecret(SecretFormat format, std::string& out, std::string& error);

  [[nodiscard]] static std::string WideToUtf8(const std::wstring& input);
  [[nodiscard]] static std::wstring Utf8ToWide(const std::string& input);

  nlohmann::json model;
  std::string rawJsonText;

  std::vector<ValidationIssue> validationIssues;
  bool validationDirty{true};

  std::filesystem::path currentFilePath;
  std::vector<std::filesystem::path> recentFiles;

  bool showSecrets{false};
  bool showSchemaReference{false};
  bool showDeploymentGuide{false};

  std::filesystem::path genericInstallerPath;
  std::filesystem::path signingPrivateKeyPath;
  std::filesystem::path signingPublicKeyPath;
  std::filesystem::path outputRootPath;
  // Directory containing kiosk-service/package.json; relative manifest "files" paths resolve from here.
  // Defaults to BundleBuilder::FindRepoRoot({exe dir, cwd}); empty when not found.
  std::filesystem::path repoRootPath;

  bool signingKeyActive{false};
  bool signingKeyExpired{false};
  std::string signingKeyFingerprint;
  bool promptGenerateSigningKeys{false};

  bool autoZipOutput{false};

  std::string encryptionKeyBase64;
  std::string lastGeneratedOutput;

  // Advanced env table: display order per env group (nlohmann sorts keys, so the order lives here).
  std::map<std::string, std::vector<std::string>> envRowOrder;
  int advancedEnvGroupIndex{0};
  // Key cell being edited (rename is applied when the cell loses focus).
  std::string envKeyEditGroup;
  int envKeyEditIndex{-1};
  std::string envKeyEditBuffer;

  // Preview & Generate cache.
  std::vector<std::string> previewFiles;
  std::vector<std::string> previewLog;
  std::string previewError;
  bool previewDirty{true};

private:
  [[nodiscard]] static std::filesystem::path ResolveSettingsPath();
  [[nodiscard]] static std::filesystem::path ResolveDefaultInstallerPath();
  [[nodiscard]] static std::filesystem::path ResolveManagedKeysDirectory();
  [[nodiscard]] static std::filesystem::path ResolveDefaultRepoRoot();
  [[nodiscard]] static std::filesystem::path ResolveExecutableDirectory();

  [[nodiscard]] static std::string Sha256HexUpper(const std::vector<std::uint8_t>& bytes);

  // After model replaced or edited: validation, preview, secret scan and row order.
  void MarkModelChanged();
  void ResetEditState();

  std::vector<std::string> secretScanFindings_;
  mutable std::mutex stateMutex_;
  std::string status_;

  std::vector<std::string> historySnapshots_;
  std::size_t historyIndex_{0};

  std::filesystem::path previewRepoRoot_;
  std::filesystem::path previewInstallerPath_;
};

} // namespace ks::configurator
