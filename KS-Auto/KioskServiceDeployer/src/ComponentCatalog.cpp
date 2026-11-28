#include "ComponentCatalog.h"

#include <nlohmann/json.hpp>

#include <cctype>
#include <cerrno>
#include <climits>
#include <cstdlib>

namespace ks::installer {

namespace {

using nlohmann::json;

constexpr const char* kWhitespace = " \t\r\n\v\f";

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

std::string ToUpper(std::string_view text) {
  std::string out(text);
  for (char& ch : out) {
    ch = static_cast<char>(std::toupper(static_cast<unsigned char>(ch)));
  }
  return out;
}

// Exactly four dot-separated decimal groups, each 1-3 digits and <= 255.
bool ParseIpv4(std::string_view text, unsigned (&octets)[4]) {
  int part = 0;
  std::string_view rest = text;
  while (true) {
    const auto dot = rest.find('.');
    const std::string_view piece = dot == std::string_view::npos ? rest : rest.substr(0, dot);
    if (piece.empty() || piece.size() > 3 || part >= 4) {
      return false;
    }
    unsigned value = 0;
    for (const char ch : piece) {
      if (ch < '0' || ch > '9') {
        return false;
      }
      value = value * 10 + static_cast<unsigned>(ch - '0');
    }
    if (value > 255) {
      return false;
    }
    octets[part++] = value;
    if (dot == std::string_view::npos) {
      break;
    }
    rest = rest.substr(dot + 1);
  }
  return part == 4;
}

const std::vector<ComponentDescriptor>& BuildCatalog() {
  static const std::vector<ComponentDescriptor> kComponents = {
      ComponentDescriptor{
          .id = ComponentId::Fingerprint,
          .key = "fingerprint",
          .displayName = "Fingerprint scanner",
          .enableEnvKey = "FINGERPRINT_SERVICE_ENABLED",
          .enabledByDefault = true,
          .requiredEnvKeys = {"FINGERPRINT_ENGINE_API_KEY"},
          .secretEnvKeys = {"FINGERPRINT_ENGINE_API_KEY"},
          .portEnvKeys = {"FINGERPRINT_SERVICE_PORT", "FINGERPRINT_ENGINE_PORT"},
          .hostEnvKeys = {"FINGERPRINT_SERVICE_HOST"},
          .prerequisite = PrerequisiteKind::DigitalPersonaSdk,
          .health = HealthProbeSpec{
              .hostEnvKey = "FINGERPRINT_SERVICE_HOST",
              .defaultHost = "127.0.0.1",
              .portEnvKey = "FINGERPRINT_ENGINE_PORT",
              .defaultPort = 8766,
              .path = "/health",
              .bearerEnvKey = "FINGERPRINT_ENGINE_API_KEY",
              .statusField = "status",
              .statusOkValue = "ok",
              .degradedField = "scanner_connected",
          },
          .tray = TrayStatusSpec{
              .scheme = "ws",
              .hostEnvKey = "FINGERPRINT_SERVICE_HOST",
              .defaultHost = "127.0.0.1",
              .portEnvKey = "FINGERPRINT_SERVICE_PORT",
              .defaultPort = 8765,
              .path = "",
              .detailField = "scannerReady",
              .detailTrueText = "scanner connected",
              .detailFalseText = "no scanner detected",
          },
          .firewallRules = {
              FirewallRuleSpec{"Fingerprint WebSocket", "FINGERPRINT_SERVICE_HOST", "127.0.0.1", "FINGERPRINT_SERVICE_PORT", 8765},
              FirewallRuleSpec{"Fingerprint Engine", "FINGERPRINT_SERVICE_HOST", "127.0.0.1", "FINGERPRINT_ENGINE_PORT", 8766},
          },
      },
      ComponentDescriptor{
          .id = ComponentId::Relay,
          .key = "relay",
          .displayName = "Turnstile relay",
          .enableEnvKey = "RELAY_GATEWAY_ENABLED",
          .enabledByDefault = true,
          .requiredEnvKeys = {"RELAY_GATEWAY_TOKEN"},
          .secretEnvKeys = {"RELAY_GATEWAY_TOKEN", "MQTT_PASSWORD"},
          .portEnvKeys = {"RELAY_GATEWAY_PORT", "MQTT_PORT"},
          .hostEnvKeys = {"RELAY_GATEWAY_HOST", "MQTT_HOST"},
          .prerequisite = PrerequisiteKind::MosquittoBroker,
          .health = HealthProbeSpec{
              .hostEnvKey = "RELAY_GATEWAY_HOST",
              .defaultHost = "0.0.0.0",
              .portEnvKey = "RELAY_GATEWAY_PORT",
              .defaultPort = 8787,
              .path = "/health",
              .bearerEnvKey = "",
              .statusField = "status",
              .statusOkValue = "ok",
              .degradedField = "mqtt_connected",
          },
          .tray = TrayStatusSpec{
              .scheme = "http",
              .hostEnvKey = "RELAY_GATEWAY_HOST",
              .defaultHost = "0.0.0.0",
              .portEnvKey = "RELAY_GATEWAY_PORT",
              .defaultPort = 8787,
              .path = "/health",
              .detailField = "mqtt_connected",
              .detailTrueText = "MQTT connected",
              .detailFalseText = "MQTT not connected",
          },
          .firewallRules = {
              FirewallRuleSpec{"Relay Gateway", "RELAY_GATEWAY_HOST", "0.0.0.0", "RELAY_GATEWAY_PORT", 8787},
          },
      },
      // Offline mode: MySQL, PHP, Caddy and the Gyms Software app on this PC, kept in step with the gym's
      // server by kiosk-service/src/sync. Off unless the manifest asks for it: it needs the app bundle and
      // turns this PC into the gym's offline hub. Its settings live in components.database, not env; the
      // env group only tunes the sync loop. The web port's firewall rule comes from components.database.
      ComponentDescriptor{
          .id = ComponentId::Database,
          .key = "database",
          .displayName = "Offline database",
          .enableEnvKey = "DATABASE_SYNC_ENABLED",
          .enabledByDefault = false,
          .requiredEnvKeys = {},
          .secretEnvKeys = {},
          .portEnvKeys = {"DATABASE_SYNC_STATUS_PORT"},
          .hostEnvKeys = {"DATABASE_SYNC_STATUS_HOST"},
          .prerequisite = PrerequisiteKind::OfflineHub,
          .health = HealthProbeSpec{
              .hostEnvKey = "DATABASE_SYNC_STATUS_HOST",
              .defaultHost = "127.0.0.1",
              .portEnvKey = "DATABASE_SYNC_STATUS_PORT",
              .defaultPort = 8788,
              .path = "/health",
              .bearerEnvKey = "",
              .statusField = "status",
              .statusOkValue = "ok",
              .degradedField = "cloud_reachable",
          },
          .tray = TrayStatusSpec{
              .scheme = "http",
              .hostEnvKey = "DATABASE_SYNC_STATUS_HOST",
              .defaultHost = "127.0.0.1",
              .portEnvKey = "DATABASE_SYNC_STATUS_PORT",
              .defaultPort = 8788,
              .path = "/health",
              .detailField = "cloud_reachable",
              .detailTrueText = "gym server reachable",
              .detailFalseText = "gym server not reachable",
          },
          .firewallRules = {},
      },
  };
  return kComponents;
}

} // namespace

const std::vector<ComponentDescriptor>& Components() {
  return BuildCatalog();
}

const ComponentDescriptor& Component(ComponentId id) {
  const auto& all = Components();
  for (const auto& component : all) {
    if (component.id == id) {
      return component;
    }
  }
  // Every ComponentId has a catalog row; fall back to the first row rather than dereferencing nothing.
  return all.front();
}

const ComponentDescriptor* FindComponent(std::string_view key) {
  for (const auto& component : Components()) {
    if (component.key == key) {
      return &component;
    }
  }
  return nullptr;
}

HealthProbe BuildHealthProbe(const ComponentDescriptor& component, const EnvMap& env) {
  const auto& spec = component.health;
  HealthProbe probe;
  const std::string host = ProbeHost(EnvStr(env, spec.hostEnvKey, spec.defaultHost));
  const int port = EnvInt(env, spec.portEnvKey, spec.defaultPort);
  probe.url = "http://" + host + ":" + std::to_string(port) + spec.path;
  if (!spec.bearerEnvKey.empty()) {
    const std::string bearer = EnvStr(env, spec.bearerEnvKey, {});
    if (!bearer.empty()) {
      probe.authorizationHeader = "Bearer " + bearer;
    }
  }
  return probe;
}

HealthResult EvaluateHealth(const ComponentDescriptor& component, int httpStatus, const std::string& body) {
  if (httpStatus != 200) {
    if (httpStatus == 401) {
      return HealthResult{HealthState::Unhealthy, "API key rejected"};
    }
    if (httpStatus == 0) {
      return HealthResult{HealthState::Unhealthy, "no HTTP response"};
    }
    return HealthResult{HealthState::Unhealthy, "HTTP " + std::to_string(httpStatus)};
  }

  const json parsed = json::parse(body, nullptr, false);
  if (parsed.is_discarded() || !parsed.is_object()) {
    return HealthResult{HealthState::Unhealthy, "response is not JSON"};
  }

  const auto& spec = component.health;
  if (!spec.statusField.empty()) {
    const auto it = parsed.find(spec.statusField);
    if (it == parsed.end() || !it->is_string()) {
      return HealthResult{HealthState::Unhealthy, spec.statusField + " missing"};
    }
    const std::string status = it->get<std::string>();
    if (status != spec.statusOkValue) {
      return HealthResult{HealthState::Unhealthy, spec.statusField + "=" + status};
    }
  }

  if (!spec.degradedField.empty()) {
    const auto it = parsed.find(spec.degradedField);
    if (it == parsed.end() || !it->is_boolean() || !it->get<bool>()) {
      return HealthResult{HealthState::Degraded, spec.degradedField + "=false"};
    }
    return HealthResult{HealthState::Healthy, spec.degradedField + "=true"};
  }

  return HealthResult{HealthState::Healthy, spec.statusField + "=" + spec.statusOkValue};
}

std::string ProbeHost(const std::string& configuredHost) {
  const std::string trimmed = Trim(configuredHost);
  const std::string lowered = ToLower(trimmed);
  if (lowered.empty() || lowered == "0.0.0.0" || lowered == "::" || lowered == "localhost") {
    return "127.0.0.1";
  }
  return trimmed;
}

bool IsLoopbackHost(const std::string& host) {
  const std::string lowered = ToLower(Trim(host));
  if (lowered == "localhost" || lowered == "::1") {
    return true;
  }
  unsigned octets[4] = {0, 0, 0, 0};
  if (!ParseIpv4(lowered, octets)) {
    return false;
  }
  return octets[0] == 127;
}

bool IsIpv4OrAny(const std::string& host) {
  // "localhost" is deliberately not accepted: Node resolves it to ::1 first on Windows and binds only
  // the IPv6 loopback, while every probe, tray URL and BIOMETRIC_URL uses 127.0.0.1.
  const std::string lowered = ToLower(Trim(host));
  unsigned octets[4] = {0, 0, 0, 0};
  return ParseIpv4(lowered, octets);
}

std::vector<FirewallRule> BuildFirewallRules(const std::string& serviceName, const ComponentDescriptor& component, const EnvMap& env) {
  std::vector<FirewallRule> rules;
  for (const auto& spec : component.firewallRules) {
    const std::string host = EnvStr(env, spec.hostEnvKey, spec.defaultHost);
    if (IsLoopbackHost(host)) {
      continue;
    }
    const int port = EnvInt(env, spec.portEnvKey, spec.defaultPort);
    if (port < 1 || port > 65535) {
      continue;
    }
    rules.push_back(FirewallRule{serviceName + " " + spec.label + " " + std::to_string(port), port});
  }
  return rules;
}

bool IsSecretKeyName(std::string_view key) {
  const std::string upper = ToUpper(key);
  return upper.find("KEY") != std::string::npos
      || upper.find("TOKEN") != std::string::npos
      || upper.find("SECRET") != std::string::npos
      || upper.find("PASSWORD") != std::string::npos
      || upper.find("PASSWD") != std::string::npos;
}

int EnvInt(const EnvMap& env, const std::string& key, int fallback) {
  const std::string raw = EnvStr(env, key, {});
  if (raw.empty()) {
    return fallback;
  }
  errno = 0;
  char* end = nullptr;
  const long value = std::strtol(raw.c_str(), &end, 10);
  if (end == raw.c_str() || errno == ERANGE || value > INT_MAX || value < INT_MIN) {
    return fallback;
  }
  return static_cast<int>(value);
}

std::string EnvStr(const EnvMap& env, const std::string& key, const std::string& fallback) {
  const auto it = env.find(key);
  if (it == env.end()) {
    return fallback;
  }
  const std::string trimmed = Trim(it->second);
  if (trimmed.empty()) {
    return fallback;
  }
  return trimmed;
}

} // namespace ks::installer
