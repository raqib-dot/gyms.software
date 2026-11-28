#pragma once

#include "ComponentCatalog.h"
#include "CryptoUtils.h"

#include <nlohmann/json.hpp>

#include <map>
#include <string>
#include <string_view>
#include <unordered_map>
#include <vector>

namespace ks::installer {

struct SdkOptions {
  std::string architecture{"auto"};
  bool install{true};
};

struct MosquittoOptions {
  bool installViaChoco{true};
  bool configureListener{true};
  std::wstring installDir{L"C:\\Program Files\\mosquitto"};
  std::string bindAddress{"0.0.0.0"};
  bool firewallRule{true};
  int port{1883};            // from env MQTT_PORT
  std::string username;      // from env MQTT_USERNAME
  std::string password;      // from env MQTT_PASSWORD
};

// components.database: the offline hub on this PC (see docs/KIOSK_OFFLINE_MODE.md).
struct HubMysqlOptions {
  int port{3306};
  std::string database{"gym_hub"};
  std::string username{"gym_hub"};
  std::string password;       // the app's login; written to the app's .env
  std::string rootPassword;   // set on root when Chocolatey left it blank, then used to (re)create the app login
};

struct HubOptions {
  bool installViaChoco{true};                     // MySQL, PHP and Caddy
  std::wstring appDir{L"C:\\GymSoftware\\app"};
  std::string cloudUrl;                           // the gym's server, https://…; empty = activate by hand later
  std::string activationCode;                     // from the gym's Offline mode page; lasts 30 minutes
  std::string lanUrl;                             // what the tablets call this PC; empty = http://<LAN IPv4>:<httpPort>
  std::string label;                              // a name for this PC on the gym's Offline mode page
  int httpPort{8080};
  int phpWorkers{4};                              // php-cgi processes; each serves one request at a time
  int phpFastcgiPort{9101};                       // first of phpWorkers consecutive loopback ports
  HubMysqlOptions mysql;
  std::string appArchiveSha256;                   // offline-app.zip, lowercase hex; set by BundleBuilder
};

struct FirewallOptions {
  bool manageRules{true};
};

struct OptionalOverrides {
  std::string npmRegistry;
  int npmInstallTimeoutSeconds{600};
  int chocoInstallTimeoutSeconds{1200};
  int cloudflaredInstallTimeoutSeconds{120};
  int serviceStartupDelaySeconds{2};
  int healthCheckTimeoutSeconds{60};
  bool trayEnabled{true};
  bool retireLegacyFingerprintService{true};
};

struct ConfigData {
  int schemaVersion{3};
  std::wstring installPath;
  std::string serviceName;
  bool autoStart{true};
  std::string cloudflaredToken;
  std::map<std::string, bool> componentEnabled;     // missing key => descriptor.enabledByDefault
  SdkOptions sdk;
  MosquittoOptions mosquitto;
  HubOptions hub;
  FirewallOptions firewall;
  OptionalOverrides overrides;
  EnvMap env;                                       // flattened; includes the *_ENABLED flags
  std::vector<std::string> packagedFiles;

  [[nodiscard]] bool IsEnabled(ComponentId id) const;
  [[nodiscard]] bool IsEnabled(std::string_view key) const;
  [[nodiscard]] bool HasCloudflared() const { return !cloudflaredToken.empty(); }
  [[nodiscard]] bool AnyComponentEnabled() const;
};

class ConfigPackageManager {
public:
  bool Load(const std::wstring& pkgPath, std::string& error);
  [[nodiscard]] ConfigData GetConfig() const;
  bool ExtractFileToDisk(const std::string& name, const std::wstring& targetPath);

  // legacyContainer (FPPKG200) or schema_version < 3 => legacy fingerprint-only rules (deploy spec §2.4).
  [[nodiscard]] static bool ParsePayload(const nlohmann::json& payload, bool legacyContainer, ConfigData& out, std::string& error);

  // The encrypted payload without "files" (also the shape of last_install.json).
  [[nodiscard]] static nlohmann::json BuildPayload(const ConfigData& config);

  [[nodiscard]] static bool CreateSignedPackage(
      const ConfigData& config,
      const std::unordered_map<std::string, crypto::ByteVector>& files,
      const crypto::ByteVector& encryptionKey,
      const crypto::ByteVector& signingPrivateKeyBlob,
      const crypto::ByteVector& signingPublicKeyBlob,
      const std::wstring& outputPkgPath,
      const std::wstring& outputSigPath,
      std::string& error);

private:
  [[nodiscard]] bool VerifySignature(
      const std::wstring& pkgPath,
      const crypto::ByteVector& pkgBytes,
      const crypto::ByteVector& embeddedPublicKey,
      std::string& error) const;
  [[nodiscard]] bool ResolveDecryptionKey(const std::wstring& pkgPath, crypto::ByteVector& keyOut, std::string& error) const;

  ConfigData configData_;
  std::unordered_map<std::string, crypto::ByteVector> extractedFiles_;
};

} // namespace ks::installer
