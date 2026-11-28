#include "ManifestLoader.h"

#include "DotEnv.h"
#include "PackageFileCatalog.h"
#include "ProductNames.h"

#include <Windows.h>

#include <algorithm>
#include <cctype>
#include <climits>
#include <regex>

namespace ks::installer {

namespace {

using nlohmann::json;

constexpr const char* kWhitespace = " \t\r\n\v\f";
constexpr const char* kPlaceholderMessage = "Replace the placeholder with a real value.";

std::string Trim(std::string_view text) {
  const auto first = text.find_first_not_of(kWhitespace);
  if (first == std::string_view::npos) {
    return {};
  }
  const auto last = text.find_last_not_of(kWhitespace);
  return std::string(text.substr(first, last - first + 1));
}

std::string ToLower(std::string_view text) {
  std::string out(text);
  for (char& ch : out) {
    ch = static_cast<char>(std::tolower(static_cast<unsigned char>(ch)));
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

void AddIssue(std::vector<ValidationIssue>& issues, IssueSeverity severity, std::string field, std::string message) {
  issues.push_back(ValidationIssue{severity, std::move(field), std::move(message)});
}

const json* FindObject(const json& node, const char* key) {
  if (!node.is_object()) {
    return nullptr;
  }
  const auto it = node.find(key);
  if (it == node.end() || !it->is_object()) {
    return nullptr;
  }
  return &*it;
}

std::string GetString(const json& node, const char* key, const std::string& fallback) {
  if (!node.is_object()) {
    return fallback;
  }
  const auto it = node.find(key);
  if (it == node.end() || !it->is_string()) {
    return fallback;
  }
  return it->get<std::string>();
}

// Reads a bool field; a present non-bool value produces an Error issue and leaves target unchanged.
void ReadBool(const json& node, const char* key, bool& target, const std::string& fieldPath, const std::string& message,
              std::vector<ValidationIssue>& issues) {
  if (!node.is_object()) {
    return;
  }
  const auto it = node.find(key);
  if (it == node.end()) {
    return;
  }
  if (!it->is_boolean()) {
    AddIssue(issues, IssueSeverity::Error, fieldPath, message);
    return;
  }
  target = it->get<bool>();
}

// Reads a whole number of seconds (>= 1); anything else is an Error issue and the default stays.
void ReadSeconds(const json& node, const char* key, int& target, std::vector<ValidationIssue>& issues) {
  if (!node.is_object()) {
    return;
  }
  const auto it = node.find(key);
  if (it == node.end()) {
    return;
  }
  if (it->is_number_integer()) {
    const long long value = it->get<long long>();
    if (value >= 1 && value <= INT_MAX) {
      target = static_cast<int>(value);
      return;
    }
  }
  AddIssue(issues, IssueSeverity::Error, std::string("optional_overrides.") + key, "Expected a whole number of seconds (at least 1).");
}

// Reads a whole number in [min, max]; anything else is an Error issue and the default stays.
void ReadInt(const json& node, const char* key, int& target, int min, int max, const std::string& fieldPath,
             std::vector<ValidationIssue>& issues) {
  if (!node.is_object()) {
    return;
  }
  const auto it = node.find(key);
  if (it == node.end()) {
    return;
  }
  if (it->is_number_integer()) {
    const long long value = it->get<long long>();
    if (value >= min && value <= max) {
      target = static_cast<int>(value);
      return;
    }
  }
  AddIssue(issues, IssueSeverity::Error, fieldPath,
           "Expected a whole number from " + std::to_string(min) + " to " + std::to_string(max) + ".");
}

// Reads a string field (trimmed); a present non-string value is an Error issue and leaves target unchanged.
void ReadString(const json& node, const char* key, std::string& target, const std::string& fieldPath,
                std::vector<ValidationIssue>& issues) {
  if (!node.is_object()) {
    return;
  }
  const auto it = node.find(key);
  if (it == node.end() || it->is_null()) {
    return;
  }
  if (!it->is_string()) {
    AddIssue(issues, IssueSeverity::Error, fieldPath, fieldPath + " must be text.");
    return;
  }
  target = Trim(it->get<std::string>());
}

bool IsValidServiceName(const std::string& name) {
  if (name.empty() || name.size() > 64) {
    return false;
  }
  const char first = name.front();
  if (!((first >= 'A' && first <= 'Z') || (first >= 'a' && first <= 'z'))) {
    return false;
  }
  for (const char ch : name) {
    const bool ok = (ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z') || (ch >= '0' && ch <= '9') || ch == '_' || ch == '-';
    if (!ok) {
      return false;
    }
  }
  return true;
}

bool ComponentEnabledIn(const std::map<std::string, bool>& componentEnabled, const ComponentDescriptor& descriptor) {
  const auto it = componentEnabled.find(descriptor.key);
  if (it == componentEnabled.end()) {
    return descriptor.enabledByDefault;
  }
  return it->second;
}

const ComponentDescriptor* FindComponentByEnableKey(const std::string& key) {
  for (const auto& descriptor : Components()) {
    if (descriptor.enableEnvKey == key) {
      return &descriptor;
    }
  }
  return nullptr;
}

constexpr const char* kDefaultManifestJson = R"json({
  "schema_version": 3,
  "install_path": "C:\\GymKioskService",
  "service_name": "GymKioskService",
  "auto_start": true,
  "cloudflared_token": "",
  "components": {
    "fingerprint": { "enabled": true, "sdk": { "architecture": "auto", "install": true } },
    "relay": {
      "enabled": true,
      "mosquitto": { "install_via_choco": true, "configure_listener": true, "install_dir": "C:\\Program Files\\mosquitto", "bind_address": "0.0.0.0", "firewall_rule": true }
    },
    "database": {
      "enabled": false, "install_via_choco": true, "app_dir": "C:\\GymSoftware\\app",
      "cloud_url": "", "activation_code": "", "lan_url": "", "label": "",
      "http_port": 8080, "php_workers": 4, "php_fastcgi_port": 9101,
      "mysql": { "port": 3306, "database": "gym_hub", "username": "gym_hub", "password": "<HUB_DB_PASSWORD>", "root_password": "<MYSQL_ROOT_PASSWORD>" }
    }
  },
  "firewall": { "manage_rules": true },
  "env": {
    "shared": { "KIOSK_SERVICE_LOG_DIR": "", "KIOSK_SERVICE_LOG_RETENTION_DAYS": "30" },
    "fingerprint": {
      "FINGERPRINT_SERVICE_HOST": "127.0.0.1", "FINGERPRINT_SERVICE_PORT": "8765", "FINGERPRINT_ENGINE_PORT": "8766",
      "FINGERPRINT_ENGINE_API_KEY": "<FINGERPRINT_ENGINE_API_KEY>", "FINGERPRINT_ENGINE_ALLOW_NO_AUTH": "false",
      "FINGERPRINT_SERVICE_SIMULATION": "false", "FINGERPRINT_ENGINE_MATCH_THRESHOLD": "0.92",
      "FINGERPRINT_ENGINE_MATCH_MARGIN": "0.08", "FINGERPRINT_MIN_QUALITY": "40",
      "FINGERPRINT_ENGINE_DB_PATH": "", "DPUDD_PATH": "", "FINGERPRINT_LOG_TAIL_BYTES": ""
    },
    "relay": {
      "RELAY_GATEWAY_HOST": "0.0.0.0", "RELAY_GATEWAY_PORT": "8787", "RELAY_GATEWAY_TOKEN": "<RELAY_GATEWAY_TOKEN>",
      "MQTT_HOST": "127.0.0.1", "MQTT_PORT": "1883", "MQTT_USERNAME": "gym_relay", "MQTT_PASSWORD": "<MQTT_PASSWORD>",
      "MQTT_QOS": "0", "MQTT_URL": "", "MQTT_CLIENT_ID": "", "MQTT_RECONNECT_MS": "1000", "MQTT_CONNECT_TIMEOUT_MS": "5000",
      "RELAY_TOPIC_PREFIX": "/dingtian/relay100", "RELAY_CHANNEL": "1", "RELAY_RESET_CHANNELS": "1"
    },
    "database": {
      "DATABASE_SYNC_PUSH_SECONDS": "30", "DATABASE_SYNC_PULL_SECONDS": "20", "DATABASE_SYNC_RUN_TIMEOUT_SECONDS": "900",
      "DATABASE_SYNC_STATUS_HOST": "127.0.0.1", "DATABASE_SYNC_STATUS_PORT": "8788"
    }
  },
  "optional_overrides": {
    "npm_registry": "", "npm_install_timeout_seconds": 600, "choco_install_timeout_seconds": 1200,
    "cloudflared_install_timeout_seconds": 120, "service_startup_delay_seconds": 2, "health_check_timeout_seconds": 60,
    "tray_enabled": true, "retire_legacy_fingerprint_service": true
  },
  "files": {
    "package.json": "kiosk-service/package.json",
    "package-lock.json": "kiosk-service/package-lock.json",
    "src/index.mjs": "kiosk-service/src/index.mjs",
    "src/env.mjs": "kiosk-service/src/env.mjs",
    "src/logger.mjs": "kiosk-service/src/logger.mjs",
    "src/http.mjs": "kiosk-service/src/http.mjs",
    "src/fingerprint/index.mjs": "kiosk-service/src/fingerprint/index.mjs",
    "src/fingerprint/scanner.mjs": "kiosk-service/src/fingerprint/scanner.mjs",
    "src/fingerprint/matching.mjs": "kiosk-service/src/fingerprint/matching.mjs",
    "src/fingerprint/engine.mjs": "kiosk-service/src/fingerprint/engine.mjs",
    "src/fingerprint/websocket.mjs": "kiosk-service/src/fingerprint/websocket.mjs",
    "src/fingerprint/enrollments.mjs": "kiosk-service/src/fingerprint/enrollments.mjs",
    "src/fingerprint/service-logs.mjs": "kiosk-service/src/fingerprint/service-logs.mjs",
    "src/relay/gateway.mjs": "kiosk-service/src/relay/gateway.mjs",
    "src/sync/index.mjs": "kiosk-service/src/sync/index.mjs",
    "src/sync/artisan.mjs": "kiosk-service/src/sync/artisan.mjs",
    "scripts/check-addon.cjs": "kiosk-service/scripts/check-addon.cjs",
    "scripts/start-kiosk-service.bat": "kiosk-service/scripts/start-kiosk-service.bat",
    "scripts/start-kiosk-service.ps1": "kiosk-service/scripts/start-kiosk-service.ps1",
    "scripts/configure-mosquitto-lan.ps1": "kiosk-service/scripts/configure-mosquitto-lan.ps1",
    "scripts/tray-kiosk-service.ps1": "kiosk-service/scripts/tray-kiosk-service.ps1",
    "scripts/start-kiosk-tray.bat": "kiosk-service/scripts/start-kiosk-tray.bat",
    "GymKioskServiceHost.exe": "KS-Auto/KioskServiceDeployer/build/Release/GymKioskServiceHost.exe",
    "images/favicon.ico": "kiosk-service/images/favicon.ico",
    "images/favicon-32x32.png": "kiosk-service/images/favicon-32x32.png",
    "images/favicon-16x16.png": "kiosk-service/images/favicon-16x16.png",
    "build/Release/dpudd-addon.node": "kiosk-service/build/Release/dpudd-addon.node",
    "SDK/x64/0x0409.ini": "KS-Auto/SDK/x64/0x0409.ini",
    "SDK/x64/Data1.cab": "KS-Auto/SDK/x64/Data1.cab",
    "SDK/x64/setup.exe": "KS-Auto/SDK/x64/setup.exe",
    "SDK/x64/Setup.ini": "KS-Auto/SDK/x64/Setup.ini",
    "SDK/x64/setup.msi": "KS-Auto/SDK/x64/setup.msi",
    "SDK/x64/ISSetupPrerequisites/{5193621C-1E00-428D-8F59-9220277BE61E}/LumiDvcSvcWin10_x64_v7.0.34450.exe": "KS-Auto/SDK/x64/ISSetupPrerequisites/{5193621C-1E00-428D-8F59-9220277BE61E}/LumiDvcSvcWin10_x64_v7.0.34450.exe",
    "SDK/x86/0x0409.ini": "KS-Auto/SDK/x86/0x0409.ini",
    "SDK/x86/Data1.cab": "KS-Auto/SDK/x86/Data1.cab",
    "SDK/x86/setup.exe": "KS-Auto/SDK/x86/setup.exe",
    "SDK/x86/Setup.ini": "KS-Auto/SDK/x86/Setup.ini",
    "SDK/x86/setup.msi": "KS-Auto/SDK/x86/setup.msi"
  }
})json";

} // namespace

bool EnvValueToString(const json& value, std::string& out) {
  if (value.is_string()) {
    out = value.get<std::string>();
    return true;
  }
  if (value.is_boolean()) {
    out = value.get<bool>() ? "true" : "false";
    return true;
  }
  if (value.is_number()) {
    out = value.dump();
    return true;
  }
  if (value.is_null()) {
    out.clear();
    return true;
  }
  return false;
}

bool ParseFlag(std::string_view text, bool fallback) {
  const std::string lowered = ToLower(Trim(text));
  if (lowered.empty()) {
    return fallback;
  }
  return lowered == "1" || lowered == "true" || lowered == "yes" || lowered == "on";
}

bool FlattenEnv(
    const json& envNode,
    const std::map<std::string, bool>& componentEnabled,
    EnvMap& out,
    std::vector<ValidationIssue>& issues,
    std::string& error) {
  out.clear();

  if (!envNode.is_null() && !envNode.is_object()) {
    error = "env must be an object of groups.";
    return false;
  }

  std::map<std::string, std::string> owner;   // key -> group that declared it (written groups only)

  const auto mergeGroup = [&](const std::string& group, bool write) -> bool {
    if (!envNode.is_object()) {
      return true;
    }
    const auto groupIt = envNode.find(group);
    if (groupIt == envNode.end()) {
      return true;
    }
    if (!groupIt->is_object()) {
      error = "env." + group + " must be an object.";
      return false;
    }

    for (auto it = groupIt->begin(); it != groupIt->end(); ++it) {
      const std::string& key = it.key();
      if (!dotenv::IsValidKey(key)) {
        error = "Env key '" + key + "' is not a valid variable name.";
        return false;
      }
      if (const ComponentDescriptor* owning = FindComponentByEnableKey(key)) {
        error = key + " is set from components." + owning->key + ".enabled. Remove it from env.";
        return false;
      }
      if (!write) {
        continue;
      }
      const auto existing = owner.find(key);
      if (existing != owner.end()) {
        error = "Env key '" + key + "' appears in both '" + existing->second + "' and '" + group + "'. Keep it in one group.";
        return false;
      }
      std::string value;
      if (!EnvValueToString(it.value(), value)) {
        error = "Env value '" + key + "' must be a string.";
        return false;
      }
      owner.emplace(key, group);
      value = Trim(value);
      if (value.empty()) {
        continue;   // service defaults apply
      }
      out[key] = value;
    }
    return true;
  };

  if (!mergeGroup("shared", true)) {
    return false;
  }

  for (const auto& descriptor : Components()) {
    if (!mergeGroup(descriptor.key, ComponentEnabledIn(componentEnabled, descriptor))) {
      return false;
    }
  }

  if (envNode.is_object()) {
    for (auto it = envNode.begin(); it != envNode.end(); ++it) {
      if (it.key() == "shared" || FindComponent(it.key()) != nullptr) {
        continue;
      }
      if (!it->is_object()) {
        // A flat KEY=value at this level is a v2 manifest pasted under schema_version 3; without this the
        // package would carry only the two enable flags and the service would refuse to start on the kiosk.
        AddIssue(issues, IssueSeverity::Error, "env." + it.key(), "env." + it.key() + " must be an object.");
        continue;
      }
      AddIssue(issues, IssueSeverity::Warning, "env." + it.key(), "env." + it.key() + " is not a known group and will be ignored.");
    }
  }

  for (const auto& descriptor : Components()) {
    out[descriptor.enableEnvKey] = ComponentEnabledIn(componentEnabled, descriptor) ? "true" : "false";
  }

  return true;
}

std::string EnvGroupValue(const json& manifest, std::string_view group, std::string_view key) {
  const json* env = FindObject(manifest, "env");
  if (env == nullptr) {
    return {};
  }

  const std::string groupName(group);
  const std::string keyName(key);

  const auto groupIt = env->find(groupName);
  if (groupIt != env->end() && groupIt->is_object()) {
    const auto keyIt = groupIt->find(keyName);
    if (keyIt == groupIt->end()) {
      return {};
    }
    std::string value;
    if (!EnvValueToString(*keyIt, value)) {
      return {};
    }
    return Trim(value);
  }

  // Legacy flat env: the whole object is the "shared" group.
  if (group == "shared" && !manifest.contains("schema_version")) {
    const auto keyIt = env->find(keyName);
    if (keyIt == env->end()) {
      return {};
    }
    std::string value;
    if (!EnvValueToString(*keyIt, value)) {
      return {};
    }
    return Trim(value);
  }

  return {};
}

json BuildDefaultManifest() {
  static const json kDefault = json::parse(kDefaultManifestJson);
  return kDefault;
}

bool IsPlaceholderValue(std::string_view value) {
  static const std::regex kPlaceholder("^<[A-Z0-9_]+>$");
  return std::regex_match(value.begin(), value.end(), kPlaceholder);
}

namespace {

bool AllCharsIn(const std::string& text, bool (*allowed)(char)) {
  return std::all_of(text.begin(), text.end(), allowed);
}

bool IsIdentifierChar(char ch) {
  return (ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z') || (ch >= '0' && ch <= '9') || ch == '_';
}

bool IsPasswordChar(char ch) {
  return IsIdentifierChar(ch) || ch == '-';
}

// components.database, when enabled. Everything here ends up in SQL, in the app's .env, in the
// Caddyfile or on a command line, so the rules keep each value safe in all of them unquoted.
void AddHubIssues(const ConfigData& config, std::vector<ValidationIssue>& issues) {
  const HubOptions& hub = config.hub;
  const std::string prefix = "components.database.";

  static const std::regex kAbsolutePath("^[A-Za-z]:\\\\.*$");
  static const std::regex kDriveRoot("^[A-Za-z]:\\\\?$");
  const auto narrow = [](const std::wstring& text) {
    std::string out;
    for (const wchar_t ch : text) {
      out.push_back(ch < 0x80 ? static_cast<char>(ch) : '?');
    }
    return out;
  };
  const std::string appDir = narrow(hub.appDir);
  if (!std::regex_match(appDir, kAbsolutePath)) {
    AddIssue(issues, IssueSeverity::Error, prefix + "app_dir", "app_dir must be an absolute Windows path.");
  } else if (std::regex_match(appDir, kDriveRoot)) {
    AddIssue(issues, IssueSeverity::Error, prefix + "app_dir", "app_dir must be a folder, not a drive root.");
  } else if (!AllCharsIn(appDir, [](char ch) { return IsIdentifierChar(ch) || ch == ' ' || ch == '\\' || ch == ':' || ch == '.' || ch == '-'; })) {
    AddIssue(issues, IssueSeverity::Error, prefix + "app_dir", "app_dir may use letters, digits, spaces and \\ : . - _ only.");
  } else {
    const std::string installPath = ToLower(narrow(config.installPath));
    const std::string lowered = ToLower(appDir);
    const auto inside = [](const std::string& child, const std::string& parent) {
      return child == parent || (child.size() > parent.size() && child.compare(0, parent.size(), parent) == 0 && child[parent.size()] == '\\');
    };
    if (!installPath.empty() && (inside(lowered, installPath) || inside(installPath, lowered))) {
      AddIssue(issues, IssueSeverity::Error, prefix + "app_dir",
               "app_dir must be outside install_path: reinstalling the kiosk service replaces that folder, and the app folder holds the gym's data.");
    }
  }

  static const std::regex kHttpUrl("^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?/?$");
  if (hub.cloudUrl.empty()) {
    AddIssue(issues, IssueSeverity::Warning, prefix + "cloud_url",
             "No gym server address: the PC is set up but not connected. Run Activate-OfflineHub on it afterwards.");
  } else if (!std::regex_match(hub.cloudUrl, kHttpUrl)) {
    AddIssue(issues, IssueSeverity::Error, prefix + "cloud_url", "cloud_url must be the gym's address, e.g. https://ironparadise.gyms.software");
  } else if (hub.cloudUrl.rfind("https://", 0) != 0) {
    AddIssue(issues, IssueSeverity::Warning, prefix + "cloud_url", "cloud_url is not https://; the hub token would travel unencrypted.");
  }

  if (!hub.activationCode.empty()) {
    if (IsPlaceholderValue(hub.activationCode)) {
      AddIssue(issues, IssueSeverity::Error, prefix + "activation_code", kPlaceholderMessage);
    } else if (hub.activationCode.find_first_of("\"'`$%&|<>^\r\n") != std::string::npos) {
      AddIssue(issues, IssueSeverity::Error, prefix + "activation_code", "activation_code is the three words from the gym's Offline mode page.");
    } else if (hub.cloudUrl.empty()) {
      AddIssue(issues, IssueSeverity::Error, prefix + "activation_code", "An activation code needs cloud_url, the gym's address.");
    } else {
      AddIssue(issues, IssueSeverity::Info, prefix + "activation_code",
               "Activation codes last 30 minutes. If it has run out by the time the installer runs, the install still finishes; run Activate-OfflineHub with a new code.");
    }
  }

  static const std::regex kLanUrl("^http://[A-Za-z0-9.-]+(:[0-9]{1,5})?/?$");
  if (!hub.lanUrl.empty() && !std::regex_match(hub.lanUrl, kLanUrl)) {
    AddIssue(issues, IssueSeverity::Error, prefix + "lan_url",
             "lan_url must be http://<this PC's LAN address>[:port], or empty to use the PC's LAN IPv4 address and http_port.");
  }

  if (hub.label.find_first_of("\"'`$\\\r\n") != std::string::npos) {
    AddIssue(issues, IssueSeverity::Error, prefix + "label", "label must not contain quotes, $, \\ or line breaks.");
  }

  const int lastFastcgiPort = hub.phpFastcgiPort + hub.phpWorkers - 1;
  if (lastFastcgiPort > 65535) {
    AddIssue(issues, IssueSeverity::Error, prefix + "php_fastcgi_port", "php_fastcgi_port + php_workers - 1 must not pass 65535.");
  }
  std::vector<std::pair<int, std::string>> ports = {
      {hub.httpPort, prefix + "http_port"},
      {hub.mysql.port, prefix + "mysql.port"},
  };
  for (const auto& descriptor : Components()) {
    if (!config.IsEnabled(descriptor.id)) {
      continue;
    }
    for (const auto& key : descriptor.portEnvKeys) {
      const int port = EnvInt(config.env, key, 0);
      if (port > 0) {
        ports.emplace_back(port, "env." + descriptor.key + "." + key);
      }
    }
  }
  for (std::size_t i = 0; i < ports.size(); ++i) {
    if (ports[i].first >= hub.phpFastcgiPort && ports[i].first <= lastFastcgiPort) {
      AddIssue(issues, IssueSeverity::Error, prefix + "php_fastcgi_port",
               "The PHP ports " + std::to_string(hub.phpFastcgiPort) + "-" + std::to_string(lastFastcgiPort) + " overlap " + ports[i].second + ".");
    }
    for (std::size_t j = i + 1; j < ports.size(); ++j) {
      if (ports[i].first == ports[j].first) {
        AddIssue(issues, IssueSeverity::Error, ports[i].second, "Same port as " + ports[j].second + ".");
      }
    }
  }

  if (hub.mysql.database.empty() || hub.mysql.database.size() > 64 || !AllCharsIn(hub.mysql.database, IsIdentifierChar)) {
    AddIssue(issues, IssueSeverity::Error, prefix + "mysql.database", "Database name: 1 to 64 letters, digits and _.");
  }
  if (hub.mysql.username.empty() || hub.mysql.username.size() > 32 || !AllCharsIn(hub.mysql.username, IsIdentifierChar)) {
    AddIssue(issues, IssueSeverity::Error, prefix + "mysql.username", "MySQL username: 1 to 32 letters, digits and _.");
  } else if (ToLower(hub.mysql.username) == "root") {
    AddIssue(issues, IssueSeverity::Error, prefix + "mysql.username", "The app gets its own MySQL login; root is not allowed.");
  }
  const auto checkPassword = [&](const std::string& value, const std::string& field) {
    if (value.empty()) {
      AddIssue(issues, IssueSeverity::Error, field, "Required. Generate password fills it in.");
    } else if (IsPlaceholderValue(value)) {
      AddIssue(issues, IssueSeverity::Error, field, kPlaceholderMessage);
    } else if (value.size() < 12 || value.size() > 128 || !AllCharsIn(value, IsPasswordChar)) {
      AddIssue(issues, IssueSeverity::Error, field, "12 to 128 letters, digits, - and _. Generate password fills it in.");
    }
  };
  checkPassword(hub.mysql.password, prefix + "mysql.password");
  checkPassword(hub.mysql.rootPassword, prefix + "mysql.root_password");
  if (!hub.mysql.password.empty() && hub.mysql.password == hub.mysql.rootPassword) {
    AddIssue(issues, IssueSeverity::Error, prefix + "mysql.root_password", "Use a different password from the app's login.");
  }

  static const std::regex kSha256("^[0-9a-f]{64}$");
  if (!hub.appArchiveSha256.empty() && !std::regex_match(hub.appArchiveSha256, kSha256)) {
    AddIssue(issues, IssueSeverity::Error, prefix + "app_archive_sha256", "app_archive_sha256 is written by the bundle builder; remove it.");
  }

  for (const char* key : {"DATABASE_SYNC_APP_DIR", "DATABASE_SYNC_PHP_PATH"}) {
    if (config.env.count(key) != 0) {
      AddIssue(issues, IssueSeverity::Warning, std::string("env.database.") + key,
               std::string(key) + " is set by the installer from components.database and the PHP it installs; this value is ignored.");
    }
  }
}

// Deployment-readiness rules that used to live only in the GUI validator (V03, V07, V12 and the
// .env representability check). They run for every producer of a ConfigData: the CLI, the GUI
// build, and the installer's own package load.
void AddDeploymentIssues(const json& manifest, const json& envNode, const ConfigData& config, std::vector<ValidationIssue>& issues) {
  // install_path: absolute drive path, never a bare drive root (Step 5 rewrites its ACL recursively).
  static const std::regex kAbsolutePath("^[A-Za-z]:\\\\.*$");
  static const std::regex kDriveRoot("^[A-Za-z]:\\\\?$");
  const std::string installPath = Trim(GetString(manifest, "install_path", {}));
  if (!installPath.empty()) {
    if (!std::regex_match(installPath, kAbsolutePath)) {
      AddIssue(issues, IssueSeverity::Error, "install_path", "install_path must be an absolute Windows path.");
    } else if (std::regex_match(installPath, kDriveRoot)) {
      AddIssue(issues, IssueSeverity::Error, "install_path", "install_path must be a folder, not a drive root.");
    }
  }

  const auto fieldFor = [&](const std::string& key, const std::string& componentKey) {
    if (envNode.is_object()) {
      for (const std::string group : {std::string("shared"), componentKey}) {
        const auto it = envNode.find(group);
        if (it != envNode.end() && it->is_object() && it->contains(key)) {
          return "env." + group + "." + key;
        }
      }
    }
    return "env." + componentKey + "." + key;
  };

  for (const auto& descriptor : Components()) {
    if (!ComponentEnabledIn(config.componentEnabled, descriptor)) {
      continue;
    }

    // V12
    std::vector<std::string> keys = descriptor.requiredEnvKeys;
    for (const auto& secretKey : descriptor.secretEnvKeys) {
      if (std::find(keys.begin(), keys.end(), secretKey) == keys.end()) {
        keys.push_back(secretKey);
      }
    }
    for (const auto& key : keys) {
      const auto it = config.env.find(key);
      if (it != config.env.end() && IsPlaceholderValue(it->second)) {
        AddIssue(issues, IssueSeverity::Error, fieldFor(key, descriptor.key), kPlaceholderMessage);
      }
    }

    // V07
    if (descriptor.id == ComponentId::Fingerprint) {
      const std::string architecture = ToLower(config.sdk.architecture);
      if (!architecture.empty() && architecture != "auto" && architecture != "x64" && architecture != "x86") {
        AddIssue(issues, IssueSeverity::Error, "components.fingerprint.sdk.architecture", "SDK architecture must be auto, x64 or x86.");
      }
    }

    // The broker credentials travel on the mosquitto_passwd command line ("<password>"): a double quote
    // or a backslash changes the hashed password, and the gateway then never connects.
    if (descriptor.id == ComponentId::Relay) {
      for (const char* key : {"MQTT_USERNAME", "MQTT_PASSWORD"}) {
        const auto it = config.env.find(key);
        if (it == config.env.end() || IsPlaceholderValue(it->second)) {
          continue;
        }
        if (it->second.find_first_of("\"\\") != std::string::npos) {
          AddIssue(issues, IssueSeverity::Error, fieldFor(key, descriptor.key),
                   std::string(key) + " must not contain a double quote or a backslash.");
        }
      }
      const auto url = config.env.find("MQTT_URL");
      if (url != config.env.end()) {
        static const std::regex kUserInfo("^[A-Za-z][A-Za-z0-9+.-]*://[^/?#]*@");
        if (std::regex_search(url->second, kUserInfo)) {
          AddIssue(issues, IssueSeverity::Error, fieldFor("MQTT_URL", descriptor.key),
                   "Put the broker username and password in MQTT_USERNAME / MQTT_PASSWORD, not in MQTT_URL (the URL is logged).");
        }
      }
    }
  }

  if (config.IsEnabled(ComponentId::Database)) {
    AddHubIssues(config, issues);
  }

  if (IsPlaceholderValue(config.cloudflaredToken)) {
    AddIssue(issues, IssueSeverity::Error, "cloudflared_token", kPlaceholderMessage);
  }

  // Every value must survive .env round-tripping; catching it here saves a full install on the kiosk.
  for (const auto& [key, value] : config.env) {
    std::string line;
    std::string formatError;
    if (!dotenv::FormatLine(key, value, line, formatError)) {
      AddIssue(issues, IssueSeverity::Error, "env." + key, formatError);
    }
  }
}

} // namespace

bool ParseManifest(const json& manifest, ManifestParseResult& out, std::string& error) {
  out = ManifestParseResult{};
  out.files = json::object();

  if (!manifest.is_object()) {
    error = "Root must be a JSON object.";
    return false;
  }

  const bool legacy = !manifest.contains("schema_version");
  if (legacy) {
    out.detectedSchemaVersion = 2;
    AddIssue(out.issues, IssueSeverity::Warning, "schema_version",
             "Legacy manifest (no schema_version): env treated as 'shared', fingerprint enabled, relay disabled.");
  } else {
    const json& schemaVersion = manifest.at("schema_version");
    if (!schemaVersion.is_number_integer() || schemaVersion.get<long long>() != 3) {
      error = "schema_version must be 3.";
      return false;
    }
    out.detectedSchemaVersion = 3;
  }

  ConfigData& config = out.config;
  config.schemaVersion = 3;

  // install_path
  std::string installPath = Trim(GetString(manifest, "install_path", {}));
  config.installPath = installPath.empty() ? std::wstring(product::kInstallPathDefault) : Utf8ToWide(installPath);

  // service_name
  std::string serviceName = Trim(GetString(manifest, "service_name", {}));
  if (serviceName.empty()) {
    serviceName = product::kServiceNameDefaultUtf8;
  }
  if (!IsValidServiceName(serviceName)) {
    AddIssue(out.issues, IssueSeverity::Error, "service_name",
             "service_name may contain letters, digits, '-' and '_' only (max 64).");
  }
  config.serviceName = serviceName;

  // auto_start
  ReadBool(manifest, "auto_start", config.autoStart, "auto_start", "auto_start must be true or false.", out.issues);

  // cloudflared token (cloudflared_key is the legacy alias; it wins only for legacy manifests)
  const std::string token = Trim(GetString(manifest, "cloudflared_token", {}));
  std::string legacyKey;
  if (manifest.contains("cloudflared_key")) {
    AddIssue(out.issues, IssueSeverity::Warning, "cloudflared_key", "cloudflared_key is a legacy alias; use cloudflared_token.");
    legacyKey = Trim(GetString(manifest, "cloudflared_key", {}));
  }
  if (legacy) {
    config.cloudflaredToken = legacyKey.empty() ? token : legacyKey;
  } else {
    config.cloudflaredToken = token.empty() ? legacyKey : token;
  }

  // components
  const json* components = FindObject(manifest, "components");
  bool sdkArchitectureSet = false;
  for (const auto& descriptor : Components()) {
    bool enabled = descriptor.enabledByDefault;
    if (legacy && components == nullptr) {
      enabled = descriptor.id == ComponentId::Fingerprint;
    }

    const json* componentNode = components != nullptr ? FindObject(*components, descriptor.key.c_str()) : nullptr;
    if (components != nullptr && components->contains(descriptor.key) && componentNode == nullptr) {
      AddIssue(out.issues, IssueSeverity::Error, "components." + descriptor.key,
               "components." + descriptor.key + ".enabled must be true or false.");
    }
    if (componentNode != nullptr) {
      ReadBool(*componentNode, "enabled", enabled, "components." + descriptor.key + ".enabled",
               "components." + descriptor.key + ".enabled must be true or false.", out.issues);

      if (descriptor.id == ComponentId::Fingerprint) {
        if (const json* sdk = FindObject(*componentNode, "sdk")) {
          const std::string architecture = Trim(GetString(*sdk, "architecture", {}));
          if (!architecture.empty()) {
            config.sdk.architecture = architecture;
            sdkArchitectureSet = true;
          }
          ReadBool(*sdk, "install", config.sdk.install, "components.fingerprint.sdk.install", "Expected true or false.", out.issues);
        }
      }

      if (descriptor.id == ComponentId::Relay) {
        if (const json* mosquitto = FindObject(*componentNode, "mosquitto")) {
          ReadBool(*mosquitto, "install_via_choco", config.mosquitto.installViaChoco,
                   "components.relay.mosquitto.install_via_choco", "Expected true or false.", out.issues);
          ReadBool(*mosquitto, "configure_listener", config.mosquitto.configureListener,
                   "components.relay.mosquitto.configure_listener", "Expected true or false.", out.issues);
          const std::string installDir = Trim(GetString(*mosquitto, "install_dir", {}));
          if (!installDir.empty()) {
            config.mosquitto.installDir = Utf8ToWide(installDir);
          }
          const std::string bindAddress = Trim(GetString(*mosquitto, "bind_address", {}));
          if (!bindAddress.empty()) {
            config.mosquitto.bindAddress = bindAddress;
          }
          ReadBool(*mosquitto, "firewall_rule", config.mosquitto.firewallRule,
                   "components.relay.mosquitto.firewall_rule", "Expected true or false.", out.issues);
        }
      }

      if (descriptor.id == ComponentId::Database) {
        HubOptions& hub = config.hub;
        const std::string prefix = "components.database.";
        ReadBool(*componentNode, "install_via_choco", hub.installViaChoco, prefix + "install_via_choco", "Expected true or false.", out.issues);
        std::string appDir;
        ReadString(*componentNode, "app_dir", appDir, prefix + "app_dir", out.issues);
        if (!appDir.empty()) {
          hub.appDir = Utf8ToWide(appDir);
        }
        ReadString(*componentNode, "cloud_url", hub.cloudUrl, prefix + "cloud_url", out.issues);
        ReadString(*componentNode, "activation_code", hub.activationCode, prefix + "activation_code", out.issues);
        ReadString(*componentNode, "lan_url", hub.lanUrl, prefix + "lan_url", out.issues);
        ReadString(*componentNode, "label", hub.label, prefix + "label", out.issues);
        ReadInt(*componentNode, "http_port", hub.httpPort, 1, 65535, prefix + "http_port", out.issues);
        ReadInt(*componentNode, "php_workers", hub.phpWorkers, 1, 16, prefix + "php_workers", out.issues);
        ReadInt(*componentNode, "php_fastcgi_port", hub.phpFastcgiPort, 1, 65535, prefix + "php_fastcgi_port", out.issues);
        ReadString(*componentNode, "app_archive_sha256", hub.appArchiveSha256, prefix + "app_archive_sha256", out.issues);
        hub.appArchiveSha256 = ToLower(hub.appArchiveSha256);
        if (const json* mysql = FindObject(*componentNode, "mysql")) {
          ReadInt(*mysql, "port", hub.mysql.port, 1, 65535, prefix + "mysql.port", out.issues);
          ReadString(*mysql, "database", hub.mysql.database, prefix + "mysql.database", out.issues);
          ReadString(*mysql, "username", hub.mysql.username, prefix + "mysql.username", out.issues);
          ReadString(*mysql, "password", hub.mysql.password, prefix + "mysql.password", out.issues);
          ReadString(*mysql, "root_password", hub.mysql.rootPassword, prefix + "mysql.root_password", out.issues);
        } else if (componentNode->contains("mysql")) {
          AddIssue(out.issues, IssueSeverity::Error, prefix + "mysql", "components.database.mysql must be an object.");
        }
      }
    }

    config.componentEnabled[descriptor.key] = enabled;
  }

  // legacy top-level sdk_architecture
  if (manifest.contains("sdk_architecture")) {
    AddIssue(out.issues, IssueSeverity::Warning, "sdk_architecture",
             "sdk_architecture is a legacy alias; use components.fingerprint.sdk.architecture.");
    const std::string architecture = Trim(GetString(manifest, "sdk_architecture", {}));
    if (!architecture.empty() && !sdkArchitectureSet) {
      config.sdk.architecture = architecture;
    }
  }

  // firewall
  if (const json* firewall = FindObject(manifest, "firewall")) {
    ReadBool(*firewall, "manage_rules", config.firewall.manageRules, "firewall.manage_rules", "Expected true or false.", out.issues);
  }

  // env
  json envNode = json::object();
  if (manifest.contains("env")) {
    const json& env = manifest.at("env");
    if (!env.is_object()) {
      error = "env must be an object of groups.";
      return false;
    }

    if (!legacy) {
      envNode = env;
    } else {
      bool grouped = false;
      for (auto it = env.begin(); it != env.end(); ++it) {
        if (it->is_object()) {
          grouped = true;
          break;
        }
      }

      if (grouped) {
        envNode = env;
      } else {
        // Flat env -> shared; the component flags win over the defaults and leave the group.
        json shared = json::object();
        for (auto it = env.begin(); it != env.end(); ++it) {
          if (const ComponentDescriptor* flagged = FindComponentByEnableKey(it.key())) {
            std::string text;
            if (EnvValueToString(it.value(), text)) {
              config.componentEnabled[flagged->key] = ParseFlag(text, config.componentEnabled[flagged->key]);
            }
            continue;
          }
          shared[it.key()] = it.value();
        }
        envNode["shared"] = std::move(shared);
      }
    }
  }

  if (!FlattenEnv(envNode, config.componentEnabled, config.env, out.issues, error)) {
    return false;
  }

  // optional_overrides
  if (const json* overrides = FindObject(manifest, "optional_overrides")) {
    OptionalOverrides& target = config.overrides;
    target.npmRegistry = Trim(GetString(*overrides, "npm_registry", {}));

    if (overrides->contains("max_npm_install_timeout_seconds")) {
      AddIssue(out.issues, IssueSeverity::Warning, "optional_overrides.max_npm_install_timeout_seconds",
               "max_npm_install_timeout_seconds is a legacy alias; use npm_install_timeout_seconds.");
      ReadSeconds(*overrides, "max_npm_install_timeout_seconds", target.npmInstallTimeoutSeconds, out.issues);
    }
    if (overrides->contains("max_choco_install_timeout_seconds")) {
      AddIssue(out.issues, IssueSeverity::Warning, "optional_overrides.max_choco_install_timeout_seconds",
               "max_choco_install_timeout_seconds is a legacy alias; use choco_install_timeout_seconds.");
      ReadSeconds(*overrides, "max_choco_install_timeout_seconds", target.chocoInstallTimeoutSeconds, out.issues);
    }

    ReadSeconds(*overrides, "npm_install_timeout_seconds", target.npmInstallTimeoutSeconds, out.issues);
    ReadSeconds(*overrides, "choco_install_timeout_seconds", target.chocoInstallTimeoutSeconds, out.issues);
    ReadSeconds(*overrides, "cloudflared_install_timeout_seconds", target.cloudflaredInstallTimeoutSeconds, out.issues);
    ReadSeconds(*overrides, "service_startup_delay_seconds", target.serviceStartupDelaySeconds, out.issues);
    ReadSeconds(*overrides, "health_check_timeout_seconds", target.healthCheckTimeoutSeconds, out.issues);
    ReadBool(*overrides, "tray_enabled", target.trayEnabled, "optional_overrides.tray_enabled", "Expected true or false.", out.issues);
    ReadBool(*overrides, "retire_legacy_fingerprint_service", target.retireLegacyFingerprintService,
             "optional_overrides.retire_legacy_fingerprint_service", "Expected true or false.", out.issues);
  }

  // Mosquitto credentials and port are the relay's MQTT_* env values.
  config.mosquitto.port = EnvInt(config.env, "MQTT_PORT", 1883);
  config.mosquitto.username = EnvStr(config.env, "MQTT_USERNAME", {});
  config.mosquitto.password = EnvStr(config.env, "MQTT_PASSWORD", {});

  AddDeploymentIssues(manifest, envNode, config, out.issues);

  // files
  if (manifest.contains("files")) {
    const json& files = manifest.at("files");
    if (!files.is_object()) {
      AddIssue(out.issues, IssueSeverity::Error, "files", "files must map a package path to a source path.");
    } else {
      out.files = files;
      for (auto it = files.begin(); it != files.end(); ++it) {
        if (!it->is_string()) {
          AddIssue(out.issues, IssueSeverity::Error, "files." + it.key(), "files." + it.key() + " must be a path.");
          continue;
        }
        config.packagedFiles.push_back(NormalizeLogicalName(it.key()));
      }
    }
  }

  return true;
}

} // namespace ks::installer
