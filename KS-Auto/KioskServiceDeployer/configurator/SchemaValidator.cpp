#include "SchemaValidator.h"

#include "CryptoUtils.h"
#include "DotEnv.h"
#include "ManifestLoader.h"

#include <algorithm>
#include <cerrno>
#include <climits>
#include <cmath>
#include <cstdlib>
#include <initializer_list>
#include <map>
#include <regex>
#include <string>
#include <utility>
#include <vector>

namespace ks::configurator {

namespace {

using nlohmann::json;
using ks::installer::ComponentDescriptor;
using ks::installer::ComponentId;

constexpr int kDefaultMqttPort = 1883;
constexpr const char* kSharedGroup = "shared";
constexpr const char* kAddonLogicalName = "build/Release/dpudd-addon.node";
constexpr const char* kAddonRepoRelativePath = "kiosk-service/build/Release/dpudd-addon.node";
constexpr const char* kWhitespace = " \t\r\n\v\f";

void AddIssue(std::vector<ValidationIssue>& issues, IssueSeverity severity, std::string field, std::string message) {
  issues.push_back(ValidationIssue{severity, std::move(field), std::move(message)});
}

std::string Trim(const std::string& text) {
  const auto first = text.find_first_not_of(kWhitespace);
  if (first == std::string::npos) {
    return {};
  }
  const auto last = text.find_last_not_of(kWhitespace);
  return text.substr(first, last - first + 1);
}

bool IsPlaceholder(const std::string& value) {
  return ks::installer::IsPlaceholderValue(value);
}

bool LooksLikeSecretValue(const std::string& value) {
  static const std::regex kHexRun("[A-Fa-f0-9]{32,}");
  return value.rfind("eyJ", 0) == 0 || std::regex_search(value, kHexRun);
}

bool ParseWholeNumber(const std::string& text, long long& out) {
  const std::string trimmed = Trim(text);
  if (trimmed.empty()) {
    return false;
  }
  errno = 0;
  char* end = nullptr;
  const long long value = std::strtoll(trimmed.c_str(), &end, 10);
  if (end == nullptr || *end != '\0' || errno == ERANGE) {
    return false;
  }
  out = value;
  return true;
}

bool ParseDecimal(const std::string& text, double& out) {
  const std::string trimmed = Trim(text);
  if (trimmed.empty()) {
    return false;
  }
  char* end = nullptr;
  const double value = std::strtod(trimmed.c_str(), &end);
  if (end == nullptr || *end != '\0' || !std::isfinite(value)) {
    return false;
  }
  out = value;
  return true;
}

bool IsWholeNumberInRange(const std::string& text, long long low, long long high) {
  long long value = 0;
  return ParseWholeNumber(text, value) && value >= low && value <= high;
}

bool IsValidInstallPath(const std::string& path) {
  if (path.size() < 3) {
    return false;
  }
  const char drive = path[0];
  const bool letter = (drive >= 'A' && drive <= 'Z') || (drive >= 'a' && drive <= 'z');
  return letter && path[1] == ':' && path[2] == '\\';
}

bool IsValidServiceName(const std::string& name) {
  static const std::regex kServiceName("^[A-Za-z][A-Za-z0-9_-]{0,63}$");
  return std::regex_match(name, kServiceName);
}

bool StartsWithAny(const std::string& value, std::initializer_list<const char*> prefixes) {
  for (const char* prefix : prefixes) {
    if (value.rfind(prefix, 0) == 0) {
      return true;
    }
  }
  return false;
}

// Cloudflare connector tokens are base64 (sometimes base64url) JSON with string claims a, t, s.
bool IsCloudflaredConnectorToken(const std::string& token) {
  std::string normalized = token;
  for (char& ch : normalized) {
    if (ch == '-') {
      ch = '+';
    } else if (ch == '_') {
      ch = '/';
    }
  }
  const std::size_t mod = normalized.size() % 4;
  if (mod != 0) {
    normalized.append(4 - mod, '=');
  }

  ks::installer::crypto::ByteVector decoded;
  std::string decodeError;
  if (!ks::installer::crypto::Base64Decode(normalized, decoded, decodeError)) {
    return false;
  }

  json claims;
  try {
    claims = json::parse(std::string(decoded.begin(), decoded.end()));
  } catch (...) {
    return false;
  }
  if (!claims.is_object()) {
    return false;
  }

  for (const char* claim : {"a", "t", "s"}) {
    const auto it = claims.find(claim);
    if (it == claims.end() || !it->is_string() || it->get<std::string>().empty()) {
      return false;
    }
  }
  return true;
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

const json* FindMember(const json& node, const char* key) {
  if (!node.is_object()) {
    return nullptr;
  }
  const auto it = node.find(key);
  return it == node.end() ? nullptr : &*it;
}

std::string ScalarText(const json& value) {
  if (value.is_boolean()) {
    return value.get<bool>() ? "true" : "false";
  }
  return value.dump();
}

std::filesystem::path PathFromUtf8(const std::string& utf8) {
  return std::filesystem::path(std::u8string(reinterpret_cast<const char8_t*>(utf8.data()), utf8.size()));
}

// Reads components.<key>.<...>.<field> as bool; present non-bool -> Error issue; absent -> fallback.
bool ReadFlag(const json* node, const char* key, bool fallback, const std::string& fieldPath, std::vector<ValidationIssue>& issues) {
  const json* member = node != nullptr ? FindMember(*node, key) : nullptr;
  if (member == nullptr) {
    return fallback;
  }
  if (!member->is_boolean()) {
    AddIssue(issues, IssueSeverity::Error, fieldPath, "Expected true or false.");
    return fallback;
  }
  return member->get<bool>();
}

struct EnvEntry {
  std::string group;
  std::string value;   // trimmed, non-empty
};

struct GroupView {
  std::string name;
  const json* node{nullptr};
  bool written{false};   // shared or enabled component group: merged into the flattened env
};

} // namespace

int SchemaValidator::DefaultPort(const ComponentDescriptor& component, const std::string& portEnvKey) {
  for (const auto& rule : component.firewallRules) {
    if (rule.portEnvKey == portEnvKey) {
      return rule.defaultPort;
    }
  }
  if (component.health.portEnvKey == portEnvKey) {
    return component.health.defaultPort;
  }
  if (component.tray.portEnvKey == portEnvKey) {
    return component.tray.defaultPort;
  }
  if (portEnvKey == "MQTT_PORT") {
    return kDefaultMqttPort;
  }
  return 0;
}

std::vector<ValidationIssue> SchemaValidator::Validate(const json& model, const std::filesystem::path& repoRoot) {
  std::vector<ValidationIssue> issues;

  // V01
  if (!model.is_object()) {
    AddIssue(issues, IssueSeverity::Error, "$", "Root must be a JSON object.");
    return issues;
  }

  // V02
  const bool legacy = !model.contains("schema_version");
  if (legacy) {
    AddIssue(issues, IssueSeverity::Warning, "schema_version", "schema_version missing; treated as a legacy fingerprint-only manifest.");
  } else {
    const json& schemaVersion = model.at("schema_version");
    if (!schemaVersion.is_number_integer() || schemaVersion.get<long long>() != 3) {
      AddIssue(issues, IssueSeverity::Error, "schema_version", "schema_version must be 3.");
    }
  }

  // V03
  {
    const json* installPath = FindMember(model, "install_path");
    const std::string value = installPath != nullptr && installPath->is_string() ? Trim(installPath->get<std::string>()) : std::string{};
    if (value.empty()) {
      AddIssue(issues, IssueSeverity::Error, "install_path", "install_path is required.");
    } else if (!IsValidInstallPath(value)) {
      AddIssue(issues, IssueSeverity::Error, "install_path", "install_path must be an absolute Windows path.");
    }
  }

  // V04
  {
    const json* serviceName = FindMember(model, "service_name");
    const std::string value = serviceName != nullptr && serviceName->is_string() ? Trim(serviceName->get<std::string>()) : std::string{};
    if (value.empty()) {
      AddIssue(issues, IssueSeverity::Error, "service_name", "service_name is required.");
    } else if (!IsValidServiceName(value)) {
      AddIssue(issues, IssueSeverity::Error, "service_name", "service_name may contain letters, digits, '-' and '_' only (max 64).");
    }
  }

  // V05
  if (const json* autoStart = FindMember(model, "auto_start"); autoStart != nullptr && !autoStart->is_boolean()) {
    AddIssue(issues, IssueSeverity::Error, "auto_start", "auto_start must be true or false.");
  }

  // env structure (V08) - needed before the component flags for legacy flat manifests.
  const json* envNode = FindMember(model, "env");
  bool flatLegacyEnv = false;
  std::vector<GroupView> groups;
  if (envNode != nullptr) {
    if (!envNode->is_object()) {
      AddIssue(issues, IssueSeverity::Error, "env", "env must be an object of groups.");
      envNode = nullptr;
    } else if (legacy) {
      flatLegacyEnv = std::none_of(envNode->begin(), envNode->end(), [](const json& value) { return value.is_object(); });
    }
  }

  // Components (V06, V07, V32) and the enable map.
  const json* components = FindObject(model, "components");
  if (const json* componentsMember = FindMember(model, "components"); componentsMember != nullptr && components == nullptr) {
    AddIssue(issues, IssueSeverity::Error, "components", "components must be an object.");
  }

  std::map<std::string, bool> enabled;
  for (const auto& descriptor : ks::installer::Components()) {
    bool on = descriptor.enabledByDefault;
    if (legacy && components == nullptr) {
      on = descriptor.id == ComponentId::Fingerprint;
    }

    const std::string field = "components." + descriptor.key + ".enabled";
    if (components != nullptr) {
      const json* componentNode = FindMember(*components, descriptor.key.c_str());
      if (componentNode != nullptr && !componentNode->is_object()) {
        AddIssue(issues, IssueSeverity::Error, field, field + " must be true or false.");
      } else if (componentNode != nullptr) {
        if (const json* enabledMember = FindMember(*componentNode, "enabled")) {
          if (!enabledMember->is_boolean()) {
            AddIssue(issues, IssueSeverity::Error, field, field + " must be true or false.");
          } else {
            on = enabledMember->get<bool>();
          }
        }
      }
    }

    // Legacy flat env: FINGERPRINT_SERVICE_ENABLED / RELAY_GATEWAY_ENABLED win (the loader consumes them).
    if (flatLegacyEnv && envNode != nullptr) {
      if (const json* flag = FindMember(*envNode, descriptor.enableEnvKey.c_str())) {
        std::string text;
        if (ks::installer::EnvValueToString(*flag, text)) {
          on = ks::installer::ParseFlag(text, on);
        }
      }
    }

    enabled[descriptor.key] = on;
  }

  if (std::none_of(enabled.begin(), enabled.end(), [](const auto& entry) { return entry.second; })) {
    AddIssue(issues, IssueSeverity::Error, "components", "Enable at least one component.");
  }

  const bool fingerprintOn = enabled["fingerprint"];

  const json* fingerprintNode = components != nullptr ? FindObject(*components, "fingerprint") : nullptr;
  const json* sdkNode = fingerprintNode != nullptr ? FindObject(*fingerprintNode, "sdk") : nullptr;
  const json* relayNode = components != nullptr ? FindObject(*components, "relay") : nullptr;
  const json* mosquittoNode = relayNode != nullptr ? FindObject(*relayNode, "mosquitto") : nullptr;

  // V07
  const auto checkArchitecture = [&](const json* value, const std::string& field) {
    if (value == nullptr) {
      return;
    }
    const std::string arch = value->is_string() ? Trim(value->get<std::string>()) : std::string{};
    if (!value->is_string() || (arch != "auto" && arch != "x64" && arch != "x86")) {
      AddIssue(issues, IssueSeverity::Error, field, "SDK architecture must be auto, x64 or x86.");
    }
  };
  checkArchitecture(sdkNode != nullptr ? FindMember(*sdkNode, "architecture") : nullptr, "components.fingerprint.sdk.architecture");
  if (const json* legacyArch = FindMember(model, "sdk_architecture")) {
    AddIssue(issues, IssueSeverity::Warning, "sdk_architecture", "sdk_architecture is a legacy alias; use components.fingerprint.sdk.architecture.");
    checkArchitecture(legacyArch, "sdk_architecture");
  }

  // V32 (+ type check)
  const bool sdkInstall = ReadFlag(sdkNode, "install", true, "components.fingerprint.sdk.install", issues);
  if (fingerprintOn && !sdkInstall) {
    AddIssue(issues, IssueSeverity::Warning, "components.fingerprint.sdk.install", "The DigitalPersona SDK will not be installed; the scanner needs it.");
  }

  const bool installViaChoco = ReadFlag(mosquittoNode, "install_via_choco", true, "components.relay.mosquitto.install_via_choco", issues);
  const bool configureListener = ReadFlag(mosquittoNode, "configure_listener", true, "components.relay.mosquitto.configure_listener", issues);
  ReadFlag(mosquittoNode, "firewall_rule", true, "components.relay.mosquitto.firewall_rule", issues);
  if (const json* installDir = mosquittoNode != nullptr ? FindMember(*mosquittoNode, "install_dir") : nullptr; installDir != nullptr && !installDir->is_string()) {
    AddIssue(issues, IssueSeverity::Error, "components.relay.mosquitto.install_dir", "Expected a folder path.");
  }

  const json* firewallNode = FindObject(model, "firewall");
  const bool manageRules = ReadFlag(firewallNode, "manage_rules", true, "firewall.manage_rules", issues);

  // Env groups (V08 continued). Groups are visited in FlattenEnv order (shared, then catalog order) so
  // V10 names the two groups the way the loader merges them, not in nlohmann's alphabetical key order.
  if (envNode != nullptr) {
    if (flatLegacyEnv) {
      groups.push_back(GroupView{kSharedGroup, envNode, true});
    } else {
      for (auto it = envNode->begin(); it != envNode->end(); ++it) {
        const std::string& name = it.key();
        if (!it->is_object()) {
          AddIssue(issues, IssueSeverity::Error, "env." + name, "env." + name + " must be an object.");
        } else if (name != kSharedGroup && ks::installer::FindComponent(name) == nullptr) {
          AddIssue(issues, IssueSeverity::Warning, "env." + name, "env." + name + " is not a known group and will be ignored.");
        }
      }

      std::vector<std::string> canonicalOrder{kSharedGroup};
      for (const auto& descriptor : ks::installer::Components()) {
        canonicalOrder.push_back(descriptor.key);
      }
      for (const std::string& name : canonicalOrder) {
        const json* groupNode = FindObject(*envNode, name.c_str());
        if (groupNode == nullptr) {
          continue;
        }
        const bool written = name == kSharedGroup || enabled[name];
        groups.push_back(GroupView{name, groupNode, written});
      }
    }
  }

  // Per-key checks (V09, V10, V11, V31) and the flattened view.
  std::map<std::string, EnvEntry> effective;          // key -> non-empty value of a written group
  std::map<std::string, std::string> owner;           // key -> first written group declaring it (empty values included)
  std::map<std::string, std::string> anyGroupOf;      // key -> any group (written or not) for field paths

  const auto isEnableKey = [](const std::string& key) {
    for (const auto& descriptor : ks::installer::Components()) {
      if (descriptor.enableEnvKey == key) {
        return true;
      }
    }
    return false;
  };

  for (const GroupView& group : groups) {
    for (auto it = group.node->begin(); it != group.node->end(); ++it) {
      const std::string& key = it.key();
      const std::string field = "env." + group.name + "." + key;

      // V09
      if (!ks::installer::dotenv::IsValidKey(key)) {
        AddIssue(issues, IssueSeverity::Error, field, "'" + key + "' is not a valid variable name.");
        continue;
      }
      if (it->is_object() || it->is_array()) {
        AddIssue(issues, IssueSeverity::Error, field, "Value must be a string.");
        continue;
      }
      if (it->is_boolean() || it->is_number()) {
        AddIssue(issues, IssueSeverity::Warning, field, "Value will be stored as the string \"" + ScalarText(*it) + "\".");
      }

      // V11
      if (isEnableKey(key)) {
        if (!flatLegacyEnv) {
          AddIssue(issues, IssueSeverity::Error, field, key + " is set by the component checkbox. Remove it from env.");
        }
        continue;
      }

      std::string text;
      if (!ks::installer::EnvValueToString(*it, text)) {
        continue;
      }
      text = Trim(text);
      anyGroupOf.emplace(key, group.name);

      // V31
      if (!ks::installer::IsSecretKeyName(key) && !text.empty() && !IsPlaceholder(text) && LooksLikeSecretValue(text)) {
        AddIssue(issues, IssueSeverity::Warning, field,
                 "Value looks like a secret. Move it to a key containing KEY, TOKEN, SECRET or PASSWORD so it is masked.");
      }

      if (!group.written) {
        continue;
      }

      // V10
      const auto existing = owner.find(key);
      if (existing != owner.end()) {
        AddIssue(issues, IssueSeverity::Error, "env." + group.name,
                 "'" + key + "' is defined in both '" + existing->second + "' and '" + group.name + "'.");
        continue;
      }
      owner.emplace(key, group.name);
      if (!text.empty()) {
        effective[key] = EnvEntry{group.name, text};
      }
    }
  }

  const auto lookup = [&](const std::string& key) -> const EnvEntry* {
    const auto it = effective.find(key);
    return it == effective.end() ? nullptr : &it->second;
  };
  const auto valueOf = [&](const std::string& key) -> std::string {
    const EnvEntry* entry = lookup(key);
    return entry != nullptr ? entry->value : std::string{};
  };
  const auto fieldFor = [&](const std::string& key, const std::string& fallbackGroup) -> std::string {
    if (const EnvEntry* entry = lookup(key)) {
      return "env." + entry->group + "." + key;
    }
    const auto it = anyGroupOf.find(key);
    return "env." + (it != anyGroupOf.end() ? it->second : fallbackGroup) + "." + key;
  };

  struct EffectivePort {
    std::string key;
    int port{0};
  };
  std::vector<EffectivePort> effectivePorts;

  for (const auto& descriptor : ks::installer::Components()) {
    if (!enabled[descriptor.key]) {
      continue;
    }

    // V12
    std::vector<std::string> placeholderKeys = descriptor.requiredEnvKeys;
    for (const auto& secretKey : descriptor.secretEnvKeys) {
      if (std::find(placeholderKeys.begin(), placeholderKeys.end(), secretKey) == placeholderKeys.end()) {
        placeholderKeys.push_back(secretKey);
      }
    }
    for (const auto& key : placeholderKeys) {
      if (const EnvEntry* entry = lookup(key); entry != nullptr && IsPlaceholder(entry->value)) {
        AddIssue(issues, IssueSeverity::Error, fieldFor(key, descriptor.key), "Replace the placeholder with a real value.");
      }
    }

    // V16 + effective ports for V17 / V33
    for (const auto& portKey : descriptor.portEnvKeys) {
      int port = DefaultPort(descriptor, portKey);
      if (const EnvEntry* entry = lookup(portKey)) {
        long long parsed = 0;
        if (ParseWholeNumber(entry->value, parsed) && parsed >= 1 && parsed <= 65535) {
          port = static_cast<int>(parsed);
        } else {
          AddIssue(issues, IssueSeverity::Error, fieldFor(portKey, descriptor.key), "Port must be a whole number between 1 and 65535.");
          port = 0;
        }
      }
      if (port > 0) {
        effectivePorts.push_back(EffectivePort{portKey, port});
      }
    }

    // V18
    const bool mqttUrlSet = !valueOf("MQTT_URL").empty();
    for (const auto& hostKey : descriptor.hostEnvKeys) {
      if (hostKey == "MQTT_HOST" && mqttUrlSet) {
        continue;
      }
      if (const EnvEntry* entry = lookup(hostKey); entry != nullptr && !ks::installer::IsIpv4OrAny(entry->value)) {
        AddIssue(issues, IssueSeverity::Error, fieldFor(hostKey, descriptor.key), "Use 127.0.0.1, 0.0.0.0 or an IPv4 address.");
      }
    }

    if (descriptor.id == ComponentId::Fingerprint) {
      // V13
      const std::string apiKey = valueOf("FINGERPRINT_ENGINE_API_KEY");
      const bool allowNoAuth = ks::installer::ParseFlag(valueOf("FINGERPRINT_ENGINE_ALLOW_NO_AUTH"), false);
      const std::string apiKeyField = fieldFor("FINGERPRINT_ENGINE_API_KEY", descriptor.key);
      if (apiKey.empty()) {
        if (!allowNoAuth) {
          AddIssue(issues, IssueSeverity::Error, apiKeyField, "The engine API key is required unless FINGERPRINT_ENGINE_ALLOW_NO_AUTH is true.");
        }
      } else if (!IsPlaceholder(apiKey) && apiKey.size() < 32) {
        AddIssue(issues, IssueSeverity::Warning, apiKeyField, "API key is shorter than 32 characters.");
      }

      // V14
      if (allowNoAuth) {
        AddIssue(issues, IssueSeverity::Warning, fieldFor("FINGERPRINT_ENGINE_ALLOW_NO_AUTH", descriptor.key),
                 "The engine accepts requests without an API key. Development only.");
      }
      if (ks::installer::ParseFlag(valueOf("FINGERPRINT_SERVICE_SIMULATION"), false)) {
        AddIssue(issues, IssueSeverity::Warning, fieldFor("FINGERPRINT_SERVICE_SIMULATION", descriptor.key),
                 "The scanner is simulated. Development only.");
      }

      // V23
      for (const char* numericKey : {"FINGERPRINT_ENGINE_MATCH_THRESHOLD", "FINGERPRINT_ENGINE_MATCH_MARGIN"}) {
        if (const EnvEntry* entry = lookup(numericKey)) {
          double value = 0.0;
          if (!ParseDecimal(entry->value, value) || value < 0.0 || value > 1.0) {
            AddIssue(issues, IssueSeverity::Error, fieldFor(numericKey, descriptor.key), "Must be a number between 0 and 1.");
          }
        }
      }

      // V24
      if (const EnvEntry* entry = lookup("FINGERPRINT_MIN_QUALITY"); entry != nullptr && !IsWholeNumberInRange(entry->value, 0, 100)) {
        AddIssue(issues, IssueSeverity::Error, fieldFor("FINGERPRINT_MIN_QUALITY", descriptor.key), "Must be a whole number between 0 and 100.");
      }
    }

    if (descriptor.id == ComponentId::Relay) {
      // V15
      const std::string token = valueOf("RELAY_GATEWAY_TOKEN");
      const std::string tokenField = fieldFor("RELAY_GATEWAY_TOKEN", descriptor.key);
      if (token.empty()) {
        AddIssue(issues, IssueSeverity::Error, tokenField, "The relay gateway token is required.");
      } else if (!IsPlaceholder(token) && token.size() < 16) {
        AddIssue(issues, IssueSeverity::Warning, tokenField, "Token is shorter than 16 characters.");
      }

      // V19
      if (const EnvEntry* entry = lookup("RELAY_TOPIC_PREFIX"); entry != nullptr && entry->value.front() != '/') {
        AddIssue(issues, IssueSeverity::Warning, fieldFor("RELAY_TOPIC_PREFIX", descriptor.key),
                 "Topic prefix usually starts with '/' (the gateway normalises it).");
      }

      // V20
      if (const EnvEntry* entry = lookup("RELAY_CHANNEL"); entry != nullptr && !IsWholeNumberInRange(entry->value, 1, 32)) {
        AddIssue(issues, IssueSeverity::Error, fieldFor("RELAY_CHANNEL", descriptor.key), "Channel must be between 1 and 32.");
      }

      // V21
      if (const EnvEntry* entry = lookup("RELAY_RESET_CHANNELS")) {
        bool ok = true;
        std::size_t start = 0;
        int count = 0;
        const std::string& list = entry->value;
        while (start <= list.size()) {
          const std::size_t comma = list.find(',', start);
          const std::string piece = list.substr(start, comma == std::string::npos ? std::string::npos : comma - start);
          if (!IsWholeNumberInRange(piece, 1, 32)) {
            ok = false;
            break;
          }
          ++count;
          if (comma == std::string::npos) {
            break;
          }
          start = comma + 1;
        }
        if (!ok || count == 0) {
          AddIssue(issues, IssueSeverity::Error, fieldFor("RELAY_RESET_CHANNELS", descriptor.key),
                   "Use a comma-separated list of channels between 1 and 32.");
        }
      }

      // V22
      if (const EnvEntry* entry = lookup("MQTT_QOS"); entry != nullptr && !IsWholeNumberInRange(entry->value, 0, 2)) {
        AddIssue(issues, IssueSeverity::Error, fieldFor("MQTT_QOS", descriptor.key), "QoS must be 0, 1 or 2.");
      }

      // V25
      if (installViaChoco || configureListener) {
        if (valueOf("MQTT_PASSWORD").empty()) {
          AddIssue(issues, IssueSeverity::Error, fieldFor("MQTT_PASSWORD", descriptor.key),
                   "A broker password is required when the installer sets up Mosquitto.");
        }
        if (valueOf("MQTT_USERNAME").empty()) {
          AddIssue(issues, IssueSeverity::Error, fieldFor("MQTT_USERNAME", descriptor.key),
                   "A broker username is required when the installer sets up Mosquitto.");
        }
      }

      // V26
      if (configureListener && !mqttUrlSet) {
        const std::string mqttHost = valueOf("MQTT_HOST");
        if (!mqttHost.empty() && !ks::installer::IsLoopbackHost(mqttHost)) {
          AddIssue(issues, IssueSeverity::Warning, fieldFor("MQTT_HOST", descriptor.key),
                   "Mosquitto is configured on this PC but MQTT_HOST points elsewhere.");
        }
      }

      // V27
      if (const EnvEntry* entry = lookup("MQTT_URL"); entry != nullptr && !StartsWithAny(entry->value, {"mqtt://", "mqtts://", "ws://", "wss://"})) {
        AddIssue(issues, IssueSeverity::Error, fieldFor("MQTT_URL", descriptor.key),
                 "Broker URL must start with mqtt://, mqtts://, ws:// or wss://.");
      }

      // V18 for the listener bind address
      if (const json* bind = mosquittoNode != nullptr ? FindMember(*mosquittoNode, "bind_address") : nullptr) {
        const std::string bindAddress = bind->is_string() ? Trim(bind->get<std::string>()) : std::string{};
        if (!bind->is_string() || (!bindAddress.empty() && !ks::installer::IsIpv4OrAny(bindAddress))) {
          AddIssue(issues, IssueSeverity::Error, "components.relay.mosquitto.bind_address", "Use 127.0.0.1, 0.0.0.0 or an IPv4 address.");
        }
      }
    }

    // V33
    if (!manageRules) {
      for (const auto& rule : descriptor.firewallRules) {
        const std::string host = valueOf(rule.hostEnvKey).empty() ? rule.defaultHost : valueOf(rule.hostEnvKey);
        if (ks::installer::IsLoopbackHost(host)) {
          continue;
        }
        int port = rule.defaultPort;
        for (const auto& effectivePort : effectivePorts) {
          if (effectivePort.key == rule.portEnvKey) {
            port = effectivePort.port;
          }
        }
        AddIssue(issues, IssueSeverity::Warning, "firewall.manage_rules",
                 rule.label + " listens on " + host + ":" + std::to_string(port) + "; open the firewall port by hand.");
      }
    }
  }

  // V17
  for (std::size_t i = 0; i < effectivePorts.size(); ++i) {
    for (std::size_t j = i + 1; j < effectivePorts.size(); ++j) {
      if (effectivePorts[i].port == effectivePorts[j].port) {
        AddIssue(issues, IssueSeverity::Error, "env",
                 "Ports must be different: " + effectivePorts[i].key + " and " + effectivePorts[j].key + " are both "
                     + std::to_string(effectivePorts[i].port) + ".");
      }
    }
  }

  // V28 (+ V12 for the token)
  if (const json* legacyKey = FindMember(model, "cloudflared_key")) {
    if (!legacyKey->is_string() || !Trim(legacyKey->get<std::string>()).empty()) {
      AddIssue(issues, IssueSeverity::Warning, "cloudflared_key", "cloudflared_key is a legacy alias; use cloudflared_token.");
    }
  }
  {
    const json* tokenNode = FindMember(model, "cloudflared_token");
    if (tokenNode != nullptr && !tokenNode->is_string()) {
      AddIssue(issues, IssueSeverity::Error, "cloudflared_token", "Not a Cloudflare connector token (expected base64 JSON with a, t and s).");
    } else {
      const std::string token = tokenNode != nullptr ? Trim(tokenNode->get<std::string>()) : std::string{};
      if (token.empty()) {
        AddIssue(issues, IssueSeverity::Info, "cloudflared_token", "No Cloudflare tunnel will be installed.");
      } else if (IsPlaceholder(token)) {
        AddIssue(issues, IssueSeverity::Error, "cloudflared_token", "Replace the placeholder with a real value.");
      } else if (!IsCloudflaredConnectorToken(token)) {
        AddIssue(issues, IssueSeverity::Error, "cloudflared_token", "Not a Cloudflare connector token (expected base64 JSON with a, t and s).");
      }
    }
  }

  // V29
  if (const json* overridesMember = FindMember(model, "optional_overrides")) {
    if (!overridesMember->is_object()) {
      AddIssue(issues, IssueSeverity::Error, "optional_overrides", "optional_overrides must be an object.");
    } else {
      const json& overrides = *overridesMember;
      const auto checkSeconds = [&](const char* key) {
        const json* value = FindMember(overrides, key);
        if (value == nullptr) {
          return;
        }
        if (!value->is_number_integer() || value->get<long long>() < 1 || value->get<long long>() > INT_MAX) {
          AddIssue(issues, IssueSeverity::Error, std::string("optional_overrides.") + key, "Expected a whole number of seconds (at least 1).");
        }
      };
      const auto checkBool = [&](const char* key) {
        const json* value = FindMember(overrides, key);
        if (value != nullptr && !value->is_boolean()) {
          AddIssue(issues, IssueSeverity::Error, std::string("optional_overrides.") + key, "Expected true or false.");
        }
      };

      for (const char* key : {"npm_install_timeout_seconds", "choco_install_timeout_seconds", "cloudflared_install_timeout_seconds",
                              "service_startup_delay_seconds", "health_check_timeout_seconds"}) {
        checkSeconds(key);
      }
      for (const char* legacyAlias : {"max_npm_install_timeout_seconds", "max_choco_install_timeout_seconds"}) {
        if (overrides.contains(legacyAlias)) {
          AddIssue(issues, IssueSeverity::Warning, std::string("optional_overrides.") + legacyAlias,
                   std::string(legacyAlias) + " is a legacy alias; use "
                       + (std::string(legacyAlias) == "max_npm_install_timeout_seconds" ? "npm_install_timeout_seconds" : "choco_install_timeout_seconds") + ".");
          checkSeconds(legacyAlias);
        }
      }
      checkBool("tray_enabled");
      checkBool("retire_legacy_fingerprint_service");

      if (const json* registry = FindMember(overrides, "npm_registry")) {
        const std::string value = registry->is_string() ? Trim(registry->get<std::string>()) : std::string{};
        if (!registry->is_string() || (!value.empty() && !StartsWithAny(value, {"http://", "https://"}))) {
          AddIssue(issues, IssueSeverity::Error, "optional_overrides.npm_registry", "Registry must be an http(s) URL.");
        }
      }
    }
  }

  // V30
  const json* filesNode = nullptr;
  if (const json* filesMember = FindMember(model, "files")) {
    if (!filesMember->is_object()) {
      AddIssue(issues, IssueSeverity::Error, "files", "files must map a package path to a source path.");
    } else {
      filesNode = filesMember;
      for (auto it = filesNode->begin(); it != filesNode->end(); ++it) {
        if (!it->is_string() || Trim(it->get<std::string>()).empty()) {
          AddIssue(issues, IssueSeverity::Error, "files." + it.key(), "files." + it.key() + " must be a path.");
        }
      }
    }
  }

  // V34
  if (fingerprintOn && !repoRoot.empty()) {
    std::filesystem::path addonPath = repoRoot / kAddonRepoRelativePath;
    if (filesNode != nullptr) {
      if (const json* mapped = FindMember(*filesNode, kAddonLogicalName); mapped != nullptr && mapped->is_string()) {
        const std::string source = Trim(mapped->get<std::string>());
        if (!source.empty()) {
          const std::filesystem::path candidate = PathFromUtf8(source);
          addonPath = candidate.is_absolute() ? candidate : repoRoot / candidate;
        }
      }
    }

    std::error_code ec;
    if (!std::filesystem::exists(addonPath, ec)) {
      AddIssue(issues, IssueSeverity::Warning, std::string("files.") + kAddonLogicalName,
               "dpudd-addon.node is not built; run 'npm run build:addon' in kiosk-service before packaging.");
    }
  }

  // Offline database: one set of rules, the loader's, so the GUI and the CLI can never disagree about
  // what goes into SQL, the app's .env and the Caddyfile. Plus the archive the bundle cannot go without.
  if (enabled["database"]) {
    ks::installer::ManifestParseResult parsed;
    std::string parseError;
    if (ks::installer::ParseManifest(model, parsed, parseError)) {
      for (const auto& issue : parsed.issues) {
        if (issue.field.rfind("components.database", 0) == 0 || issue.field.rfind("env.database.", 0) == 0) {
          AddIssue(issues, issue.severity, issue.field, issue.message);
        }
      }
    }
    if (!repoRoot.empty()) {
      std::error_code ec;
      if (!std::filesystem::exists(repoRoot / "KS-Auto" / "KioskServiceDeployer" / "build" / "offline-app.zip", ec)) {
        AddIssue(issues, IssueSeverity::Warning, "components.database",
                 "build\\offline-app.zip is not built yet; run scripts\\Build-OfflineApp.ps1 before generating (or put offline-app.zip beside the installer).");
      }
    }
  }

  return issues;
}

bool SchemaValidator::HasErrors(const std::vector<ValidationIssue>& issues) {
  return std::any_of(issues.begin(), issues.end(), [](const ValidationIssue& issue) {
    return issue.severity == IssueSeverity::Error;
  });
}

} // namespace ks::configurator
