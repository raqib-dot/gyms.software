#pragma once

#include <map>
#include <string>
#include <string_view>
#include <vector>

namespace ks::installer {

using EnvMap = std::map<std::string, std::string>;

enum class ComponentId { Fingerprint, Relay, Database };
enum class PrerequisiteKind { None, DigitalPersonaSdk, MosquittoBroker, OfflineHub };

struct HealthProbeSpec {
  std::string hostEnvKey;
  std::string defaultHost;
  std::string portEnvKey;
  int defaultPort{0};
  std::string path;
  std::string bearerEnvKey;
  std::string statusField;
  std::string statusOkValue;
  std::string degradedField;
};

struct TrayStatusSpec {
  std::string scheme;
  std::string hostEnvKey;
  std::string defaultHost;
  std::string portEnvKey;
  int defaultPort{0};
  std::string path;
  std::string detailField;
  std::string detailTrueText;
  std::string detailFalseText;
};

struct FirewallRuleSpec {
  std::string label;
  std::string hostEnvKey;
  std::string defaultHost;
  std::string portEnvKey;
  int defaultPort{0};
};

struct ComponentDescriptor {
  ComponentId id{ComponentId::Fingerprint};
  std::string key;
  std::string displayName;
  std::string enableEnvKey;
  bool enabledByDefault{true};
  std::vector<std::string> requiredEnvKeys;
  std::vector<std::string> secretEnvKeys;
  std::vector<std::string> portEnvKeys;
  std::vector<std::string> hostEnvKeys;
  PrerequisiteKind prerequisite{PrerequisiteKind::None};
  HealthProbeSpec health;
  TrayStatusSpec tray;
  std::vector<FirewallRuleSpec> firewallRules;
};

// Catalog order is the merge order for env groups and the display order everywhere.
[[nodiscard]] const std::vector<ComponentDescriptor>& Components();
[[nodiscard]] const ComponentDescriptor& Component(ComponentId id);
[[nodiscard]] const ComponentDescriptor* FindComponent(std::string_view key);

struct HealthProbe {
  std::string url;
  // Value of the Authorization header ("Bearer <key>"); empty when the probe needs none.
  std::string authorizationHeader;
};

enum class HealthState { Healthy, Degraded, Unhealthy };

struct HealthResult {
  HealthState state{HealthState::Unhealthy};
  std::string detail;
};

[[nodiscard]] HealthProbe BuildHealthProbe(const ComponentDescriptor& component, const EnvMap& env);
[[nodiscard]] HealthResult EvaluateHealth(const ComponentDescriptor& component, int httpStatus, const std::string& body);

// ""/"0.0.0.0"/"::"/"localhost" -> "127.0.0.1"; anything else is returned trimmed.
[[nodiscard]] std::string ProbeHost(const std::string& configuredHost);
// 127/8, localhost, ::1
[[nodiscard]] bool IsLoopbackHost(const std::string& host);
// dotted IPv4 (including 0.0.0.0); "localhost" is rejected because Node binds ::1 for it while the probes use 127.0.0.1
[[nodiscard]] bool IsIpv4OrAny(const std::string& host);

struct FirewallRule {
  std::string displayName;
  int port{0};
};

// One rule per FirewallRuleSpec whose effective host is not loopback: "<serviceName> <label> <port>".
[[nodiscard]] std::vector<FirewallRule> BuildFirewallRules(const std::string& serviceName, const ComponentDescriptor& component, const EnvMap& env);

// Case-insensitive: contains KEY, TOKEN, SECRET, PASSWORD or PASSWD.
[[nodiscard]] bool IsSecretKeyName(std::string_view key);

[[nodiscard]] int EnvInt(const EnvMap& env, const std::string& key, int fallback);
[[nodiscard]] std::string EnvStr(const EnvMap& env, const std::string& key, const std::string& fallback);

} // namespace ks::installer
