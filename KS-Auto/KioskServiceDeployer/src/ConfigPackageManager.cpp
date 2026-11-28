#include "ConfigPackageManager.h"

#include "Logger.h"
#include "ManifestLoader.h"
#include "ProductNames.h"

#include <Windows.h>

#include <cstring>
#include <exception>
#include <filesystem>
#include <fstream>
#include <iterator>

namespace ks::installer {

namespace {

using nlohmann::json;
using crypto::ByteVector;

constexpr std::uint32_t kPackageVersion = 3;
constexpr std::uint8_t kMagic[8] = {'K', 'S', 'P', 'K', 'G', '3', '0', '0'};

// Fingerprint-only packages produced by FP-Auto/FingerprintDeployer: accepted for reading only.
constexpr std::uint32_t kLegacyPackageVersion = 2;
constexpr std::uint8_t kLegacyMagic[8] = {'F', 'P', 'P', 'K', 'G', '2', '0', '0'};

#pragma pack(push, 1)
struct PackageHeader {
  std::uint8_t magic[8];
  std::uint32_t version;
  std::uint32_t publicKeySize;
  std::uint32_t nonceSize;
  std::uint32_t cipherSize;
  std::uint32_t tagSize;
};
#pragma pack(pop)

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

bool ReadUtf8TextFile(const std::wstring& path, std::string& out, std::string& error) {
  std::ifstream in(std::filesystem::path(path), std::ios::binary);
  if (!in.is_open()) {
    error = "Unable to open text file: " + WideToUtf8(path);
    return false;
  }

  std::string text((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());

  // Trim BOM if present.
  if (text.size() >= 3 && static_cast<unsigned char>(text[0]) == 0xEF && static_cast<unsigned char>(text[1]) == 0xBB && static_cast<unsigned char>(text[2]) == 0xBF) {
    text.erase(0, 3);
  }

  out = std::move(text);
  return true;
}

std::wstring AdjacentPath(const std::wstring& basePath, const std::wstring& fileName) {
  return (std::filesystem::path(basePath).parent_path() / fileName).wstring();
}

bool ParseHeader(const ByteVector& pkgBytes, PackageHeader& header, bool& legacyContainer, std::string& error) {
  legacyContainer = false;

  if (pkgBytes.size() < sizeof(PackageHeader)) {
    error = "Package too small: missing header.";
    return false;
  }

  std::memcpy(&header, pkgBytes.data(), sizeof(PackageHeader));

  if (std::memcmp(header.magic, kMagic, sizeof(kMagic)) == 0) {
    if (header.version != kPackageVersion) {
      error = "Unsupported package version.";
      return false;
    }
  } else if (std::memcmp(header.magic, kLegacyMagic, sizeof(kLegacyMagic)) == 0) {
    if (header.version != kLegacyPackageVersion) {
      error = "Unsupported package version.";
      return false;
    }
    legacyContainer = true;
  } else {
    error = "Invalid package magic.";
    return false;
  }

  const std::size_t expected = sizeof(PackageHeader)
      + static_cast<std::size_t>(header.publicKeySize)
      + static_cast<std::size_t>(header.nonceSize)
      + static_cast<std::size_t>(header.cipherSize)
      + static_cast<std::size_t>(header.tagSize);

  if (pkgBytes.size() != expected) {
    error = "Package size mismatch.";
    return false;
  }

  return true;
}

std::string GetStringOr(const json& node, const char* key, const std::string& fallback) {
  if (!node.is_object()) {
    return fallback;
  }
  const auto it = node.find(key);
  if (it == node.end() || !it->is_string()) {
    return fallback;
  }
  return it->get<std::string>();
}

} // namespace

bool ConfigData::IsEnabled(ComponentId id) const {
  return IsEnabled(Component(id).key);
}

bool ConfigData::IsEnabled(std::string_view key) const {
  const auto it = componentEnabled.find(std::string(key));
  if (it != componentEnabled.end()) {
    return it->second;
  }
  const ComponentDescriptor* descriptor = FindComponent(key);
  return descriptor != nullptr && descriptor->enabledByDefault;
}

bool ConfigData::AnyComponentEnabled() const {
  for (const auto& descriptor : Components()) {
    if (IsEnabled(descriptor.id)) {
      return true;
    }
  }
  return false;
}

bool ConfigPackageManager::Load(const std::wstring& pkgPath, std::string& error) {
  configData_ = {};
  extractedFiles_.clear();

  ByteVector pkgBytes;
  if (!crypto::ReadBinaryFile(pkgPath, pkgBytes, error)) {
    return false;
  }

  PackageHeader header{};
  bool legacyContainer = false;
  if (!ParseHeader(pkgBytes, header, legacyContainer, error)) {
    return false;
  }

  std::size_t cursor = sizeof(PackageHeader);
  ByteVector embeddedPublicKey(
      pkgBytes.begin() + static_cast<std::ptrdiff_t>(cursor),
      pkgBytes.begin() + static_cast<std::ptrdiff_t>(cursor + header.publicKeySize));
  cursor += header.publicKeySize;

  if (!VerifySignature(pkgPath, pkgBytes, embeddedPublicKey, error)) {
    return false;
  }

  ByteVector nonce(pkgBytes.begin() + static_cast<std::ptrdiff_t>(cursor), pkgBytes.begin() + static_cast<std::ptrdiff_t>(cursor + header.nonceSize));
  cursor += header.nonceSize;

  ByteVector ciphertext(pkgBytes.begin() + static_cast<std::ptrdiff_t>(cursor), pkgBytes.begin() + static_cast<std::ptrdiff_t>(cursor + header.cipherSize));
  cursor += header.cipherSize;

  ByteVector tag(pkgBytes.begin() + static_cast<std::ptrdiff_t>(cursor), pkgBytes.begin() + static_cast<std::ptrdiff_t>(cursor + header.tagSize));

  ByteVector key;
  if (!ResolveDecryptionKey(pkgPath, key, error)) {
    return false;
  }

  ByteVector plaintext;
  if (!crypto::DecryptAes256Gcm(ciphertext, key, nonce, tag, plaintext, error)) {
    crypto::SecureWipe(key);
    return false;
  }
  crypto::SecureWipe(key);

  json payload;
  try {
    const std::string plaintextJson(plaintext.begin(), plaintext.end());
    payload = json::parse(plaintextJson, nullptr, true, true);
  } catch (const std::exception& ex) {
    error = std::string("Package payload is not valid JSON: ") + ex.what();
    return false;
  }

  if (!ParsePayload(payload, legacyContainer, configData_, error)) {
    return false;
  }

  if (payload.is_object() && payload.contains("files") && payload["files"].is_object()) {
    for (auto it = payload["files"].begin(); it != payload["files"].end(); ++it) {
      if (!it.value().is_string()) {
        error = "Packaged file '" + it.key() + "' is not a base64 string.";
        return false;
      }

      ByteVector bytes;
      std::string decodeError;
      if (!crypto::Base64Decode(it.value().get<std::string>(), bytes, decodeError)) {
        error = "Failed decoding packaged file '" + it.key() + "': " + decodeError;
        return false;
      }

      extractedFiles_.emplace(it.key(), std::move(bytes));
      configData_.packagedFiles.push_back(it.key());
    }
  }

  if (legacyContainer) {
    Logger::Instance().Info("Legacy FPPKG200 package accepted as fingerprint-only.");
  }
  Logger::Instance().Info("Configuration package loaded and verified successfully.");
  return true;
}

ConfigData ConfigPackageManager::GetConfig() const {
  return configData_;
}

bool ConfigPackageManager::ExtractFileToDisk(const std::string& name, const std::wstring& targetPath) {
  const auto it = extractedFiles_.find(name);
  if (it == extractedFiles_.end()) {
    Logger::Instance().Error("Requested file missing from package: " + name);
    return false;
  }

  const std::filesystem::path target(targetPath);
  const std::filesystem::path parent = target.parent_path();
  std::error_code ec;
  if (!parent.empty()) {
    std::filesystem::create_directories(parent, ec);
    if (ec) {
      Logger::Instance().Error("Failed creating target directory for extraction: " + ec.message());
      return false;
    }
  }

  std::ofstream out(target, std::ios::binary | std::ios::trunc);
  if (!out.is_open()) {
    Logger::Instance().Error("Failed opening extraction target for write: " + WideToUtf8(targetPath));
    return false;
  }

  out.write(reinterpret_cast<const char*>(it->second.data()), static_cast<std::streamsize>(it->second.size()));
  if (!out.good()) {
    Logger::Instance().Error("Failed writing extracted file: " + name);
    return false;
  }

  return true;
}

bool ConfigPackageManager::ParsePayload(const json& payload, bool legacyContainer, ConfigData& out, std::string& error) {
  out = ConfigData{};

  if (!payload.is_object()) {
    error = "Package payload must be a JSON object.";
    return false;
  }

  int schemaVersion = 0;
  if (const auto it = payload.find("schema_version"); it != payload.end() && it->is_number_integer()) {
    const long long value = it->get<long long>();
    schemaVersion = value < 0 ? 0 : (value > 1000 ? 1000 : static_cast<int>(value));
  }

  json manifest = payload;
  manifest.erase("files");

  if (legacyContainer || schemaVersion < 3) {
    Logger::Instance().Warn("Package has no schema_version; treating as legacy fingerprint-only payload.");
    // ParseManifest applies the legacy rules (flat env -> shared, fingerprint on, relay off unless the
    // env flags say otherwise, cloudflared_key then cloudflared_token, top-level sdk_architecture).
    manifest.erase("schema_version");
  } else {
    // A v3 payload carries a flat env (already flattened) plus components.*.enabled. Reshape it into the
    // manifest layout so every alias, override and mosquitto rule lives in ManifestLoader only.
    manifest["schema_version"] = 3;

    json flat = json::object();
    if (const auto envIt = payload.find("env"); envIt != payload.end() && !envIt->is_null()) {
      if (!envIt->is_object()) {
        error = "Package env must be an object.";
        return false;
      }
      flat = *envIt;
    }

    json components = json::object();
    if (const auto compIt = payload.find("components"); compIt != payload.end() && compIt->is_object()) {
      components = *compIt;
    }

    for (const auto& descriptor : Components()) {
      const auto flagIt = flat.find(descriptor.enableEnvKey);
      if (flagIt == flat.end()) {
        continue;
      }
      std::string flagText;
      const bool coerced = EnvValueToString(*flagIt, flagText);
      flat.erase(flagIt);

      json& componentNode = components[descriptor.key];
      if (!componentNode.is_object()) {
        componentNode = json::object();
      }
      if (!componentNode.contains("enabled") && coerced) {
        componentNode["enabled"] = ParseFlag(flagText, descriptor.enabledByDefault);
      }
    }

    manifest["components"] = std::move(components);
    manifest["env"] = json{{"shared", std::move(flat)}};
  }

  ManifestParseResult result;
  if (!ParseManifest(manifest, result, error)) {
    return false;
  }

  for (const auto& issue : result.issues) {
    if (issue.severity == IssueSeverity::Error) {
      error = issue.field + ": " + issue.message;
      return false;
    }
  }

  out = std::move(result.config);
  out.packagedFiles.clear();   // filled from the package "files" by the caller
  return true;
}

json ConfigPackageManager::BuildPayload(const ConfigData& config) {
  json payload = json::object();
  payload["schema_version"] = 3;

  const std::string installPath = WideToUtf8(config.installPath);
  payload["install_path"] = installPath.empty() ? WideToUtf8(product::kInstallPathDefault) : installPath;
  payload["service_name"] = config.serviceName.empty() ? std::string(product::kServiceNameDefaultUtf8) : config.serviceName;
  payload["auto_start"] = config.autoStart;
  payload["cloudflared_token"] = config.cloudflaredToken;

  json components = json::object();
  for (const auto& descriptor : Components()) {
    json node = json::object();
    node["enabled"] = config.IsEnabled(descriptor.id);

    if (descriptor.id == ComponentId::Fingerprint) {
      json sdk = json::object();
      sdk["architecture"] = config.sdk.architecture.empty() ? std::string("auto") : config.sdk.architecture;
      sdk["install"] = config.sdk.install;
      node["sdk"] = std::move(sdk);
    }

    if (descriptor.id == ComponentId::Relay) {
      json mosquitto = json::object();
      mosquitto["install_via_choco"] = config.mosquitto.installViaChoco;
      mosquitto["configure_listener"] = config.mosquitto.configureListener;
      const std::string installDir = WideToUtf8(config.mosquitto.installDir);
      mosquitto["install_dir"] = installDir.empty() ? std::string("C:\\Program Files\\mosquitto") : installDir;
      mosquitto["bind_address"] = config.mosquitto.bindAddress.empty() ? std::string("0.0.0.0") : config.mosquitto.bindAddress;
      mosquitto["firewall_rule"] = config.mosquitto.firewallRule;
      node["mosquitto"] = std::move(mosquitto);
    }

    if (descriptor.id == ComponentId::Database) {
      const HubOptions& hub = config.hub;
      node["install_via_choco"] = hub.installViaChoco;
      const std::string appDir = WideToUtf8(hub.appDir);
      node["app_dir"] = appDir.empty() ? WideToUtf8(product::kHubAppDirDefault) : appDir;
      node["cloud_url"] = hub.cloudUrl;
      node["activation_code"] = hub.activationCode;
      node["lan_url"] = hub.lanUrl;
      node["label"] = hub.label;
      node["http_port"] = hub.httpPort;
      node["php_workers"] = hub.phpWorkers;
      node["php_fastcgi_port"] = hub.phpFastcgiPort;
      node["mysql"] = json{
          {"port", hub.mysql.port},
          {"database", hub.mysql.database},
          {"username", hub.mysql.username},
          {"password", hub.mysql.password},
          {"root_password", hub.mysql.rootPassword},
      };
      node["app_archive_sha256"] = hub.appArchiveSha256;
    }

    components[descriptor.key] = std::move(node);
  }
  payload["components"] = std::move(components);

  payload["firewall"] = json{{"manage_rules", config.firewall.manageRules}};

  json overrides = json::object();
  overrides["npm_registry"] = config.overrides.npmRegistry;
  overrides["npm_install_timeout_seconds"] = config.overrides.npmInstallTimeoutSeconds;
  overrides["choco_install_timeout_seconds"] = config.overrides.chocoInstallTimeoutSeconds;
  overrides["cloudflared_install_timeout_seconds"] = config.overrides.cloudflaredInstallTimeoutSeconds;
  overrides["service_startup_delay_seconds"] = config.overrides.serviceStartupDelaySeconds;
  overrides["health_check_timeout_seconds"] = config.overrides.healthCheckTimeoutSeconds;
  overrides["tray_enabled"] = config.overrides.trayEnabled;
  overrides["retire_legacy_fingerprint_service"] = config.overrides.retireLegacyFingerprintService;
  payload["optional_overrides"] = std::move(overrides);

  json env = json::object();
  for (const auto& [key, value] : config.env) {
    env[key] = value;
  }
  for (const auto& descriptor : Components()) {
    env[descriptor.enableEnvKey] = config.IsEnabled(descriptor.id) ? "true" : "false";
  }
  payload["env"] = std::move(env);

  return payload;
}

bool ConfigPackageManager::CreateSignedPackage(
    const ConfigData& config,
    const std::unordered_map<std::string, ByteVector>& files,
    const ByteVector& encryptionKey,
    const ByteVector& signingPrivateKeyBlob,
    const ByteVector& signingPublicKeyBlob,
    const std::wstring& outputPkgPath,
    const std::wstring& outputSigPath,
    std::string& error) {
  if (encryptionKey.size() != 32) {
    error = "Encryption key must be 32 bytes for AES-256-GCM.";
    return false;
  }
  if (signingPublicKeyBlob.empty()) {
    error = "Signing public key blob is required for embedded verification.";
    return false;
  }

  json payload = BuildPayload(config);

  json filesJson = json::object();
  for (const auto& [name, bytes] : files) {
    std::string encoded;
    if (!crypto::Base64Encode(bytes, encoded, error)) {
      error = "Base64 encoding failed for file '" + name + "': " + error;
      return false;
    }
    filesJson[name] = encoded;
  }
  payload["files"] = std::move(filesJson);

  const std::string plainText = payload.dump();
  ByteVector plaintext(plainText.begin(), plainText.end());

  ByteVector nonce;
  if (!crypto::GenerateRandomBytes(12, nonce, error)) {
    return false;
  }

  ByteVector ciphertext;
  ByteVector tag;
  if (!crypto::EncryptAes256Gcm(plaintext, encryptionKey, nonce, ciphertext, tag, error)) {
    return false;
  }

  PackageHeader header{};
  std::memcpy(header.magic, kMagic, sizeof(kMagic));
  header.version = kPackageVersion;
  header.publicKeySize = static_cast<std::uint32_t>(signingPublicKeyBlob.size());
  header.nonceSize = static_cast<std::uint32_t>(nonce.size());
  header.cipherSize = static_cast<std::uint32_t>(ciphertext.size());
  header.tagSize = static_cast<std::uint32_t>(tag.size());

  ByteVector pkgBytes;
  pkgBytes.resize(sizeof(PackageHeader) + signingPublicKeyBlob.size() + nonce.size() + ciphertext.size() + tag.size());

  std::size_t cursor = 0;
  std::memcpy(pkgBytes.data() + cursor, &header, sizeof(PackageHeader));
  cursor += sizeof(PackageHeader);

  std::memcpy(pkgBytes.data() + cursor, signingPublicKeyBlob.data(), signingPublicKeyBlob.size());
  cursor += signingPublicKeyBlob.size();

  std::memcpy(pkgBytes.data() + cursor, nonce.data(), nonce.size());
  cursor += nonce.size();

  std::memcpy(pkgBytes.data() + cursor, ciphertext.data(), ciphertext.size());
  cursor += ciphertext.size();

  std::memcpy(pkgBytes.data() + cursor, tag.data(), tag.size());

  ByteVector signature;
  if (!crypto::SignRsaPssSha256(signingPrivateKeyBlob, pkgBytes, signature, error)) {
    return false;
  }

  if (!crypto::WriteBinaryFile(outputPkgPath, pkgBytes, error)) {
    return false;
  }

  if (!crypto::WriteBinaryFile(outputSigPath, signature, error)) {
    return false;
  }

  return true;
}

bool ConfigPackageManager::VerifySignature(
    const std::wstring& pkgPath,
    const ByteVector& pkgBytes,
    const ByteVector& embeddedPublicKey,
    std::string& error) const {
  const std::wstring defaultSignaturePath = AdjacentPath(pkgPath, L"config.sig");
  const std::wstring fallbackSignaturePath = pkgPath + L".sig";

  ByteVector signature;
  if (!crypto::ReadBinaryFile(defaultSignaturePath, signature, error)) {
    if (!crypto::ReadBinaryFile(fallbackSignaturePath, signature, error)) {
      error = "Unable to load config.sig or config.pkg.sig next to package.";
      return false;
    }
  }

  ByteVector publicKey = embeddedPublicKey;
  if (publicKey.empty()) {
    const std::wstring publicKeyPath = AdjacentPath(pkgPath, L"config.pub");
    if (!crypto::ReadBinaryFile(publicKeyPath, publicKey, error)) {
      error = "Unable to load public verification key (embedded key missing and config.pub not found).";
      return false;
    }
  }

  if (!crypto::VerifyRsaPssSha256(publicKey, pkgBytes, signature, error)) {
    error = "Package signature verification failed: " + error;
    return false;
  }

  return true;
}

bool ConfigPackageManager::ResolveDecryptionKey(const std::wstring& pkgPath, ByteVector& keyOut, std::string& error) const {
  wchar_t envBuffer[1024]{};
  const DWORD envLen = GetEnvironmentVariableW(product::kPackageKeyEnvVar, envBuffer, static_cast<DWORD>(std::size(envBuffer)));
  if (envLen > 0 && envLen < std::size(envBuffer)) {
    const std::string keyB64 = WideToUtf8(std::wstring(envBuffer, envLen));
    if (!crypto::Base64Decode(keyB64, keyOut, error)) {
      error = "KS_DEPLOYER_KEY_B64 exists but is invalid base64.";
      return false;
    }
  } else {
    const std::wstring keyPath = AdjacentPath(pkgPath, L"config.key");
    std::string keyB64;
    if (!ReadUtf8TextFile(keyPath, keyB64, error)) {
      error = "Missing decryption key. Set KS_DEPLOYER_KEY_B64 or place config.key next to config.pkg.";
      return false;
    }

    if (!crypto::Base64Decode(keyB64, keyOut, error)) {
      error = "config.key is not valid base64.";
      return false;
    }
  }

  if (keyOut.size() != 32) {
    error = "Resolved decryption key must be exactly 32 bytes.";
    return false;
  }

  return true;
}

} // namespace ks::installer
