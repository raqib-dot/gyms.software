#include "ComponentCatalog.h"

#include <gtest/gtest.h>

#include <set>
#include <string>

namespace ks::installer {

TEST(ComponentCatalogTests, CatalogHasUniqueKeysAndEnableEnvKeys) {
  const auto& components = Components();
  ASSERT_EQ(components.size(), 3u);

  std::set<std::string> keys;
  std::set<std::string> enableKeys;
  for (const auto& component : components) {
    EXPECT_TRUE(keys.insert(component.key).second) << "duplicate key " << component.key;
    EXPECT_TRUE(enableKeys.insert(component.enableEnvKey).second) << "duplicate enable key " << component.enableEnvKey;
    EXPECT_FALSE(component.displayName.empty());
    EXPECT_EQ(FindComponent(component.key), &component);
    EXPECT_EQ(&Component(component.id), &component);
  }

  EXPECT_EQ(components[0].key, "fingerprint");
  EXPECT_EQ(components[0].displayName, "Fingerprint scanner");
  EXPECT_EQ(components[0].enableEnvKey, "FINGERPRINT_SERVICE_ENABLED");
  EXPECT_EQ(components[0].prerequisite, PrerequisiteKind::DigitalPersonaSdk);

  EXPECT_EQ(components[1].key, "relay");
  EXPECT_EQ(components[1].displayName, "Turnstile relay");
  EXPECT_EQ(components[1].enableEnvKey, "RELAY_GATEWAY_ENABLED");
  EXPECT_EQ(components[1].prerequisite, PrerequisiteKind::MosquittoBroker);

  // The fingerprint and relay components need a secret; the offline database keeps its own in
  // components.database, so it has none in env and is off unless a manifest turns it on.
  EXPECT_FALSE(components[0].requiredEnvKeys.empty());
  EXPECT_FALSE(components[1].requiredEnvKeys.empty());

  EXPECT_EQ(components[2].key, "database");
  EXPECT_EQ(components[2].displayName, "Offline database");
  EXPECT_EQ(components[2].enableEnvKey, "DATABASE_SYNC_ENABLED");
  EXPECT_EQ(components[2].prerequisite, PrerequisiteKind::OfflineHub);
  EXPECT_FALSE(components[2].enabledByDefault);
  EXPECT_TRUE(components[2].requiredEnvKeys.empty());
  EXPECT_TRUE(components[2].firewallRules.empty());

  EXPECT_EQ(FindComponent("unknown"), nullptr);
}

TEST(ComponentCatalogTests, BuildHealthProbe_DatabaseProbesTheSyncStatusPort) {
  const HealthProbe defaults = BuildHealthProbe(Component(ComponentId::Database), EnvMap{});
  EXPECT_EQ(defaults.url, "http://127.0.0.1:8788/health");
  EXPECT_TRUE(defaults.authorizationHeader.empty());

  const HealthProbe custom = BuildHealthProbe(Component(ComponentId::Database), EnvMap{{"DATABASE_SYNC_STATUS_PORT", "9788"}});
  EXPECT_EQ(custom.url, "http://127.0.0.1:9788/health");
}

TEST(ComponentCatalogTests, EvaluateHealth_DatabaseWithoutTheServerIsDegradedNotDown) {
  const auto& database = Component(ComponentId::Database);

  const HealthResult reachable = EvaluateHealth(database, 200, R"({"success":true,"status":"ok","cloud_reachable":true})");
  EXPECT_EQ(reachable.state, HealthState::Healthy);

  // The internet being down is what the PC is for; the installer reports it and carries on.
  const HealthResult cutOff = EvaluateHealth(database, 200, R"({"success":true,"status":"ok","cloud_reachable":false})");
  EXPECT_EQ(cutOff.state, HealthState::Degraded);

  // Before the first run finishes the loop has no answer yet (null).
  const HealthResult unknown = EvaluateHealth(database, 200, R"({"success":true,"status":"ok","cloud_reachable":null})");
  EXPECT_EQ(unknown.state, HealthState::Degraded);
}

TEST(ComponentCatalogTests, BuildHealthProbe_FingerprintUsesBearerAndEnginePort) {
  const EnvMap env{
      {"FINGERPRINT_SERVICE_HOST", "127.0.0.1"},
      {"FINGERPRINT_SERVICE_PORT", "8765"},
      {"FINGERPRINT_ENGINE_PORT", "9766"},
      {"FINGERPRINT_ENGINE_API_KEY", "engine-key-123"},
  };

  const HealthProbe probe = BuildHealthProbe(Component(ComponentId::Fingerprint), env);

  EXPECT_EQ(probe.url, "http://127.0.0.1:9766/health");
  EXPECT_EQ(probe.authorizationHeader, "Bearer engine-key-123");

  // Defaults: engine port 8766, no header when the key is absent.
  const HealthProbe defaults = BuildHealthProbe(Component(ComponentId::Fingerprint), EnvMap{});
  EXPECT_EQ(defaults.url, "http://127.0.0.1:8766/health");
  EXPECT_TRUE(defaults.authorizationHeader.empty());
}

TEST(ComponentCatalogTests, BuildHealthProbe_RelayZeroHostProbesLoopback) {
  const EnvMap env{
      {"RELAY_GATEWAY_HOST", "0.0.0.0"},
      {"RELAY_GATEWAY_PORT", "8787"},
      {"RELAY_GATEWAY_TOKEN", "relay-token"},
  };

  const HealthProbe probe = BuildHealthProbe(Component(ComponentId::Relay), env);

  EXPECT_EQ(probe.url, "http://127.0.0.1:8787/health");
  EXPECT_TRUE(probe.authorizationHeader.empty()) << "relay /health takes no bearer";

  const HealthProbe defaults = BuildHealthProbe(Component(ComponentId::Relay), EnvMap{});
  EXPECT_EQ(defaults.url, "http://127.0.0.1:8787/health");

  EXPECT_EQ(ProbeHost(""), "127.0.0.1");
  EXPECT_EQ(ProbeHost("::"), "127.0.0.1");
  EXPECT_EQ(ProbeHost("localhost"), "127.0.0.1");
  EXPECT_EQ(ProbeHost(" 192.0.2.20 "), "192.0.2.20");
}

TEST(ComponentCatalogTests, EvaluateHealth_OkWithDegradedField) {
  const ComponentDescriptor& relay = Component(ComponentId::Relay);

  const HealthResult degraded = EvaluateHealth(relay, 200, R"({"status":"ok","mqtt_connected":false})");
  EXPECT_EQ(degraded.state, HealthState::Degraded);
  EXPECT_EQ(degraded.detail, "mqtt_connected=false");

  const HealthResult missing = EvaluateHealth(relay, 200, R"({"status":"ok"})");
  EXPECT_EQ(missing.state, HealthState::Degraded);
  EXPECT_EQ(missing.detail, "mqtt_connected=false");

  const HealthResult nullField = EvaluateHealth(relay, 200, R"({"status":"ok","mqtt_connected":null})");
  EXPECT_EQ(nullField.state, HealthState::Degraded);

  const HealthResult healthy = EvaluateHealth(relay, 200, R"({"status":"ok","mqtt_connected":true})");
  EXPECT_EQ(healthy.state, HealthState::Healthy);

  const ComponentDescriptor& fingerprint = Component(ComponentId::Fingerprint);
  const HealthResult scanner = EvaluateHealth(fingerprint, 200, R"({"status":"ok","scanner_connected":true})");
  EXPECT_EQ(scanner.state, HealthState::Healthy);
  const HealthResult noScanner = EvaluateHealth(fingerprint, 200, R"({"status":"ok","scanner_connected":false})");
  EXPECT_EQ(noScanner.state, HealthState::Degraded);
  EXPECT_EQ(noScanner.detail, "scanner_connected=false");

  const HealthResult badStatus = EvaluateHealth(relay, 200, R"({"status":"error","mqtt_connected":true})");
  EXPECT_EQ(badStatus.state, HealthState::Unhealthy);
}

TEST(ComponentCatalogTests, EvaluateHealth_401IsUnhealthy) {
  const HealthResult rejected = EvaluateHealth(Component(ComponentId::Fingerprint), 401, R"({"error":"unauthorized"})");
  EXPECT_EQ(rejected.state, HealthState::Unhealthy);
  EXPECT_EQ(rejected.detail, "API key rejected");

  const HealthResult serverError = EvaluateHealth(Component(ComponentId::Relay), 500, "");
  EXPECT_EQ(serverError.state, HealthState::Unhealthy);
  EXPECT_NE(serverError.detail.find("500"), std::string::npos);

  const HealthResult noResponse = EvaluateHealth(Component(ComponentId::Relay), 0, "");
  EXPECT_EQ(noResponse.state, HealthState::Unhealthy);
}

TEST(ComponentCatalogTests, EvaluateHealth_NonJsonIsUnhealthy) {
  const HealthResult html = EvaluateHealth(Component(ComponentId::Relay), 200, "<html>ok</html>");
  EXPECT_EQ(html.state, HealthState::Unhealthy);

  const HealthResult empty = EvaluateHealth(Component(ComponentId::Relay), 200, "");
  EXPECT_EQ(empty.state, HealthState::Unhealthy);

  const HealthResult array = EvaluateHealth(Component(ComponentId::Relay), 200, "[1,2,3]");
  EXPECT_EQ(array.state, HealthState::Unhealthy);
}

TEST(ComponentCatalogTests, BuildFirewallRules_LoopbackYieldsNone) {
  // Fingerprint default host is 127.0.0.1: no rule.
  EXPECT_TRUE(BuildFirewallRules("GymKioskService", Component(ComponentId::Fingerprint), EnvMap{}).empty());

  const EnvMap localhost{{"FINGERPRINT_SERVICE_HOST", "localhost"}, {"FINGERPRINT_SERVICE_PORT", "8765"}};
  EXPECT_TRUE(BuildFirewallRules("GymKioskService", Component(ComponentId::Fingerprint), localhost).empty());

  const EnvMap relayLoopback{{"RELAY_GATEWAY_HOST", "127.0.0.1"}, {"RELAY_GATEWAY_PORT", "8787"}};
  EXPECT_TRUE(BuildFirewallRules("GymKioskService", Component(ComponentId::Relay), relayLoopback).empty());

  EXPECT_TRUE(IsLoopbackHost("127.0.0.1"));
  EXPECT_TRUE(IsLoopbackHost("127.255.0.9"));
  EXPECT_TRUE(IsLoopbackHost("::1"));
  EXPECT_TRUE(IsLoopbackHost("LOCALHOST"));
  EXPECT_FALSE(IsLoopbackHost("0.0.0.0"));
  EXPECT_FALSE(IsLoopbackHost("192.0.2.20"));
}

TEST(ComponentCatalogTests, BuildFirewallRules_AnyHostNamesRule) {
  // Relay default host is 0.0.0.0: one rule named "<service> <label> <port>".
  const auto relayRules = BuildFirewallRules("GymKioskService", Component(ComponentId::Relay), EnvMap{});
  ASSERT_EQ(relayRules.size(), 1u);
  EXPECT_EQ(relayRules[0].displayName, "GymKioskService Relay Gateway 8787");
  EXPECT_EQ(relayRules[0].port, 8787);

  const EnvMap lanFingerprint{
      {"FINGERPRINT_SERVICE_HOST", "192.0.2.20"},
      {"FINGERPRINT_SERVICE_PORT", "8765"},
      {"FINGERPRINT_ENGINE_PORT", "8766"},
  };
  const auto fingerprintRules = BuildFirewallRules("Kiosk-2", Component(ComponentId::Fingerprint), lanFingerprint);
  ASSERT_EQ(fingerprintRules.size(), 2u);
  EXPECT_EQ(fingerprintRules[0].displayName, "Kiosk-2 Fingerprint WebSocket 8765");
  EXPECT_EQ(fingerprintRules[0].port, 8765);
  EXPECT_EQ(fingerprintRules[1].displayName, "Kiosk-2 Fingerprint Engine 8766");
  EXPECT_EQ(fingerprintRules[1].port, 8766);

  EXPECT_TRUE(IsIpv4OrAny("0.0.0.0"));
  EXPECT_TRUE(IsIpv4OrAny("192.0.2.20"));
  EXPECT_FALSE(IsIpv4OrAny("localhost")) << "Node binds ::1 for localhost while the probes use 127.0.0.1";
  EXPECT_FALSE(IsIpv4OrAny("relay.local"));
  EXPECT_FALSE(IsIpv4OrAny("256.1.1.1"));
  EXPECT_FALSE(IsIpv4OrAny("::"));
}

TEST(ComponentCatalogTests, IsSecretKeyName_CaseInsensitive) {
  EXPECT_TRUE(IsSecretKeyName("FINGERPRINT_ENGINE_API_KEY"));
  EXPECT_TRUE(IsSecretKeyName("api_key"));
  EXPECT_TRUE(IsSecretKeyName("RELAY_GATEWAY_TOKEN"));
  EXPECT_TRUE(IsSecretKeyName("relayToken"));
  EXPECT_TRUE(IsSecretKeyName("MqttPassword"));
  EXPECT_TRUE(IsSecretKeyName("passwd_file"));
  EXPECT_TRUE(IsSecretKeyName("client_Secret"));

  EXPECT_FALSE(IsSecretKeyName("MQTT_HOST"));
  EXPECT_FALSE(IsSecretKeyName("RELAY_CHANNEL"));
  EXPECT_FALSE(IsSecretKeyName("KIOSK_SERVICE_LOG_DIR"));
  EXPECT_FALSE(IsSecretKeyName(""));

  EXPECT_EQ(EnvInt(EnvMap{{"P", "8080"}}, "P", 1), 8080);
  EXPECT_EQ(EnvInt(EnvMap{{"P", "abc"}}, "P", 1), 1);
  EXPECT_EQ(EnvInt(EnvMap{}, "P", 7), 7);
  EXPECT_EQ(EnvStr(EnvMap{{"H", "  0.0.0.0  "}}, "H", "x"), "0.0.0.0");
  EXPECT_EQ(EnvStr(EnvMap{{"H", "   "}}, "H", "fallback"), "fallback");
}

} // namespace ks::installer
