#include "TrayConfig.h"

#include "ComponentCatalog.h"
#include "ConfigPackageManager.h"

#include <gtest/gtest.h>
#include <nlohmann/json.hpp>

#include <string>
#include <vector>

namespace ks::installer {

namespace {

using nlohmann::json;

ConfigData MakeConfig() {
  ConfigData config;
  config.installPath = L"C:\\GymKioskService";
  config.serviceName = "GymKioskService";
  config.componentEnabled = {{"fingerprint", true}, {"relay", true}};
  config.env = {
      {"FINGERPRINT_SERVICE_HOST", "127.0.0.1"},
      {"FINGERPRINT_SERVICE_PORT", "8765"},
      {"FINGERPRINT_ENGINE_PORT", "8766"},
      {"RELAY_GATEWAY_HOST", "127.0.0.1"},
      {"RELAY_GATEWAY_PORT", "8787"},
      {"FINGERPRINT_SERVICE_ENABLED", "true"},
      {"RELAY_GATEWAY_ENABLED", "true"},
  };
  return config;
}

// Every key at every depth.
void CollectKeys(const json& node, std::vector<std::string>& keys) {
  if (!node.is_object()) {
    return;
  }
  for (auto it = node.begin(); it != node.end(); ++it) {
    keys.push_back(it.key());
    CollectKeys(it.value(), keys);
  }
}

} // namespace

TEST(TrayConfigTests, BuildTrayConfigJson_UrlsAndLabels) {
  const json tray = BuildTrayConfigJson(MakeConfig(), L"C:\\GymKioskService\\");

  ASSERT_TRUE(tray.is_object());
  EXPECT_EQ(tray.at("service_name").get<std::string>(), "GymKioskService");
  EXPECT_EQ(tray.at("install_path").get<std::string>(), "C:\\GymKioskService") << "trailing separator stripped";
  EXPECT_EQ(tray.at("log_dir").get<std::string>(), "C:\\GymKioskService\\logs");

  const json& components = tray.at("components");
  ASSERT_TRUE(components.is_object());
  EXPECT_EQ(components.size(), 3u);

  // The offline database's sync status, off unless the package enables it.
  const json& database = components.at("database");
  EXPECT_FALSE(database.at("enabled").get<bool>());
  EXPECT_EQ(database.at("label").get<std::string>(), "Offline database");
  EXPECT_EQ(database.at("status_url").get<std::string>(), "http://127.0.0.1:8788/health");
  EXPECT_EQ(database.at("detail_field").get<std::string>(), "cloud_reachable");

  const json& fingerprint = components.at("fingerprint");
  EXPECT_TRUE(fingerprint.at("enabled").is_boolean());
  EXPECT_TRUE(fingerprint.at("enabled").get<bool>());
  EXPECT_EQ(fingerprint.at("label").get<std::string>(), "Fingerprint scanner");
  EXPECT_EQ(fingerprint.at("status_url").get<std::string>(), "ws://127.0.0.1:8765");
  EXPECT_EQ(fingerprint.at("detail_field").get<std::string>(), "scannerReady");
  EXPECT_EQ(fingerprint.at("detail_true").get<std::string>(), "scanner connected");
  EXPECT_EQ(fingerprint.at("detail_false").get<std::string>(), "no scanner detected");

  const json& relay = components.at("relay");
  EXPECT_TRUE(relay.at("enabled").is_boolean());
  EXPECT_TRUE(relay.at("enabled").get<bool>());
  EXPECT_EQ(relay.at("label").get<std::string>(), "Turnstile relay");
  EXPECT_EQ(relay.at("status_url").get<std::string>(), "http://127.0.0.1:8787/health");
  EXPECT_EQ(relay.at("detail_field").get<std::string>(), "mqtt_connected");
  EXPECT_EQ(relay.at("detail_true").get<std::string>(), "MQTT connected");
  EXPECT_EQ(relay.at("detail_false").get<std::string>(), "MQTT not connected");

  // A disabled component is still listed, with enabled=false, so the tray shows "<label>: off".
  ConfigData relayOff = MakeConfig();
  relayOff.componentEnabled["relay"] = false;
  const json trayRelayOff = BuildTrayConfigJson(relayOff, L"C:\\GymKioskService");
  EXPECT_FALSE(trayRelayOff.at("components").at("relay").at("enabled").get<bool>());
  EXPECT_TRUE(trayRelayOff.at("components").at("fingerprint").at("enabled").get<bool>());
  EXPECT_EQ(trayRelayOff.at("install_path").get<std::string>(), "C:\\GymKioskService");

  // Empty service name falls back to the product default.
  ConfigData unnamed = MakeConfig();
  unnamed.serviceName.clear();
  EXPECT_EQ(BuildTrayConfigJson(unnamed, L"C:\\GymKioskService").at("service_name").get<std::string>(), "GymKioskService");
}

TEST(TrayConfigTests, BuildTrayConfigJson_ZeroHostBecomesLoopback) {
  ConfigData config = MakeConfig();
  config.env["FINGERPRINT_SERVICE_HOST"] = "localhost";
  config.env["FINGERPRINT_SERVICE_PORT"] = "9765";
  config.env["RELAY_GATEWAY_HOST"] = "0.0.0.0";
  config.env["RELAY_GATEWAY_PORT"] = "9787";

  const json tray = BuildTrayConfigJson(config, L"C:\\GymKioskService");

  EXPECT_EQ(tray.at("components").at("fingerprint").at("status_url").get<std::string>(), "ws://127.0.0.1:9765");
  EXPECT_EQ(tray.at("components").at("relay").at("status_url").get<std::string>(), "http://127.0.0.1:9787/health");

  // Missing host/port keys use the catalog defaults (relay default host 0.0.0.0 -> loopback).
  ConfigData bare = MakeConfig();
  bare.env.clear();
  const json trayBare = BuildTrayConfigJson(bare, L"C:\\GymKioskService");
  EXPECT_EQ(trayBare.at("components").at("fingerprint").at("status_url").get<std::string>(), "ws://127.0.0.1:8765");
  EXPECT_EQ(trayBare.at("components").at("relay").at("status_url").get<std::string>(), "http://127.0.0.1:8787/health");

  // A LAN host stays as configured (the tray runs on the same PC, so it can reach it).
  ConfigData lan = MakeConfig();
  lan.env["RELAY_GATEWAY_HOST"] = "192.0.2.20";
  const json trayLan = BuildTrayConfigJson(lan, L"C:\\GymKioskService");
  EXPECT_EQ(trayLan.at("components").at("relay").at("status_url").get<std::string>(), "http://192.0.2.20:8787/health");
}

TEST(TrayConfigTests, BuildTrayConfigJson_LogDirFromEnv) {
  ConfigData config = MakeConfig();
  config.env["KIOSK_SERVICE_LOG_DIR"] = "D:\\kiosk-logs\\gym";

  const json tray = BuildTrayConfigJson(config, L"C:\\GymKioskService");
  EXPECT_EQ(tray.at("log_dir").get<std::string>(), "D:\\kiosk-logs\\gym");

  // Blank value falls back to <installDir>\logs.
  config.env["KIOSK_SERVICE_LOG_DIR"] = "   ";
  const json trayBlank = BuildTrayConfigJson(config, L"D:\\Kiosk");
  EXPECT_EQ(trayBlank.at("log_dir").get<std::string>(), "D:\\Kiosk\\logs");

  config.env.erase("KIOSK_SERVICE_LOG_DIR");
  const json trayAbsent = BuildTrayConfigJson(config, L"D:\\Kiosk\\");
  EXPECT_EQ(trayAbsent.at("log_dir").get<std::string>(), "D:\\Kiosk\\logs");
}

TEST(TrayConfigTests, BuildTrayConfigJson_ContainsNoSecretValues) {
  const std::string apiKey = "SECRET-API-KEY-VALUE-0123456789";
  const std::string relayToken = "SECRET-RELAY-TOKEN-VALUE-0123456789";
  const std::string mqttPassword = "SECRET-MQTT-PASSWORD-VALUE";
  const std::string tunnelToken = "SECRET-CLOUDFLARED-TOKEN-VALUE";

  ConfigData config = MakeConfig();
  config.cloudflaredToken = tunnelToken;
  config.mosquitto.username = "gym_relay";
  config.mosquitto.password = mqttPassword;
  config.env["FINGERPRINT_ENGINE_API_KEY"] = apiKey;
  config.env["RELAY_GATEWAY_TOKEN"] = relayToken;
  config.env["MQTT_PASSWORD"] = mqttPassword;
  config.env["MQTT_USERNAME"] = "gym_relay";

  const json tray = BuildTrayConfigJson(config, L"C:\\GymKioskService");
  const std::string dumped = tray.dump();

  EXPECT_EQ(dumped.find(apiKey), std::string::npos);
  EXPECT_EQ(dumped.find(relayToken), std::string::npos);
  EXPECT_EQ(dumped.find(mqttPassword), std::string::npos);
  EXPECT_EQ(dumped.find(tunnelToken), std::string::npos);
  EXPECT_EQ(dumped.find("gym_relay"), std::string::npos) << "broker credentials never reach the tray";

  std::vector<std::string> keys;
  CollectKeys(tray, keys);
  EXPECT_FALSE(keys.empty());
  for (const auto& key : keys) {
    EXPECT_FALSE(IsSecretKeyName(key)) << "tray-config.json carries a secret-looking key: " << key;
  }

  // Only the documented top-level keys.
  EXPECT_EQ(tray.size(), 4u);
  EXPECT_TRUE(tray.contains("service_name"));
  EXPECT_TRUE(tray.contains("install_path"));
  EXPECT_TRUE(tray.contains("log_dir"));
  EXPECT_TRUE(tray.contains("components"));
  EXPECT_FALSE(tray.contains("env"));
}

} // namespace ks::installer
