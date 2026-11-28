#include "ConfigPackageManager.h"

#include "ComponentCatalog.h"
#include "CryptoUtils.h"
#include "ProductNames.h"

#include <Windows.h>

#include <gtest/gtest.h>
#include <nlohmann/json.hpp>

#include <algorithm>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <iterator>
#include <string>
#include <unordered_map>
#include <vector>

namespace ks::installer {

namespace {

using nlohmann::json;
using crypto::ByteVector;

constexpr const char* kMissingKeyMessage = "Missing decryption key. Set KS_DEPLOYER_KEY_B64 or place config.key next to config.pkg.";
constexpr const char* kInvalidKeyEnvMessage = "KS_DEPLOYER_KEY_B64 exists but is invalid base64.";
constexpr std::size_t kHeaderSize = 28;   // magic[8] + five uint32 sizes

// Throw-away folder under %TEMP%; removed with everything in it when the object dies.
class TempDir {
public:
  explicit TempDir(const char* stem) {
    const auto stamp = std::chrono::steady_clock::now().time_since_epoch().count();
    path_ = std::filesystem::temp_directory_path() / ("ks-pkg-" + std::string(stem) + "-" + std::to_string(stamp));
    std::error_code ec;
    std::filesystem::create_directories(path_, ec);
  }
  ~TempDir() {
    std::error_code ec;
    std::filesystem::remove_all(path_, ec);
  }
  TempDir(const TempDir&) = delete;
  TempDir& operator=(const TempDir&) = delete;

  [[nodiscard]] std::wstring File(const wchar_t* name) const { return (path_ / name).wstring(); }
  [[nodiscard]] const std::filesystem::path& path() const { return path_; }

private:
  std::filesystem::path path_;
};

// Sets (or, with nullptr, removes) KS_DEPLOYER_KEY_B64 for one scope and restores the previous state,
// so a developer shell that exports the variable cannot change the outcome.
class ScopedKeyEnv {
public:
  explicit ScopedKeyEnv(const wchar_t* value) {
    wchar_t buffer[4096]{};
    const DWORD length = GetEnvironmentVariableW(product::kPackageKeyEnvVar, buffer, static_cast<DWORD>(std::size(buffer)));
    if (length > 0 && length < std::size(buffer)) {
      previous_ = std::wstring(buffer, length);
      hadPrevious_ = true;
    }
    SetEnvironmentVariableW(product::kPackageKeyEnvVar, value);
  }
  ~ScopedKeyEnv() {
    SetEnvironmentVariableW(product::kPackageKeyEnvVar, hadPrevious_ ? previous_.c_str() : nullptr);
  }
  ScopedKeyEnv(const ScopedKeyEnv&) = delete;
  ScopedKeyEnv& operator=(const ScopedKeyEnv&) = delete;

private:
  std::wstring previous_;
  bool hadPrevious_{false};
};

struct SigningKeys {
  ByteVector publicBlob;
  ByteVector privateBlob;
};

bool MakeSigningKeys(SigningKeys& keys, std::string& error) {
  return crypto::GenerateRsaKeyPair(2048, keys.publicBlob, keys.privateBlob, error);
}

bool MakeEncryptionKey(ByteVector& key, std::string& error) {
  return crypto::GenerateRandomBytes(32, key, error);
}

std::string Base64NoLineBreaks(const ByteVector& bytes, std::string& error) {
  std::string encoded;
  if (!crypto::Base64Encode(bytes, encoded, error)) {
    return {};
  }
  encoded.erase(std::remove(encoded.begin(), encoded.end(), '\r'), encoded.end());
  encoded.erase(std::remove(encoded.begin(), encoded.end(), '\n'), encoded.end());
  return encoded;
}

bool WriteKeyFile(const std::wstring& path, const ByteVector& key, std::string& error) {
  const std::string encoded = Base64NoLineBreaks(key, error);
  if (encoded.empty()) {
    return false;
  }
  return crypto::WriteBinaryFile(path, ByteVector(encoded.begin(), encoded.end()), error);
}

ByteVector Bytes(const std::string& text) {
  return ByteVector(text.begin(), text.end());
}

std::unordered_map<std::string, ByteVector> SampleFiles() {
  return {
      {"package.json", Bytes(R"({"name":"kiosk-service","private":true})")},
      {"src/index.mjs", Bytes("console.log('kiosk-service test fixture');\n")},
      {"images/favicon.ico", ByteVector{0x00, 0x00, 0x01, 0x00, 0xFF, 0xFE, 0x7F, 0x80}},
  };
}

// A fully populated v3 configuration with obviously fake secrets.
ConfigData SampleConfig() {
  ConfigData config;
  config.installPath = L"D:\\Kiosk";
  config.serviceName = "GymKiosk-Test";
  config.autoStart = false;
  config.cloudflaredToken = "";
  config.componentEnabled = {{"fingerprint", true}, {"relay", true}};
  config.sdk.architecture = "x64";
  config.sdk.install = true;
  config.mosquitto.installViaChoco = false;
  config.mosquitto.configureListener = true;
  config.mosquitto.installDir = L"D:\\Mosquitto";
  config.mosquitto.bindAddress = "0.0.0.0";
  config.mosquitto.firewallRule = false;
  config.firewall.manageRules = false;
  config.overrides.npmRegistry = "https://registry.example.test";
  config.overrides.npmInstallTimeoutSeconds = 700;
  config.overrides.chocoInstallTimeoutSeconds = 1300;
  config.overrides.cloudflaredInstallTimeoutSeconds = 130;
  config.overrides.serviceStartupDelaySeconds = 3;
  config.overrides.healthCheckTimeoutSeconds = 70;
  config.overrides.trayEnabled = false;
  config.overrides.retireLegacyFingerprintService = false;
  config.env = {
      {"FINGERPRINT_SERVICE_HOST", "127.0.0.1"},
      {"FINGERPRINT_SERVICE_PORT", "8765"},
      {"FINGERPRINT_ENGINE_PORT", "8766"},
      {"FINGERPRINT_ENGINE_API_KEY", "test-engine-key-0123456789abcdef"},
      {"RELAY_GATEWAY_HOST", "0.0.0.0"},
      {"RELAY_GATEWAY_PORT", "8787"},
      {"RELAY_GATEWAY_TOKEN", "test-relay-token-0123456789"},
      {"MQTT_HOST", "127.0.0.1"},
      {"MQTT_PORT", "1884"},
      {"MQTT_USERNAME", "gym_relay"},
      {"MQTT_PASSWORD", "test-broker-password"},
      {"DPUDD_PATH", "C:\\Program Files\\DigitalPersona\\Bin"},
  };
  // The loader derives these from env; set them so the sample equals what Load() produces.
  config.mosquitto.port = 1884;
  config.mosquitto.username = "gym_relay";
  config.mosquitto.password = "test-broker-password";
  return config;
}

// The flattened env the loader produces for a config: its values plus the two component flags.
EnvMap ExpectedEnv(const ConfigData& config) {
  EnvMap env = config.env;
  for (const auto& descriptor : Components()) {
    env[descriptor.enableEnvKey] = config.IsEnabled(descriptor.id) ? "true" : "false";
  }
  return env;
}

void ExpectSampleConfig(const ConfigData& actual, const ConfigData& expected) {
  EXPECT_EQ(actual.schemaVersion, 3);
  EXPECT_EQ(actual.installPath, expected.installPath);
  EXPECT_EQ(actual.serviceName, expected.serviceName);
  EXPECT_EQ(actual.autoStart, expected.autoStart);
  EXPECT_EQ(actual.cloudflaredToken, expected.cloudflaredToken);
  EXPECT_EQ(actual.HasCloudflared(), expected.HasCloudflared());
  EXPECT_EQ(actual.IsEnabled(ComponentId::Fingerprint), expected.IsEnabled(ComponentId::Fingerprint));
  EXPECT_EQ(actual.IsEnabled(ComponentId::Relay), expected.IsEnabled(ComponentId::Relay));
  EXPECT_EQ(actual.AnyComponentEnabled(), expected.AnyComponentEnabled());

  EXPECT_EQ(actual.sdk.architecture, expected.sdk.architecture);
  EXPECT_EQ(actual.sdk.install, expected.sdk.install);

  EXPECT_EQ(actual.mosquitto.installViaChoco, expected.mosquitto.installViaChoco);
  EXPECT_EQ(actual.mosquitto.configureListener, expected.mosquitto.configureListener);
  EXPECT_EQ(actual.mosquitto.installDir, expected.mosquitto.installDir);
  EXPECT_EQ(actual.mosquitto.bindAddress, expected.mosquitto.bindAddress);
  EXPECT_EQ(actual.mosquitto.firewallRule, expected.mosquitto.firewallRule);
  EXPECT_EQ(actual.mosquitto.port, expected.mosquitto.port);
  EXPECT_EQ(actual.mosquitto.username, expected.mosquitto.username);
  EXPECT_EQ(actual.mosquitto.password, expected.mosquitto.password);

  EXPECT_EQ(actual.firewall.manageRules, expected.firewall.manageRules);

  EXPECT_EQ(actual.overrides.npmRegistry, expected.overrides.npmRegistry);
  EXPECT_EQ(actual.overrides.npmInstallTimeoutSeconds, expected.overrides.npmInstallTimeoutSeconds);
  EXPECT_EQ(actual.overrides.chocoInstallTimeoutSeconds, expected.overrides.chocoInstallTimeoutSeconds);
  EXPECT_EQ(actual.overrides.cloudflaredInstallTimeoutSeconds, expected.overrides.cloudflaredInstallTimeoutSeconds);
  EXPECT_EQ(actual.overrides.serviceStartupDelaySeconds, expected.overrides.serviceStartupDelaySeconds);
  EXPECT_EQ(actual.overrides.healthCheckTimeoutSeconds, expected.overrides.healthCheckTimeoutSeconds);
  EXPECT_EQ(actual.overrides.trayEnabled, expected.overrides.trayEnabled);
  EXPECT_EQ(actual.overrides.retireLegacyFingerprintService, expected.overrides.retireLegacyFingerprintService);

  EXPECT_EQ(actual.env, ExpectedEnv(expected));
}

bool WriteSignedPackage(
    const TempDir& dir,
    const ConfigData& config,
    const std::unordered_map<std::string, ByteVector>& files,
    const ByteVector& key,
    const SigningKeys& keys,
    std::string& error) {
  return ConfigPackageManager::CreateSignedPackage(
      config, files, key, keys.privateBlob, keys.publicBlob, dir.File(L"config.pkg"), dir.File(L"config.sig"), error);
}

void AppendUInt32(ByteVector& out, std::uint32_t value) {
  for (int shift = 0; shift < 32; shift += 8) {
    out.push_back(static_cast<std::uint8_t>((value >> shift) & 0xFFu));
  }
}

std::uint32_t ReadUInt32(const ByteVector& bytes, std::size_t offset) {
  std::uint32_t value = 0;
  for (int i = 3; i >= 0; --i) {
    value = (value << 8) | static_cast<std::uint32_t>(bytes[offset + static_cast<std::size_t>(i)]);
  }
  return value;
}

void AppendMagic(ByteVector& out, const char* magic) {
  for (std::size_t i = 0; i < 8; ++i) {
    out.push_back(static_cast<std::uint8_t>(magic[i]));
  }
}

bool SignAndWrite(const TempDir& dir, const ByteVector& package, const SigningKeys& keys, std::string& error) {
  ByteVector signature;
  if (!crypto::SignRsaPssSha256(keys.privateBlob, package, signature, error)) {
    return false;
  }
  return crypto::WriteBinaryFile(dir.File(L"config.pkg"), package, error)
      && crypto::WriteBinaryFile(dir.File(L"config.sig"), signature, error);
}

// Builds a container by hand (28-byte header + public key + nonce + ciphertext + tag) and signs it,
// so legacy FPPKG200 containers can be produced without the FP-Auto tooling.
bool WriteRawPackage(
    const TempDir& dir,
    const char* magic,
    std::uint32_t version,
    const json& payload,
    const ByteVector& key,
    const SigningKeys& keys,
    std::string& error) {
  const std::string text = payload.dump();
  const ByteVector plaintext(text.begin(), text.end());

  ByteVector nonce;
  if (!crypto::GenerateRandomBytes(12, nonce, error)) {
    return false;
  }
  ByteVector ciphertext;
  ByteVector tag;
  if (!crypto::EncryptAes256Gcm(plaintext, key, nonce, ciphertext, tag, error)) {
    return false;
  }

  ByteVector package;
  AppendMagic(package, magic);
  AppendUInt32(package, version);
  AppendUInt32(package, static_cast<std::uint32_t>(keys.publicBlob.size()));
  AppendUInt32(package, static_cast<std::uint32_t>(nonce.size()));
  AppendUInt32(package, static_cast<std::uint32_t>(ciphertext.size()));
  AppendUInt32(package, static_cast<std::uint32_t>(tag.size()));
  package.insert(package.end(), keys.publicBlob.begin(), keys.publicBlob.end());
  package.insert(package.end(), nonce.begin(), nonce.end());
  package.insert(package.end(), ciphertext.begin(), ciphertext.end());
  package.insert(package.end(), tag.begin(), tag.end());

  return SignAndWrite(dir, package, keys, error);
}

} // namespace

TEST(ConfigPackageManagerTests, LoadFailsForMissingPackage) {
  ConfigPackageManager manager;
  std::string error;

  const bool ok = manager.Load(L"C:\\does-not-exist\\config.pkg", error);

  EXPECT_FALSE(ok);
  EXPECT_FALSE(error.empty());
}

TEST(ConfigPackageManagerTests, ExtractMissingFileFails) {
  ConfigPackageManager manager;
  EXPECT_FALSE(manager.ExtractFileToDisk("missing.txt", L"C:\\temp\\missing.txt"));
}

TEST(ConfigPackageManagerTests, RoundTrip_CreateSignedPackageThenLoad_V3) {
  ScopedKeyEnv noKeyInEnvironment(nullptr);
  TempDir dir("roundtrip");
  std::string error;

  SigningKeys keys;
  ASSERT_TRUE(MakeSigningKeys(keys, error)) << error;
  ByteVector key;
  ASSERT_TRUE(MakeEncryptionKey(key, error)) << error;
  ASSERT_EQ(key.size(), 32u);

  const ConfigData config = SampleConfig();
  const auto files = SampleFiles();
  ASSERT_TRUE(WriteSignedPackage(dir, config, files, key, keys, error)) << error;
  ASSERT_TRUE(WriteKeyFile(dir.File(L"config.key"), key, error)) << error;

  // The container starts with the v3 magic, never the FP one.
  ByteVector raw;
  ASSERT_TRUE(crypto::ReadBinaryFile(dir.File(L"config.pkg"), raw, error)) << error;
  ASSERT_GE(raw.size(), kHeaderSize);
  EXPECT_EQ(std::string(raw.begin(), raw.begin() + 8), "KSPKG300");
  EXPECT_EQ(ReadUInt32(raw, 8), 3u);

  ConfigPackageManager manager;
  ASSERT_TRUE(manager.Load(dir.File(L"config.pkg"), error)) << error;
  const ConfigData loaded = manager.GetConfig();
  ExpectSampleConfig(loaded, config);

  ASSERT_EQ(loaded.packagedFiles.size(), files.size());
  for (const auto& [name, bytes] : files) {
    EXPECT_NE(std::find(loaded.packagedFiles.begin(), loaded.packagedFiles.end(), name), loaded.packagedFiles.end()) << name;

    const std::wstring target = (dir.path() / "extract" / std::filesystem::path(name)).wstring();
    ASSERT_TRUE(manager.ExtractFileToDisk(name, target)) << name;
    ByteVector extracted;
    ASSERT_TRUE(crypto::ReadBinaryFile(target, extracted, error)) << error;
    EXPECT_EQ(extracted, bytes) << name;
  }
  EXPECT_FALSE(manager.ExtractFileToDisk("not-in-package.txt", dir.File(L"never-written.txt")));

  // Payload shape: flat env with both flags, no "files" (CreateSignedPackage adds that), no broker
  // credentials outside env.
  const json payload = ConfigPackageManager::BuildPayload(config);
  EXPECT_EQ(payload.at("schema_version").get<int>(), 3);
  EXPECT_FALSE(payload.contains("files"));
  EXPECT_EQ(payload.at("env").at("FINGERPRINT_SERVICE_ENABLED").get<std::string>(), "true");
  EXPECT_EQ(payload.at("env").at("RELAY_GATEWAY_ENABLED").get<std::string>(), "true");
  EXPECT_EQ(payload.at("env").at("MQTT_PORT").get<std::string>(), "1884");
  EXPECT_EQ(payload.at("components").at("relay").at("mosquitto").at("install_dir").get<std::string>(), "D:\\Mosquitto");
  EXPECT_FALSE(payload.at("components").at("relay").at("mosquitto").contains("password"));
  EXPECT_FALSE(payload.at("optional_overrides").at("tray_enabled").get<bool>());

  // The wrong key length is rejected before anything is written.
  const ByteVector shortKey(16, 0x11);
  EXPECT_FALSE(ConfigPackageManager::CreateSignedPackage(
      config, files, shortKey, keys.privateBlob, keys.publicBlob, dir.File(L"short.pkg"), dir.File(L"short.sig"), error));
  EXPECT_EQ(error, "Encryption key must be 32 bytes for AES-256-GCM.");
}

TEST(ConfigPackageManagerTests, Load_RejectsUnknownMagic) {
  TempDir dir("magic");
  std::string error;

  ByteVector bogus;
  AppendMagic(bogus, "XXPKG100");
  for (int i = 0; i < 5; ++i) {
    AppendUInt32(bogus, 0);
  }
  ASSERT_EQ(bogus.size(), kHeaderSize);
  ASSERT_TRUE(crypto::WriteBinaryFile(dir.File(L"config.pkg"), bogus, error)) << error;

  ConfigPackageManager manager;
  EXPECT_FALSE(manager.Load(dir.File(L"config.pkg"), error));
  EXPECT_EQ(error, "Invalid package magic.");

  // Too short for a header.
  ASSERT_TRUE(crypto::WriteBinaryFile(dir.File(L"short.pkg"), ByteVector{1, 2, 3}, error)) << error;
  EXPECT_FALSE(manager.Load(dir.File(L"short.pkg"), error));
  EXPECT_EQ(error, "Package too small: missing header.");

  // The v3 magic with a foreign version number.
  ByteVector wrongVersion;
  AppendMagic(wrongVersion, "KSPKG300");
  AppendUInt32(wrongVersion, 2);
  for (int i = 0; i < 4; ++i) {
    AppendUInt32(wrongVersion, 0);
  }
  ASSERT_TRUE(crypto::WriteBinaryFile(dir.File(L"version.pkg"), wrongVersion, error)) << error;
  EXPECT_FALSE(manager.Load(dir.File(L"version.pkg"), error));
  EXPECT_EQ(error, "Unsupported package version.");
}

TEST(ConfigPackageManagerTests, Load_AcceptsLegacyMagicAsFingerprintOnly) {
  ScopedKeyEnv noKeyInEnvironment(nullptr);
  TempDir dir("legacy");
  std::string error;

  SigningKeys keys;
  ASSERT_TRUE(MakeSigningKeys(keys, error)) << error;
  ByteVector key;
  ASSERT_TRUE(MakeEncryptionKey(key, error)) << error;

  // The payload an FP-Auto FingerprintDeployer wrote: flat env, legacy aliases, no schema_version.
  json payload = json::object();
  payload["install_path"] = "C:\\FingerprintService";
  payload["service_name"] = "GymFingerprintService";
  payload["cloudflared_key"] = "legacy-tunnel-token-placeholder";
  payload["sdk_architecture"] = "x86";
  payload["env"]["FINGERPRINT_ENGINE_API_KEY"] = "legacy-engine-key-placeholder";
  payload["env"]["FINGERPRINT_SERVICE_PORT"] = "8765";
  payload["env"]["FINGERPRINT_ENGINE_PORT"] = "8766";
  payload["optional_overrides"]["max_npm_install_timeout_seconds"] = 900;
  std::string encodedServerJs;
  ASSERT_TRUE(crypto::Base64Encode(Bytes("// legacy fixture"), encodedServerJs, error)) << error;
  payload["files"]["server.js"] = encodedServerJs;

  ASSERT_TRUE(WriteRawPackage(dir, "FPPKG200", 2, payload, key, keys, error)) << error;
  ASSERT_TRUE(WriteKeyFile(dir.File(L"config.key"), key, error)) << error;

  ConfigPackageManager manager;
  ASSERT_TRUE(manager.Load(dir.File(L"config.pkg"), error)) << error;
  const ConfigData config = manager.GetConfig();

  EXPECT_EQ(config.schemaVersion, 3);
  EXPECT_EQ(config.installPath, L"C:\\FingerprintService");
  EXPECT_EQ(config.serviceName, "GymFingerprintService");
  EXPECT_TRUE(config.IsEnabled(ComponentId::Fingerprint));
  EXPECT_FALSE(config.IsEnabled(ComponentId::Relay)) << "legacy packages never enable the relay";
  EXPECT_EQ(config.env.at("FINGERPRINT_SERVICE_ENABLED"), "true");
  EXPECT_EQ(config.env.at("RELAY_GATEWAY_ENABLED"), "false");
  EXPECT_EQ(config.env.at("FINGERPRINT_ENGINE_API_KEY"), "legacy-engine-key-placeholder");
  EXPECT_EQ(config.env.at("FINGERPRINT_SERVICE_PORT"), "8765");
  EXPECT_EQ(config.cloudflaredToken, "legacy-tunnel-token-placeholder");
  EXPECT_EQ(config.sdk.architecture, "x86");
  EXPECT_EQ(config.overrides.npmInstallTimeoutSeconds, 900);
  ASSERT_EQ(config.packagedFiles.size(), 1u);
  EXPECT_EQ(config.packagedFiles[0], "server.js");
  EXPECT_TRUE(manager.ExtractFileToDisk("server.js", dir.File(L"server.js")));

  // The legacy magic is accepted with version 2 only.
  TempDir wrongVersion("legacy-version");
  ASSERT_TRUE(WriteRawPackage(wrongVersion, "FPPKG200", 3, payload, key, keys, error)) << error;
  ASSERT_TRUE(WriteKeyFile(wrongVersion.File(L"config.key"), key, error)) << error;
  EXPECT_FALSE(manager.Load(wrongVersion.File(L"config.pkg"), error));
  EXPECT_EQ(error, "Unsupported package version.");
}

TEST(ConfigPackageManagerTests, ParsePayload_LegacyV2) {
  json payload = json::object();
  payload["install_path"] = "C:\\FingerprintService";
  payload["service_name"] = "GymFingerprintService";
  payload["cloudflared_key"] = "legacy-tunnel-token-placeholder";
  payload["env"]["FINGERPRINT_ENGINE_API_KEY"] = "legacy-engine-key-placeholder";
  payload["env"]["FINGERPRINT_SERVICE_PORT"] = "8765";
  payload["files"]["server.js"] = "Ly8gaWdub3JlZA==";

  ConfigData out;
  std::string error;
  ASSERT_TRUE(ConfigPackageManager::ParsePayload(payload, true, out, error)) << error;

  EXPECT_EQ(out.schemaVersion, 3);
  EXPECT_EQ(out.installPath, L"C:\\FingerprintService");
  EXPECT_EQ(out.serviceName, "GymFingerprintService");
  EXPECT_TRUE(out.IsEnabled(ComponentId::Fingerprint));
  EXPECT_FALSE(out.IsEnabled(ComponentId::Relay));
  EXPECT_EQ(out.env.at("FINGERPRINT_SERVICE_ENABLED"), "true");
  EXPECT_EQ(out.env.at("RELAY_GATEWAY_ENABLED"), "false");
  EXPECT_EQ(out.env.at("FINGERPRINT_ENGINE_API_KEY"), "legacy-engine-key-placeholder");
  EXPECT_EQ(out.cloudflaredToken, "legacy-tunnel-token-placeholder");
  EXPECT_EQ(out.sdk.architecture, "auto");
  EXPECT_EQ(out.mosquitto.port, 1883);
  EXPECT_TRUE(out.mosquitto.username.empty());
  EXPECT_TRUE(out.packagedFiles.empty()) << "files are attached by Load, not ParsePayload";

  // The flat env flags win over the fingerprint-only default and leave the env group.
  json relayOn = payload;
  relayOn["env"]["FINGERPRINT_SERVICE_ENABLED"] = "off";
  relayOn["env"]["RELAY_GATEWAY_ENABLED"] = "1";
  relayOn["env"]["RELAY_GATEWAY_TOKEN"] = "legacy-relay-token-placeholder";
  ASSERT_TRUE(ConfigPackageManager::ParsePayload(relayOn, true, out, error)) << error;
  EXPECT_FALSE(out.IsEnabled(ComponentId::Fingerprint));
  EXPECT_TRUE(out.IsEnabled(ComponentId::Relay));
  EXPECT_EQ(out.env.at("FINGERPRINT_SERVICE_ENABLED"), "false");
  EXPECT_EQ(out.env.at("RELAY_GATEWAY_ENABLED"), "true");
  EXPECT_EQ(out.env.at("RELAY_GATEWAY_TOKEN"), "legacy-relay-token-placeholder");

  // A v3 container whose payload lacks schema_version (or carries 2) follows the same legacy rules.
  ASSERT_TRUE(ConfigPackageManager::ParsePayload(payload, false, out, error)) << error;
  EXPECT_TRUE(out.IsEnabled(ComponentId::Fingerprint));
  EXPECT_FALSE(out.IsEnabled(ComponentId::Relay));

  json v2 = payload;
  v2["schema_version"] = 2;
  ASSERT_TRUE(ConfigPackageManager::ParsePayload(v2, false, out, error)) << error;
  EXPECT_FALSE(out.IsEnabled(ComponentId::Relay));

  EXPECT_FALSE(ConfigPackageManager::ParsePayload(json::array(), false, out, error));
  EXPECT_EQ(error, "Package payload must be a JSON object.");
}

TEST(ConfigPackageManagerTests, ParsePayload_V3UnknownKeysIgnored) {
  const ConfigData sample = SampleConfig();

  json payload = ConfigPackageManager::BuildPayload(sample);
  payload["future_setting"] = json{{"nested", true}};
  payload["components"]["fingerprint"]["colour"] = "blue";
  payload["components"]["extra_component"] = json{{"enabled", true}};
  payload["components"]["relay"]["mosquitto"]["unknown_flag"] = false;
  payload["optional_overrides"]["unknown_timeout_seconds"] = 5;
  payload["firewall"]["unknown"] = "x";
  payload["files"] = json{{"ignored.txt", "aWdub3JlZA=="}};

  ConfigData out;
  std::string error;
  ASSERT_TRUE(ConfigPackageManager::ParsePayload(payload, false, out, error)) << error;
  ExpectSampleConfig(out, sample);
  EXPECT_TRUE(out.packagedFiles.empty());

  // Without a components block the env flag alone selects the component.
  json flagsOnly = ConfigPackageManager::BuildPayload(sample);
  flagsOnly.erase("components");
  flagsOnly["env"]["RELAY_GATEWAY_ENABLED"] = "false";
  ASSERT_TRUE(ConfigPackageManager::ParsePayload(flagsOnly, false, out, error)) << error;
  EXPECT_TRUE(out.IsEnabled(ComponentId::Fingerprint));
  EXPECT_FALSE(out.IsEnabled(ComponentId::Relay));
  EXPECT_EQ(out.env.at("RELAY_GATEWAY_ENABLED"), "false");
  EXPECT_EQ(out.sdk.architecture, "auto") << "no components block: SDK defaults apply";

  // components.*.enabled wins over a contradicting env flag.
  json conflict = ConfigPackageManager::BuildPayload(sample);
  conflict["env"]["RELAY_GATEWAY_ENABLED"] = "false";
  ASSERT_TRUE(ConfigPackageManager::ParsePayload(conflict, false, out, error)) << error;
  EXPECT_TRUE(out.IsEnabled(ComponentId::Relay));
  EXPECT_EQ(out.env.at("RELAY_GATEWAY_ENABLED"), "true");

  // Error-severity manifest issues fail the payload (Lot C1 report, section c).
  json badName = ConfigPackageManager::BuildPayload(sample);
  badName["service_name"] = "bad name!";
  EXPECT_FALSE(ConfigPackageManager::ParsePayload(badName, false, out, error));
  EXPECT_NE(error.find("service_name"), std::string::npos) << error;
}

TEST(ConfigPackageManagerTests, ParsePayload_EnvValueCoercion) {
  json payload = json::object();
  payload["schema_version"] = 3;
  payload["install_path"] = "C:\\GymKioskService";
  payload["service_name"] = "GymKioskService";

  json env = json::object();
  env["RELAY_GATEWAY_PORT"] = 8787;
  env["FINGERPRINT_SERVICE_SIMULATION"] = true;
  env["FINGERPRINT_ENGINE_ALLOW_NO_AUTH"] = false;
  env["FINGERPRINT_ENGINE_MATCH_THRESHOLD"] = 0.5;
  env["DPUDD_PATH"] = nullptr;
  env["KIOSK_SERVICE_LOG_DIR"] = "   ";
  env["FINGERPRINT_MIN_QUALITY"] = " 40 ";
  env["FINGERPRINT_SERVICE_ENABLED"] = false;
  payload["env"] = env;

  ConfigData out;
  std::string error;
  ASSERT_TRUE(ConfigPackageManager::ParsePayload(payload, false, out, error)) << error;

  EXPECT_EQ(out.env.at("RELAY_GATEWAY_PORT"), "8787");
  EXPECT_EQ(out.env.at("FINGERPRINT_SERVICE_SIMULATION"), "true");
  EXPECT_EQ(out.env.at("FINGERPRINT_ENGINE_ALLOW_NO_AUTH"), "false");
  EXPECT_EQ(out.env.at("FINGERPRINT_ENGINE_MATCH_THRESHOLD"), "0.5");
  EXPECT_EQ(out.env.count("DPUDD_PATH"), 0u) << "null becomes empty and is dropped";
  EXPECT_EQ(out.env.count("KIOSK_SERVICE_LOG_DIR"), 0u) << "blank values are dropped";
  EXPECT_EQ(out.env.at("FINGERPRINT_MIN_QUALITY"), "40") << "values are trimmed";
  EXPECT_FALSE(out.IsEnabled(ComponentId::Fingerprint)) << "a JSON bool flag is coerced before it selects the component";
  EXPECT_EQ(out.env.at("FINGERPRINT_SERVICE_ENABLED"), "false");
  EXPECT_EQ(out.env.at("RELAY_GATEWAY_ENABLED"), "true");
  EXPECT_EQ(out.mosquitto.port, 1883);

  json objectValue = payload;
  objectValue["env"]["BROKEN"] = json{{"nested", 1}};
  EXPECT_FALSE(ConfigPackageManager::ParsePayload(objectValue, false, out, error));
  EXPECT_EQ(error, "Env value 'BROKEN' must be a string.");

  json arrayValue = payload;
  arrayValue["env"]["LIST"] = json::array({1, 2});
  EXPECT_FALSE(ConfigPackageManager::ParsePayload(arrayValue, false, out, error));
  EXPECT_EQ(error, "Env value 'LIST' must be a string.");

  json notObject = payload;
  notObject["env"] = "RELAY_GATEWAY_PORT=8787";
  EXPECT_FALSE(ConfigPackageManager::ParsePayload(notObject, false, out, error));
  EXPECT_EQ(error, "Package env must be an object.");

  json badKey = payload;
  badKey["env"]["9BAD"] = "x";
  EXPECT_FALSE(ConfigPackageManager::ParsePayload(badKey, false, out, error));
  EXPECT_EQ(error, "Env key '9BAD' is not a valid variable name.");
}

TEST(ConfigPackageManagerTests, Load_FailsWhenKeyMissing) {
  TempDir dir("nokey");
  std::string error;

  SigningKeys keys;
  ASSERT_TRUE(MakeSigningKeys(keys, error)) << error;
  ByteVector key;
  ASSERT_TRUE(MakeEncryptionKey(key, error)) << error;
  ASSERT_TRUE(WriteSignedPackage(dir, SampleConfig(), SampleFiles(), key, keys, error)) << error;
  // Deliberately no config.key beside the package.

  ConfigPackageManager manager;
  {
    ScopedKeyEnv unset(nullptr);
    EXPECT_FALSE(manager.Load(dir.File(L"config.pkg"), error));
    EXPECT_EQ(error, kMissingKeyMessage);
  }
  {
    ScopedKeyEnv invalid(L"!!not-base64!!");
    EXPECT_FALSE(manager.Load(dir.File(L"config.pkg"), error));
    EXPECT_EQ(error, kInvalidKeyEnvMessage);
  }
  {
    // Valid base64 of 16 bytes: decodes, but is not an AES-256 key.
    ScopedKeyEnv shortKey(L"AAECAwQFBgcICQoLDA0ODw==");
    EXPECT_FALSE(manager.Load(dir.File(L"config.pkg"), error));
    EXPECT_EQ(error, "Resolved decryption key must be exactly 32 bytes.");
  }
  {
    // The FP variable name is not honoured.
    ScopedKeyEnv unset(nullptr);
    const std::string encoded = Base64NoLineBreaks(key, error);
    ASSERT_FALSE(encoded.empty()) << error;
    const std::wstring wideEncoded(encoded.begin(), encoded.end());
    SetEnvironmentVariableW(L"FP_DEPLOYER_KEY_B64", wideEncoded.c_str());
    EXPECT_FALSE(manager.Load(dir.File(L"config.pkg"), error));
    EXPECT_EQ(error, kMissingKeyMessage);
    SetEnvironmentVariableW(L"FP_DEPLOYER_KEY_B64", nullptr);
  }
  {
    // KS_DEPLOYER_KEY_B64 with the right key loads without any config.key file.
    const std::string encoded = Base64NoLineBreaks(key, error);
    ASSERT_FALSE(encoded.empty()) << error;
    const std::wstring wideEncoded(encoded.begin(), encoded.end());
    ScopedKeyEnv valid(wideEncoded.c_str());
    EXPECT_TRUE(manager.Load(dir.File(L"config.pkg"), error)) << error;
    EXPECT_EQ(manager.GetConfig().serviceName, "GymKiosk-Test");
  }
}

TEST(ConfigPackageManagerTests, Load_CorruptCiphertextFails) {
  ScopedKeyEnv noKeyInEnvironment(nullptr);
  TempDir dir("corrupt");
  std::string error;

  SigningKeys keys;
  ASSERT_TRUE(MakeSigningKeys(keys, error)) << error;
  ByteVector key;
  ASSERT_TRUE(MakeEncryptionKey(key, error)) << error;
  ASSERT_TRUE(WriteSignedPackage(dir, SampleConfig(), SampleFiles(), key, keys, error)) << error;
  ASSERT_TRUE(WriteKeyFile(dir.File(L"config.key"), key, error)) << error;

  ByteVector package;
  ASSERT_TRUE(crypto::ReadBinaryFile(dir.File(L"config.pkg"), package, error)) << error;
  ByteVector originalSignature;
  ASSERT_TRUE(crypto::ReadBinaryFile(dir.File(L"config.sig"), originalSignature, error)) << error;
  ASSERT_GT(package.size(), kHeaderSize);

  const std::size_t publicKeySize = ReadUInt32(package, 12);
  const std::size_t nonceSize = ReadUInt32(package, 16);
  const std::size_t cipherSize = ReadUInt32(package, 20);
  ASSERT_GT(cipherSize, 0u);
  const std::size_t firstCipherByte = kHeaderSize + publicKeySize + nonceSize;
  ASSERT_LT(firstCipherByte, package.size());

  ConfigPackageManager manager;
  ASSERT_TRUE(manager.Load(dir.File(L"config.pkg"), error)) << "the untouched package must load: " << error;

  // Flip one ciphertext byte and re-sign: the signature verifies, AES-GCM authentication does not.
  ByteVector tampered = package;
  tampered[firstCipherByte] ^= 0x5A;
  ASSERT_TRUE(SignAndWrite(dir, tampered, keys, error)) << error;
  EXPECT_FALSE(manager.Load(dir.File(L"config.pkg"), error));
  EXPECT_FALSE(error.empty());
  EXPECT_EQ(error.find("signature"), std::string::npos) << "the failure must come from decryption, not the signature check: " << error;
  EXPECT_NE(error, kMissingKeyMessage);

  // The same tampering without re-signing is caught by the signature check first.
  ASSERT_TRUE(crypto::WriteBinaryFile(dir.File(L"config.pkg"), tampered, error)) << error;
  ASSERT_TRUE(crypto::WriteBinaryFile(dir.File(L"config.sig"), originalSignature, error)) << error;
  EXPECT_FALSE(manager.Load(dir.File(L"config.pkg"), error));
  EXPECT_NE(error.find("Package signature verification failed"), std::string::npos) << error;

  // A package whose declared sizes do not add up is refused before any crypto runs.
  ByteVector truncated(package.begin(), package.end() - 1);
  ASSERT_TRUE(crypto::WriteBinaryFile(dir.File(L"config.pkg"), truncated, error)) << error;
  EXPECT_FALSE(manager.Load(dir.File(L"config.pkg"), error));
  EXPECT_EQ(error, "Package size mismatch.");
}

TEST(ConfigPackageManagerTests, BuildPayloadThenParsePayload_KeepsTheOfflineDatabase) {
  ConfigData config;
  config.installPath = L"C:\\GymKioskService";
  config.serviceName = "GymKioskService";
  config.componentEnabled = {{"fingerprint", false}, {"relay", false}, {"database", true}};
  config.hub.appDir = L"D:\\Gym\\app";
  config.hub.cloudUrl = "https://ironparadise.gyms.software";
  config.hub.activationCode = "tiger lamp cloud";
  config.hub.label = "Front desk PC";
  config.hub.httpPort = 8081;
  config.hub.phpWorkers = 6;
  config.hub.mysql.port = 3307;
  config.hub.mysql.password = "app-Password_123";
  config.hub.mysql.rootPassword = "root-Password_456";
  config.hub.appArchiveSha256 = std::string(64, 'a');
  config.env = {{"DATABASE_SYNC_PULL_SECONDS", "20"}, {"DATABASE_SYNC_ENABLED", "true"}};

  const json payload = ConfigPackageManager::BuildPayload(config);
  EXPECT_EQ(payload.at("components").at("database").at("mysql").at("root_password"), "root-Password_456");

  ConfigData out;
  std::string error;
  ASSERT_TRUE(ConfigPackageManager::ParsePayload(payload, false, out, error)) << error;
  EXPECT_TRUE(out.IsEnabled(ComponentId::Database));
  EXPECT_EQ(out.hub.appDir, L"D:\\Gym\\app");
  EXPECT_EQ(out.hub.cloudUrl, "https://ironparadise.gyms.software");
  EXPECT_EQ(out.hub.activationCode, "tiger lamp cloud");
  EXPECT_EQ(out.hub.label, "Front desk PC");
  EXPECT_EQ(out.hub.httpPort, 8081);
  EXPECT_EQ(out.hub.phpWorkers, 6);
  EXPECT_EQ(out.hub.mysql.port, 3307);
  EXPECT_EQ(out.hub.mysql.password, "app-Password_123");
  EXPECT_EQ(out.hub.mysql.rootPassword, "root-Password_456");
  EXPECT_EQ(out.hub.appArchiveSha256, std::string(64, 'a')) << "the installer checks offline-app.zip against it";
  EXPECT_EQ(out.env.at("DATABASE_SYNC_ENABLED"), "true");
  EXPECT_EQ(out.env.at("DATABASE_SYNC_PULL_SECONDS"), "20");
}

} // namespace ks::installer
