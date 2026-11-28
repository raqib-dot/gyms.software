#include "GuiState.h"

#include "BundleBuilder.h"
#include "ComponentCatalog.h"
#include "CryptoUtils.h"
#include "FileManager.h"
#include "ManifestLoader.h"

#include <Windows.h>

#include <algorithm>
#include <chrono>
#include <fstream>
#include <iomanip>
#include <iterator>
#include <optional>
#include <regex>
#include <sstream>
#include <vector>

namespace ks::configurator {

namespace {

constexpr const char* kRedactedPlaceholder = "<REDACTED>";

bool IsPlaceholderValue(const std::string& value) {
  return ks::installer::IsPlaceholderValue(value);
}

// "<KEY>" in the template's placeholder convention when the key is upper-case (the validator's V12 then
// flags it); a generic placeholder otherwise.
std::string PlaceholderFor(const std::string& key) {
  static const std::regex kUpperKey("^[A-Z0-9_]+$");
  return std::regex_match(key, kUpperKey) ? "<" + key + ">" : std::string(kRedactedPlaceholder);
}

// Visits every env value of the model: v3 groups (env.<group>.<KEY>) and legacy flat env (env.<KEY>,
// reported as group "shared"). The callback receives the group name, key and a mutable value node.
template <typename Fn>
void ForEachEnvValue(nlohmann::json& model, Fn&& fn) {
  if (!model.is_object()) {
    return;
  }
  const auto envIt = model.find("env");
  if (envIt == model.end() || !envIt->is_object()) {
    return;
  }

  for (auto groupIt = envIt->begin(); groupIt != envIt->end(); ++groupIt) {
    if (groupIt->is_object()) {
      for (auto it = groupIt->begin(); it != groupIt->end(); ++it) {
        fn(groupIt.key(), it.key(), it.value());
      }
    } else {
      fn(std::string("shared"), groupIt.key(), groupIt.value());
    }
  }
}

} // namespace

GuiState::GuiState() {
  genericInstallerPath = ResolveDefaultInstallerPath();
  const std::filesystem::path managedKeysDir = ResolveManagedKeysDirectory();
  signingPrivateKeyPath = managedKeysDir / L"private.pem";
  signingPublicKeyPath = managedKeysDir / L"public.pem";
  outputRootPath = L"./deploy-output";
  repoRootPath = ResolveDefaultRepoRoot();

  ResetToTemplate();
  LoadRecentFiles();

  // With a usable signing key the "Loaded default kiosk template." status from ResetToTemplate stands.
  std::string keyError;
  if (!RefreshSigningKeyStatus(keyError)) {
    SetStatus("Signing key check failed: " + keyError);
  } else if (!signingKeyActive) {
    promptGenerateSigningKeys = true;
    SetStatus("No signing key found. Generate one to enable packaging.");
  }
}

void GuiState::ResetToTemplate() {
  model = ks::installer::BuildDefaultManifest();
  RefreshRawJsonFromModel();
  envRowOrder.clear();
  ResetEditState();
  MarkModelChanged();

  historySnapshots_.clear();
  historySnapshots_.push_back(rawJsonText);
  historyIndex_ = 0;

  SetStatus("Loaded default kiosk template.");
}

bool GuiState::LoadTemplateFromFile(const std::filesystem::path& path, std::string& error) {
  std::ifstream in(path, std::ios::binary);
  if (!in.is_open()) {
    error = "Unable to open template file.";
    return false;
  }

  std::string content((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());

  nlohmann::json parsed;
  try {
    parsed = nlohmann::json::parse(content, nullptr, true, true);
  } catch (const std::exception& ex) {
    error = std::string("Template parse failed: ") + ex.what();
    return false;
  }

  model = std::move(parsed);
  RefreshRawJsonFromModel();
  currentFilePath = path;
  AddRecentFile(path);
  envRowOrder.clear();
  ResetEditState();
  MarkModelChanged();

  historySnapshots_.clear();
  historySnapshots_.push_back(rawJsonText);
  historyIndex_ = 0;

  return true;
}

bool GuiState::SaveTemplateToFile(const std::filesystem::path& path, std::string& error) const {
  std::error_code ec;
  const std::filesystem::path parent = path.parent_path();
  if (!parent.empty()) {
    std::filesystem::create_directories(parent, ec);
    if (ec) {
      error = "Failed creating output directory: " + ec.message();
      return false;
    }
  }

  std::ofstream out(path, std::ios::binary | std::ios::trunc);
  if (!out.is_open()) {
    error = "Unable to open template file for write.";
    return false;
  }

  out << model.dump(2);
  if (!out.good()) {
    error = "Failed writing template file.";
    return false;
  }

  return true;
}

bool GuiState::ApplyRawJsonToModel(std::string& error) {
  nlohmann::json parsed;
  try {
    parsed = nlohmann::json::parse(rawJsonText, nullptr, true, true);
  } catch (const std::exception& ex) {
    error = std::string("JSON parse failed: ") + ex.what();
    return false;
  }

  model = std::move(parsed);
  ResetEditState();
  MarkModelChanged();
  PushUndoSnapshot();
  return true;
}

void GuiState::RefreshRawJsonFromModel() {
  rawJsonText = model.dump(2);
}

void GuiState::OnModelMutated() {
  RefreshRawJsonFromModel();
  MarkModelChanged();
  PushUndoSnapshot();
}

void GuiState::MarkModelChanged() {
  validationDirty = true;
  previewDirty = true;
  RunSecretScan();
  SyncEnvRowOrder();
}

void GuiState::ResetEditState() {
  envKeyEditGroup.clear();
  envKeyEditIndex = -1;
  envKeyEditBuffer.clear();
}

void GuiState::PushUndoSnapshot() {
  if (historySnapshots_.empty()) {
    historySnapshots_.push_back(rawJsonText);
    historyIndex_ = 0;
    return;
  }

  if (historySnapshots_[historyIndex_] == rawJsonText) {
    return;
  }

  if (historyIndex_ + 1 < historySnapshots_.size()) {
    historySnapshots_.erase(historySnapshots_.begin() + static_cast<std::ptrdiff_t>(historyIndex_ + 1), historySnapshots_.end());
  }

  historySnapshots_.push_back(rawJsonText);
  historyIndex_ = historySnapshots_.size() - 1;

  constexpr std::size_t kMaxSnapshots = 100;
  if (historySnapshots_.size() > kMaxSnapshots) {
    historySnapshots_.erase(historySnapshots_.begin());
    historyIndex_ = historySnapshots_.size() - 1;
  }
}

bool GuiState::CanUndo() const {
  return !historySnapshots_.empty() && historyIndex_ > 0;
}

bool GuiState::CanRedo() const {
  return !historySnapshots_.empty() && (historyIndex_ + 1) < historySnapshots_.size();
}

bool GuiState::Undo() {
  if (!CanUndo()) {
    return false;
  }

  --historyIndex_;
  rawJsonText = historySnapshots_[historyIndex_];

  try {
    model = nlohmann::json::parse(rawJsonText, nullptr, true, true);
  } catch (...) {
    return false;
  }

  ResetEditState();
  MarkModelChanged();
  return true;
}

bool GuiState::Redo() {
  if (!CanRedo()) {
    return false;
  }

  ++historyIndex_;
  rawJsonText = historySnapshots_[historyIndex_];

  try {
    model = nlohmann::json::parse(rawJsonText, nullptr, true, true);
  } catch (...) {
    return false;
  }

  ResetEditState();
  MarkModelChanged();
  return true;
}

void GuiState::ClearSecrets() {
  if (!model.is_object()) {
    return;
  }

  for (const char* tokenKey : {"cloudflared_token", "cloudflared_key"}) {
    const auto it = model.find(tokenKey);
    if (it != model.end() && it->is_string() && !it->get<std::string>().empty() && !IsPlaceholderValue(it->get<std::string>())) {
      *it = "<CLOUDFLARED_TOKEN>";
    }
  }

  ForEachEnvValue(model, [](const std::string&, const std::string& key, nlohmann::json& value) {
    if (ks::installer::IsSecretKeyName(key) && value.is_string() && !value.get<std::string>().empty()
        && !IsPlaceholderValue(value.get<std::string>())) {
      value = PlaceholderFor(key);
    }
  });

  OnModelMutated();
}

void GuiState::AddRecentFile(const std::filesystem::path& path) {
  if (path.empty()) {
    return;
  }

  std::error_code ecNormalize;
  std::filesystem::path normalized = std::filesystem::weakly_canonical(path, ecNormalize);
  if (ecNormalize) {
    normalized = path;
  }

  recentFiles.erase(std::remove_if(recentFiles.begin(), recentFiles.end(), [&](const auto& p) {
    std::error_code ecA;
    std::error_code ecB;
    const auto canA = std::filesystem::weakly_canonical(p, ecA);
    const auto canB = std::filesystem::weakly_canonical(normalized, ecB);
    if (ecA || ecB) {
      return p == normalized;
    }
    return canA == canB;
  }), recentFiles.end());

  recentFiles.insert(recentFiles.begin(), normalized);
  if (recentFiles.size() > 10) {
    recentFiles.resize(10);
  }

  SaveRecentFiles();
}

void GuiState::LoadRecentFiles() {
  recentFiles.clear();

  const auto settingsPath = ResolveSettingsPath();
  std::error_code ec;
  if (!std::filesystem::exists(settingsPath, ec)) {
    return;
  }

  std::ifstream in(settingsPath, std::ios::binary);
  if (!in.is_open()) {
    return;
  }

  std::string content((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
  if (content.empty()) {
    return;
  }

  try {
    const auto parsed = nlohmann::json::parse(content, nullptr, true, true);
    if (!parsed.contains("recent_files") || !parsed["recent_files"].is_array()) {
      return;
    }

    for (const auto& item : parsed["recent_files"]) {
      if (!item.is_string()) {
        continue;
      }
      recentFiles.emplace_back(Utf8ToWide(item.get<std::string>()));
    }
  } catch (...) {
    recentFiles.clear();
  }
}

void GuiState::SaveRecentFiles() const {
  const auto settingsPath = ResolveSettingsPath();
  std::error_code ec;
  const std::filesystem::path parent = settingsPath.parent_path();
  if (!parent.empty()) {
    std::filesystem::create_directories(parent, ec);
    if (ec) {
      return;
    }
  }

  nlohmann::json payload;
  payload["recent_files"] = nlohmann::json::array();

  for (const auto& path : recentFiles) {
    payload["recent_files"].push_back(WideToUtf8(path.wstring()));
  }

  std::ofstream out(settingsPath, std::ios::binary | std::ios::trunc);
  if (!out.is_open()) {
    return;
  }

  out << payload.dump(2);
}

void GuiState::RunSecretScan() {
  secretScanFindings_.clear();

  static const std::regex hexLike("[A-Fa-f0-9]{32,}");
  static const std::regex jwtLike("^eyJ[A-Za-z0-9_\\-]*\\.[A-Za-z0-9_\\-]*\\.[A-Za-z0-9_\\-]*$");

  auto scanValue = [&](const std::string& field, const std::string& key, const std::string& value) {
    if (value.empty() || IsPlaceholderValue(value)) {
      return;
    }

    // A filled-in secret under a secret-named key is expected (and masked in the form); only a
    // secret-looking value under some other key is worth a finding. Never echo any part of the value.
    if (ks::installer::IsSecretKeyName(key)) {
      return;
    }
    if (std::regex_search(value, hexLike) || std::regex_match(value, jwtLike)) {
      secretScanFindings_.push_back("Potential secret in '" + field + "' (key name does not mark it as a secret).");
    }
  };

  if (!model.is_object()) {
    return;
  }

  for (const char* tokenKey : {"cloudflared_token", "cloudflared_key"}) {
    const auto it = model.find(tokenKey);
    if (it != model.end() && it->is_string()) {
      scanValue(tokenKey, tokenKey, it->get<std::string>());
    }
  }

  ForEachEnvValue(model, [&](const std::string& group, const std::string& key, nlohmann::json& value) {
    if (value.is_string()) {
      scanValue("env." + group + "." + key, key, value.get<std::string>());
    }
  });
}

void GuiState::SyncEnvRowOrder() {
  if (!model.is_object()) {
    envRowOrder.clear();
    return;
  }

  const auto envIt = model.find("env");
  if (envIt == model.end() || !envIt->is_object()) {
    envRowOrder.clear();
    return;
  }

  std::map<std::string, std::vector<std::string>> next;
  for (auto groupIt = envIt->begin(); groupIt != envIt->end(); ++groupIt) {
    if (!groupIt->is_object()) {
      continue;
    }

    std::vector<std::string>& order = next[groupIt.key()];
    const auto previous = envRowOrder.find(groupIt.key());
    if (previous != envRowOrder.end()) {
      for (const auto& key : previous->second) {
        if (groupIt->contains(key) && std::find(order.begin(), order.end(), key) == order.end()) {
          order.push_back(key);
        }
      }
    }
    for (auto it = groupIt->begin(); it != groupIt->end(); ++it) {
      if (std::find(order.begin(), order.end(), it.key()) == order.end()) {
        order.push_back(it.key());
      }
    }
  }

  envRowOrder = std::move(next);
}

void GuiState::RefreshPreviewIfStale() {
  if (previewDirty || previewRepoRoot_ != repoRootPath || previewInstallerPath_ != genericInstallerPath) {
    RefreshPreview();
  }
}

void GuiState::RefreshPreview() {
  previewDirty = false;
  previewRepoRoot_ = repoRootPath;
  previewInstallerPath_ = genericInstallerPath;
  previewFiles.clear();
  previewLog.clear();
  previewError.clear();

  ks::installer::ManifestParseResult parsed;
  std::string error;
  if (!ks::installer::ParseManifest(model, parsed, error)) {
    previewError = error;
    return;
  }

  nlohmann::json resolvedFiles = nlohmann::json::object();
  const ks::installer::BundleBuilder::LogSink sink = [this](const std::string& line) {
    previewLog.push_back(line);
  };

  const std::filesystem::path installerDir = genericInstallerPath.parent_path();
  if (!ks::installer::BundleBuilder::ResolveFiles(model, parsed.config, repoRootPath, installerDir, resolvedFiles, sink, error)) {
    previewError = error;
  }

  if (resolvedFiles.is_object()) {
    for (auto it = resolvedFiles.begin(); it != resolvedFiles.end(); ++it) {
      if (it->is_string()) {
        previewFiles.push_back(it.key() + "  <-  " + it->get<std::string>());
      } else {
        previewFiles.push_back(it.key());
      }
    }
  } else if (resolvedFiles.is_array()) {
    for (const auto& item : resolvedFiles) {
      previewFiles.push_back(item.is_string() ? item.get<std::string>() : item.dump());
    }
  }
}

bool GuiState::RefreshSigningKeyStatus(std::string& error) {
  signingKeyActive = false;
  signingKeyExpired = false;
  signingKeyFingerprint.clear();

  std::error_code ec;
  const bool hasPrivate = std::filesystem::exists(signingPrivateKeyPath, ec);
  const bool hasPublic = std::filesystem::exists(signingPublicKeyPath, ec);

  if (!hasPrivate || !hasPublic) {
    return true;
  }

  ks::installer::crypto::ByteVector publicBlob;
  if (!ks::installer::crypto::ReadBinaryFile(signingPublicKeyPath.wstring(), publicBlob, error)) {
    return false;
  }

  signingKeyFingerprint = Sha256HexUpper(publicBlob);
  signingKeyActive = true;

  const auto writeTime = std::filesystem::last_write_time(signingPrivateKeyPath, ec);
  if (!ec) {
    const auto now = std::chrono::file_clock::now();
    const auto keyAge = now - writeTime;
    const auto maxAge = std::chrono::hours(24 * 365);
    signingKeyExpired = keyAge > maxAge;
  }

  return true;
}

bool GuiState::GenerateSigningKeyPair(bool overwrite, std::string& error) {
  const std::filesystem::path keyDirectory = signingPrivateKeyPath.parent_path();

  std::error_code ec;
  if (!overwrite && (std::filesystem::exists(signingPrivateKeyPath, ec) || std::filesystem::exists(signingPublicKeyPath, ec))) {
    error = "Signing key pair already exists. Use regenerate to overwrite.";
    return false;
  }

  std::filesystem::create_directories(keyDirectory, ec);
  if (ec) {
    error = "Unable to create key directory: " + ec.message();
    return false;
  }

  ks::installer::crypto::ByteVector publicBlob;
  ks::installer::crypto::ByteVector privateBlob;

  // RSA-3072, the same size the CLI configurator generates.
  if (!ks::installer::crypto::GenerateRsaKeyPair(3072, publicBlob, privateBlob, error)) {
    return false;
  }

  if (!ks::installer::crypto::WriteBinaryFile(signingPrivateKeyPath.wstring(), privateBlob, error)) {
    return false;
  }
  if (!ks::installer::crypto::WriteBinaryFile(signingPublicKeyPath.wstring(), publicBlob, error)) {
    return false;
  }

  ks::installer::FileManager fileManager;
  std::string aclError;
  if (!fileManager.SetSecureACL(keyDirectory.wstring(), aclError)) {
    error = "Key directory ACL hardening failed: " + aclError;
    return false;
  }
  if (!fileManager.SetSecureACL(signingPrivateKeyPath.wstring(), aclError)) {
    error = "Private key ACL hardening failed: " + aclError;
    return false;
  }

  promptGenerateSigningKeys = false;
  if (!RefreshSigningKeyStatus(error)) {
    return false;
  }

  return true;
}

bool GuiState::ExportPublicKey(const std::filesystem::path& destinationFolder, std::string& error) const {
  std::error_code ec;
  if (!std::filesystem::exists(signingPublicKeyPath, ec)) {
    error = "No signing public key available to export.";
    return false;
  }

  std::filesystem::create_directories(destinationFolder, ec);
  if (ec) {
    error = "Unable to create destination folder: " + ec.message();
    return false;
  }

  const auto destinationPath = destinationFolder / L"config.pub";
  std::filesystem::copy_file(signingPublicKeyPath, destinationPath, std::filesystem::copy_options::overwrite_existing, ec);
  if (ec) {
    error = "Public key export failed: " + ec.message();
    return false;
  }

  return true;
}

std::string GuiState::GetMaskedPrivateKeyPath() const {
  const std::string full = WideToUtf8(signingPrivateKeyPath.wstring());
  if (full.size() <= 24) {
    return full;
  }

  return full.substr(0, 12) + "..." + full.substr(full.size() - 12);
}

std::string GuiState::GetMaskedManagedKeysDirectory() const {
  const std::string full = WideToUtf8(signingPrivateKeyPath.parent_path().wstring());
  if (full.size() <= 20) {
    return full;
  }

  return full.substr(0, 10) + "..." + full.substr(full.size() - 10);
}

void GuiState::SetStatus(std::string status) {
  std::lock_guard<std::mutex> lock(stateMutex_);
  status_ = std::move(status);
}

std::string GuiState::GetStatus() const {
  std::lock_guard<std::mutex> lock(stateMutex_);
  return status_;
}

std::vector<std::string> GuiState::GetSecretScanFindings() const {
  return secretScanFindings_;
}

bool GuiState::GenerateSecret(SecretFormat format, std::string& out, std::string& error) {
  out.clear();

  ks::installer::crypto::ByteVector bytes;
  if (!ks::installer::crypto::GenerateRandomBytes(32, bytes, error)) {
    return false;
  }

  switch (format) {
    case SecretFormat::Hex32Bytes: {
      static constexpr char kHex[] = "0123456789abcdef";
      out.reserve(bytes.size() * 2);
      for (const std::uint8_t b : bytes) {
        out.push_back(kHex[b >> 4]);
        out.push_back(kHex[b & 0x0F]);
      }
      return true;
    }
    case SecretFormat::Base64Url32Bytes: {
      std::string encoded;
      if (!ks::installer::crypto::Base64Encode(bytes, encoded, error)) {
        return false;
      }
      for (char& ch : encoded) {
        if (ch == '+') {
          ch = '-';
        } else if (ch == '/') {
          ch = '_';
        }
      }
      while (!encoded.empty() && encoded.back() == '=') {
        encoded.pop_back();
      }
      out = std::move(encoded);
      return true;
    }
    case SecretFormat::Password: {
      // 64 symbols, so "byte & 63" is uniform. No quotes, spaces or '#' (safe for .env and mosquitto_passwd).
      static constexpr char kAlphabet[] = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_";
      constexpr std::size_t kPasswordLength = 24;
      out.reserve(kPasswordLength);
      for (std::size_t i = 0; i < kPasswordLength && i < bytes.size(); ++i) {
        out.push_back(kAlphabet[bytes[i] & 0x3F]);
      }
      return true;
    }
  }

  error = "Unknown secret format.";
  return false;
}

std::filesystem::path GuiState::ResolveSettingsPath() {
  wchar_t appDataPath[MAX_PATH]{};
  const DWORD len = GetEnvironmentVariableW(L"APPDATA", appDataPath, static_cast<DWORD>(std::size(appDataPath)));
  if (len == 0 || len >= std::size(appDataPath)) {
    return std::filesystem::path(L"recent-files.json");
  }

  return std::filesystem::path(appDataPath) / L"KioskConfigurator" / L"recent-files.json";
}

std::filesystem::path GuiState::ResolveExecutableDirectory() {
  wchar_t exePath[MAX_PATH]{};
  const DWORD len = GetModuleFileNameW(nullptr, exePath, static_cast<DWORD>(std::size(exePath)));
  if (len == 0 || len >= std::size(exePath)) {
    return {};
  }

  return std::filesystem::path(exePath).parent_path();
}

std::filesystem::path GuiState::ResolveDefaultInstallerPath() {
  const std::filesystem::path exeDir = ResolveExecutableDirectory();
  if (exeDir.empty()) {
    return L"KioskServiceInstaller.exe";
  }

  return exeDir / L"KioskServiceInstaller.exe";
}

std::filesystem::path GuiState::ResolveManagedKeysDirectory() {
  wchar_t programDataPath[MAX_PATH]{};
  const DWORD len = GetEnvironmentVariableW(L"ProgramData", programDataPath, static_cast<DWORD>(std::size(programDataPath)));
  if (len == 0 || len >= std::size(programDataPath)) {
    return std::filesystem::path(L"C:\\ProgramData") / L"KioskConfigurator" / L"keys";
  }

  return std::filesystem::path(programDataPath) / L"KioskConfigurator" / L"keys";
}

std::filesystem::path GuiState::ResolveDefaultRepoRoot() {
  std::vector<std::filesystem::path> startPoints;

  const std::filesystem::path exeDir = ResolveExecutableDirectory();
  if (!exeDir.empty()) {
    startPoints.push_back(exeDir);
  }

  std::error_code ec;
  const std::filesystem::path cwd = std::filesystem::current_path(ec);
  if (!ec && !cwd.empty()) {
    startPoints.push_back(cwd);
  }

  const std::optional<std::filesystem::path> found = ks::installer::BundleBuilder::FindRepoRoot(startPoints);
  return found.value_or(std::filesystem::path{});
}

std::string GuiState::WideToUtf8(const std::wstring& input) {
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

std::wstring GuiState::Utf8ToWide(const std::string& input) {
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

std::string GuiState::Sha256HexUpper(const std::vector<std::uint8_t>& bytes) {
  std::string error;
  ks::installer::crypto::ByteVector hash;
  if (!ks::installer::crypto::Sha256(bytes, hash, error)) {
    return "UNAVAILABLE";
  }

  std::ostringstream oss;
  oss << std::uppercase << std::hex << std::setfill('0');
  for (const std::uint8_t b : hash) {
    oss << std::setw(2) << static_cast<int>(b);
  }

  return oss.str();
}

} // namespace ks::configurator
