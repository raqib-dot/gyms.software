#include "ManifestLoader.h"

#include "ComponentCatalog.h"
#include "ValidationIssue.h"

#include <gtest/gtest.h>
#include <nlohmann/json.hpp>

#include <algorithm>
#include <filesystem>
#include <fstream>
#include <functional>
#include <iterator>
#include <map>
#include <regex>
#include <string>
#include <string_view>
#include <vector>

namespace ks::installer {

namespace {

using nlohmann::json;

const ValidationIssue* FindIssue(const std::vector<ValidationIssue>& issues, std::string_view message) {
  for (const auto& issue : issues) {
    if (issue.message == message) {
      return &issue;
    }
  }
  return nullptr;
}

bool HasErrorIssue(const std::vector<ValidationIssue>& issues) {
  for (const auto& issue : issues) {
    if (issue.severity == IssueSeverity::Error) {
      return true;
    }
  }
  return false;
}

std::string DescribeIssues(const std::vector<ValidationIssue>& issues) {
  std::string out;
  for (const auto& issue : issues) {
    out += issue.field + ": " + issue.message + "\n";
  }
  return out;
}

const std::map<std::string, bool> kBothEnabled{{"fingerprint", true}, {"relay", true}};

} // namespace

TEST(ManifestLoaderTests, FlattenEnv_GroupsMergeAndFlagsDerived) {
  json env = json::object();
  env["shared"]["KIOSK_SERVICE_LOG_RETENTION_DAYS"] = "30";
  env["fingerprint"]["FINGERPRINT_ENGINE_PORT"] = "8766";
  env["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "engine-key";
  env["relay"]["RELAY_GATEWAY_PORT"] = "8787";

  EnvMap out;
  std::vector<ValidationIssue> issues;
  std::string error;
  ASSERT_TRUE(FlattenEnv(env, kBothEnabled, out, issues, error)) << error;

  EXPECT_EQ(out.size(), 7u) << DescribeIssues(issues);
  EXPECT_EQ(out.at("DATABASE_SYNC_ENABLED"), "false") << "the offline database is off unless a manifest turns it on";
  EXPECT_EQ(out.at("KIOSK_SERVICE_LOG_RETENTION_DAYS"), "30");
  EXPECT_EQ(out.at("FINGERPRINT_ENGINE_PORT"), "8766");
  EXPECT_EQ(out.at("FINGERPRINT_ENGINE_API_KEY"), "engine-key");
  EXPECT_EQ(out.at("RELAY_GATEWAY_PORT"), "8787");
  EXPECT_EQ(out.at("FINGERPRINT_SERVICE_ENABLED"), "true");
  EXPECT_EQ(out.at("RELAY_GATEWAY_ENABLED"), "true");
  EXPECT_FALSE(HasErrorIssue(issues)) << DescribeIssues(issues);

  // An unknown group is ignored with a warning, never an error.
  env["extras"]["X"] = "1";
  issues.clear();
  ASSERT_TRUE(FlattenEnv(env, kBothEnabled, out, issues, error)) << error;
  EXPECT_EQ(out.count("X"), 0u);
  EXPECT_FALSE(HasErrorIssue(issues));
  EXPECT_FALSE(issues.empty());
}

TEST(ManifestLoaderTests, FlattenEnv_DisabledGroupOmittedFlagFalse) {
  json env = json::object();
  env["shared"]["KIOSK_SERVICE_LOG_RETENTION_DAYS"] = "30";
  env["fingerprint"]["FINGERPRINT_ENGINE_PORT"] = "8766";
  env["relay"]["RELAY_GATEWAY_PORT"] = "8787";
  env["relay"]["MQTT_PASSWORD"] = "secret";

  EnvMap out;
  std::vector<ValidationIssue> issues;
  std::string error;
  ASSERT_TRUE(FlattenEnv(env, {{"fingerprint", true}, {"relay", false}}, out, issues, error)) << error;

  EXPECT_EQ(out.count("RELAY_GATEWAY_PORT"), 0u);
  EXPECT_EQ(out.count("MQTT_PASSWORD"), 0u);
  EXPECT_EQ(out.at("FINGERPRINT_ENGINE_PORT"), "8766");
  EXPECT_EQ(out.at("FINGERPRINT_SERVICE_ENABLED"), "true");
  EXPECT_EQ(out.at("RELAY_GATEWAY_ENABLED"), "false");

  // Missing flag keys fall back to the catalog default (enabled).
  ASSERT_TRUE(FlattenEnv(env, {}, out, issues, error)) << error;
  EXPECT_EQ(out.at("RELAY_GATEWAY_ENABLED"), "true");
  EXPECT_EQ(out.at("RELAY_GATEWAY_PORT"), "8787");
}

TEST(ManifestLoaderTests, FlattenEnv_DuplicateKeyIsError) {
  json env = json::object();
  env["shared"]["MQTT_HOST"] = "127.0.0.1";
  env["fingerprint"]["MQTT_HOST"] = "192.0.2.1";

  EnvMap out;
  std::vector<ValidationIssue> issues;
  std::string error;
  EXPECT_FALSE(FlattenEnv(env, kBothEnabled, out, issues, error));
  EXPECT_EQ(error, "Env key 'MQTT_HOST' appears in both 'shared' and 'fingerprint'. Keep it in one group.");

  json crossComponent = json::object();
  crossComponent["fingerprint"]["MQTT_HOST"] = "a";
  crossComponent["relay"]["MQTT_HOST"] = "b";
  EXPECT_FALSE(FlattenEnv(crossComponent, kBothEnabled, out, issues, error));
  EXPECT_EQ(error, "Env key 'MQTT_HOST' appears in both 'fingerprint' and 'relay'. Keep it in one group.");
}

TEST(ManifestLoaderTests, FlattenEnv_EnableKeyInGroupIsError) {
  json env = json::object();
  env["fingerprint"]["FINGERPRINT_SERVICE_ENABLED"] = "true";

  EnvMap out;
  std::vector<ValidationIssue> issues;
  std::string error;
  EXPECT_FALSE(FlattenEnv(env, kBothEnabled, out, issues, error));
  EXPECT_EQ(error, "FINGERPRINT_SERVICE_ENABLED is set from components.fingerprint.enabled. Remove it from env.");

  json shared = json::object();
  shared["shared"]["RELAY_GATEWAY_ENABLED"] = false;
  EXPECT_FALSE(FlattenEnv(shared, kBothEnabled, out, issues, error));
  EXPECT_EQ(error, "RELAY_GATEWAY_ENABLED is set from components.relay.enabled. Remove it from env.");
}

TEST(ManifestLoaderTests, FlattenEnv_EmptyValuesDropped) {
  json env = json::object();
  env["shared"]["KIOSK_SERVICE_LOG_DIR"] = "";
  env["shared"]["KIOSK_SERVICE_LOG_RETENTION_DAYS"] = "   ";
  env["fingerprint"]["DPUDD_PATH"] = nullptr;
  env["fingerprint"]["FINGERPRINT_MIN_QUALITY"] = " 40 ";

  EnvMap out;
  std::vector<ValidationIssue> issues;
  std::string error;
  ASSERT_TRUE(FlattenEnv(env, kBothEnabled, out, issues, error)) << error;

  EXPECT_EQ(out.count("KIOSK_SERVICE_LOG_DIR"), 0u);
  EXPECT_EQ(out.count("KIOSK_SERVICE_LOG_RETENTION_DAYS"), 0u);
  EXPECT_EQ(out.count("DPUDD_PATH"), 0u);
  EXPECT_EQ(out.at("FINGERPRINT_MIN_QUALITY"), "40");
  EXPECT_EQ(out.size(), 4u);   // the value plus the three flags
}

TEST(ManifestLoaderTests, FlattenEnv_BoolAndNumberCoerced) {
  json env = json::object();
  env["fingerprint"]["FINGERPRINT_SERVICE_SIMULATION"] = true;
  env["fingerprint"]["FINGERPRINT_ENGINE_ALLOW_NO_AUTH"] = false;
  env["relay"]["RELAY_GATEWAY_PORT"] = 8787;
  env["relay"]["RELAY_CHANNEL"] = 1;
  env["fingerprint"]["FINGERPRINT_ENGINE_MATCH_THRESHOLD"] = 0.5;

  EnvMap out;
  std::vector<ValidationIssue> issues;
  std::string error;
  ASSERT_TRUE(FlattenEnv(env, kBothEnabled, out, issues, error)) << error;

  EXPECT_EQ(out.at("FINGERPRINT_SERVICE_SIMULATION"), "true");
  EXPECT_EQ(out.at("FINGERPRINT_ENGINE_ALLOW_NO_AUTH"), "false");
  EXPECT_EQ(out.at("RELAY_GATEWAY_PORT"), "8787");
  EXPECT_EQ(out.at("RELAY_CHANNEL"), "1");
  EXPECT_EQ(out.at("FINGERPRINT_ENGINE_MATCH_THRESHOLD"), "0.5");

  json objectValue = json::object();
  objectValue["shared"]["BAD"]["nested"] = 1;
  EXPECT_FALSE(FlattenEnv(objectValue, kBothEnabled, out, issues, error));
  EXPECT_EQ(error, "Env value 'BAD' must be a string.");

  json arrayValue = json::object();
  arrayValue["shared"]["LIST"] = json::array({1, 2});
  EXPECT_FALSE(FlattenEnv(arrayValue, kBothEnabled, out, issues, error));
  EXPECT_EQ(error, "Env value 'LIST' must be a string.");

  std::string text;
  EXPECT_TRUE(EnvValueToString(json(true), text));
  EXPECT_EQ(text, "true");
  EXPECT_TRUE(EnvValueToString(json(42), text));
  EXPECT_EQ(text, "42");
  EXPECT_TRUE(EnvValueToString(json(), text));
  EXPECT_EQ(text, "");
  EXPECT_TRUE(EnvValueToString(json("plain"), text));
  EXPECT_EQ(text, "plain");
  EXPECT_FALSE(EnvValueToString(json::object(), text));
  EXPECT_FALSE(EnvValueToString(json::array(), text));
}

TEST(ManifestLoaderTests, FlattenEnv_InvalidKeyIsError) {
  json env = json::object();
  env["shared"]["9BAD"] = "x";

  EnvMap out;
  std::vector<ValidationIssue> issues;
  std::string error;
  EXPECT_FALSE(FlattenEnv(env, kBothEnabled, out, issues, error));
  EXPECT_EQ(error, "Env key '9BAD' is not a valid variable name.");

  json dashed = json::object();
  dashed["relay"]["RELAY-GATEWAY-PORT"] = "8787";
  EXPECT_FALSE(FlattenEnv(dashed, kBothEnabled, out, issues, error));
  EXPECT_EQ(error, "Env key 'RELAY-GATEWAY-PORT' is not a valid variable name.");

  json notObject = json::array();
  EXPECT_FALSE(FlattenEnv(notObject, kBothEnabled, out, issues, error));
  EXPECT_FALSE(error.empty());
}

TEST(ManifestLoaderTests, ParseManifest_V3FillsAllSections) {
  json manifest = BuildDefaultManifest();
  manifest["install_path"] = "D:\\Kiosk";
  manifest["service_name"] = "GymKiosk-2";
  manifest["auto_start"] = false;
  manifest["cloudflared_token"] = "tunnel-token";
  manifest["components"]["fingerprint"]["sdk"]["architecture"] = "x86";
  manifest["components"]["fingerprint"]["sdk"]["install"] = false;
  manifest["components"]["relay"]["mosquitto"]["install_via_choco"] = false;
  manifest["components"]["relay"]["mosquitto"]["configure_listener"] = false;
  manifest["components"]["relay"]["mosquitto"]["install_dir"] = "D:\\Mosquitto";
  manifest["components"]["relay"]["mosquitto"]["bind_address"] = "192.0.2.10";
  manifest["components"]["relay"]["mosquitto"]["firewall_rule"] = false;
  manifest["firewall"]["manage_rules"] = false;
  manifest["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "engine-key-1";
  manifest["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = "gateway-token-1";
  manifest["env"]["relay"]["MQTT_PORT"] = "1884";
  manifest["env"]["relay"]["MQTT_USERNAME"] = "broker_user";
  manifest["env"]["relay"]["MQTT_PASSWORD"] = "broker_pass";
  manifest["optional_overrides"]["npm_registry"] = "https://registry.example.test";
  manifest["optional_overrides"]["npm_install_timeout_seconds"] = 700;
  manifest["optional_overrides"]["choco_install_timeout_seconds"] = 1300;
  manifest["optional_overrides"]["cloudflared_install_timeout_seconds"] = 130;
  manifest["optional_overrides"]["service_startup_delay_seconds"] = 3;
  manifest["optional_overrides"]["health_check_timeout_seconds"] = 70;
  manifest["optional_overrides"]["tray_enabled"] = false;
  manifest["optional_overrides"]["retire_legacy_fingerprint_service"] = false;

  ManifestParseResult result;
  std::string error;
  ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;
  EXPECT_FALSE(HasErrorIssue(result.issues)) << DescribeIssues(result.issues);
  EXPECT_EQ(result.detectedSchemaVersion, 3);

  const ConfigData& config = result.config;
  EXPECT_EQ(config.schemaVersion, 3);
  EXPECT_EQ(config.installPath, L"D:\\Kiosk");
  EXPECT_EQ(config.serviceName, "GymKiosk-2");
  EXPECT_FALSE(config.autoStart);
  EXPECT_EQ(config.cloudflaredToken, "tunnel-token");
  EXPECT_TRUE(config.HasCloudflared());
  EXPECT_TRUE(config.IsEnabled(ComponentId::Fingerprint));
  EXPECT_TRUE(config.IsEnabled(ComponentId::Relay));
  EXPECT_TRUE(config.IsEnabled("relay"));
  EXPECT_TRUE(config.AnyComponentEnabled());

  EXPECT_EQ(config.sdk.architecture, "x86");
  EXPECT_FALSE(config.sdk.install);

  EXPECT_FALSE(config.mosquitto.installViaChoco);
  EXPECT_FALSE(config.mosquitto.configureListener);
  EXPECT_EQ(config.mosquitto.installDir, L"D:\\Mosquitto");
  EXPECT_EQ(config.mosquitto.bindAddress, "192.0.2.10");
  EXPECT_FALSE(config.mosquitto.firewallRule);
  EXPECT_EQ(config.mosquitto.port, 1884);
  EXPECT_EQ(config.mosquitto.username, "broker_user");
  EXPECT_EQ(config.mosquitto.password, "broker_pass");

  EXPECT_FALSE(config.firewall.manageRules);

  EXPECT_EQ(config.overrides.npmRegistry, "https://registry.example.test");
  EXPECT_EQ(config.overrides.npmInstallTimeoutSeconds, 700);
  EXPECT_EQ(config.overrides.chocoInstallTimeoutSeconds, 1300);
  EXPECT_EQ(config.overrides.cloudflaredInstallTimeoutSeconds, 130);
  EXPECT_EQ(config.overrides.serviceStartupDelaySeconds, 3);
  EXPECT_EQ(config.overrides.healthCheckTimeoutSeconds, 70);
  EXPECT_FALSE(config.overrides.trayEnabled);
  EXPECT_FALSE(config.overrides.retireLegacyFingerprintService);

  EXPECT_EQ(config.env.at("FINGERPRINT_SERVICE_ENABLED"), "true");
  EXPECT_EQ(config.env.at("RELAY_GATEWAY_ENABLED"), "true");
  EXPECT_EQ(config.env.at("RELAY_GATEWAY_PORT"), "8787");
  EXPECT_EQ(config.env.at("FINGERPRINT_ENGINE_PORT"), "8766");
  EXPECT_EQ(config.env.count("KIOSK_SERVICE_LOG_DIR"), 0u) << "empty template values are dropped";

  EXPECT_EQ(result.files.size(), 38u);
  EXPECT_EQ(config.packagedFiles.size(), 38u);
  EXPECT_NE(std::find(config.packagedFiles.begin(), config.packagedFiles.end(), "package.json"), config.packagedFiles.end());
  EXPECT_NE(std::find(config.packagedFiles.begin(), config.packagedFiles.end(), "src/index.mjs"), config.packagedFiles.end());

  // Structural failures.
  json wrongVersion = BuildDefaultManifest();
  wrongVersion["schema_version"] = 2;
  EXPECT_FALSE(ParseManifest(wrongVersion, result, error));
  EXPECT_EQ(error, "schema_version must be 3.");

  EXPECT_FALSE(ParseManifest(json::array(), result, error));
  EXPECT_EQ(error, "Root must be a JSON object.");

  // Defaults when optional sections are absent.
  json minimal = json::object();
  minimal["schema_version"] = 3;
  ASSERT_TRUE(ParseManifest(minimal, result, error)) << error;
  EXPECT_EQ(result.config.installPath, L"C:\\GymKioskService");
  EXPECT_EQ(result.config.serviceName, "GymKioskService");
  EXPECT_TRUE(result.config.autoStart);
  EXPECT_TRUE(result.config.IsEnabled(ComponentId::Fingerprint));
  EXPECT_TRUE(result.config.IsEnabled(ComponentId::Relay));
  EXPECT_EQ(result.config.mosquitto.port, 1883);
  EXPECT_EQ(result.config.overrides.npmInstallTimeoutSeconds, 600);
}

TEST(ManifestLoaderTests, ParseManifest_LegacyFlatEnvIsShared_FingerprintOnly) {
  json manifest = json::object();
  manifest["install_path"] = "C:\\FingerprintService";
  manifest["service_name"] = "GymFingerprintService";
  manifest["env"]["FINGERPRINT_ENGINE_API_KEY"] = "legacy-engine-key";
  manifest["env"]["FINGERPRINT_SERVICE_PORT"] = "8765";
  manifest["env"]["FINGERPRINT_ENGINE_PORT"] = "8766";

  ManifestParseResult result;
  std::string error;
  ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;

  EXPECT_EQ(result.detectedSchemaVersion, 2);
  EXPECT_EQ(result.config.installPath, L"C:\\FingerprintService");
  EXPECT_EQ(result.config.serviceName, "GymFingerprintService");
  EXPECT_TRUE(result.config.IsEnabled(ComponentId::Fingerprint));
  EXPECT_FALSE(result.config.IsEnabled(ComponentId::Relay));
  EXPECT_EQ(result.config.env.at("FINGERPRINT_ENGINE_API_KEY"), "legacy-engine-key");
  EXPECT_EQ(result.config.env.at("FINGERPRINT_SERVICE_PORT"), "8765");
  EXPECT_EQ(result.config.env.at("FINGERPRINT_SERVICE_ENABLED"), "true");
  EXPECT_EQ(result.config.env.at("RELAY_GATEWAY_ENABLED"), "false");
  EXPECT_FALSE(HasErrorIssue(result.issues)) << DescribeIssues(result.issues);

  const ValidationIssue* legacy = FindIssue(result.issues,
      "Legacy manifest (no schema_version): env treated as 'shared', fingerprint enabled, relay disabled.");
  ASSERT_NE(legacy, nullptr) << DescribeIssues(result.issues);
  EXPECT_EQ(legacy->severity, IssueSeverity::Warning);
  EXPECT_EQ(legacy->field, "schema_version");

  EXPECT_EQ(EnvGroupValue(manifest, "shared", "FINGERPRINT_ENGINE_API_KEY"), "legacy-engine-key");
  EXPECT_EQ(EnvGroupValue(manifest, "fingerprint", "FINGERPRINT_ENGINE_API_KEY"), "");
  EXPECT_EQ(EnvGroupValue(BuildDefaultManifest(), "relay", "MQTT_PORT"), "1883");
  EXPECT_EQ(EnvGroupValue(BuildDefaultManifest(), "shared", "MQTT_PORT"), "");
}

TEST(ManifestLoaderTests, ParseManifest_LegacyEnvFlagsOverrideDefaults) {
  json manifest = json::object();
  manifest["env"]["FINGERPRINT_SERVICE_ENABLED"] = "off";
  manifest["env"]["RELAY_GATEWAY_ENABLED"] = "1";
  manifest["env"]["RELAY_GATEWAY_TOKEN"] = "relay-token";
  manifest["env"]["FINGERPRINT_ENGINE_API_KEY"] = "engine-key";

  ManifestParseResult result;
  std::string error;
  ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;

  EXPECT_FALSE(result.config.IsEnabled(ComponentId::Fingerprint));
  EXPECT_TRUE(result.config.IsEnabled(ComponentId::Relay));

  // The flags leave the group and are re-derived from the component state.
  EXPECT_EQ(result.config.env.at("FINGERPRINT_SERVICE_ENABLED"), "false");
  EXPECT_EQ(result.config.env.at("RELAY_GATEWAY_ENABLED"), "true");
  EXPECT_EQ(result.config.env.at("RELAY_GATEWAY_TOKEN"), "relay-token");
  EXPECT_EQ(result.config.env.at("FINGERPRINT_ENGINE_API_KEY"), "engine-key") << "shared keys survive a disabled component";

  EXPECT_TRUE(ParseFlag("1", false));
  EXPECT_TRUE(ParseFlag("true", false));
  EXPECT_TRUE(ParseFlag("YES", false));
  EXPECT_TRUE(ParseFlag(" on ", false));
  EXPECT_FALSE(ParseFlag("off", true));
  EXPECT_FALSE(ParseFlag("0", true));
  EXPECT_FALSE(ParseFlag("maybe", true));
  EXPECT_TRUE(ParseFlag("", true));
  EXPECT_FALSE(ParseFlag("   ", false));
}

TEST(ManifestLoaderTests, ParseManifest_LegacyAliases) {
  json manifest = json::object();
  manifest["install_path"] = "C:\\FingerprintService";
  manifest["service_name"] = "GymFingerprintService";
  manifest["cloudflared_key"] = "legacy-tunnel-token";
  manifest["sdk_architecture"] = "x86";
  manifest["env"]["FINGERPRINT_ENGINE_API_KEY"] = "k";
  manifest["optional_overrides"]["max_npm_install_timeout_seconds"] = 900;
  manifest["optional_overrides"]["max_choco_install_timeout_seconds"] = 1500;

  ManifestParseResult result;
  std::string error;
  ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;
  EXPECT_FALSE(HasErrorIssue(result.issues)) << DescribeIssues(result.issues);

  EXPECT_EQ(result.config.cloudflaredToken, "legacy-tunnel-token");
  EXPECT_EQ(result.config.sdk.architecture, "x86");
  EXPECT_EQ(result.config.overrides.npmInstallTimeoutSeconds, 900);
  EXPECT_EQ(result.config.overrides.chocoInstallTimeoutSeconds, 1500);

  int aliasWarnings = 0;
  for (const auto& issue : result.issues) {
    if (issue.severity != IssueSeverity::Warning) {
      continue;
    }
    if (issue.field == "cloudflared_key"
        || issue.field == "sdk_architecture"
        || issue.field == "optional_overrides.max_npm_install_timeout_seconds"
        || issue.field == "optional_overrides.max_choco_install_timeout_seconds") {
      ++aliasWarnings;
    }
  }
  EXPECT_EQ(aliasWarnings, 4) << DescribeIssues(result.issues);

  // A v3 manifest with only the legacy token alias still gets the token, plus a warning.
  json v3 = BuildDefaultManifest();
  v3.erase("cloudflared_token");
  v3["cloudflared_key"] = "alias-token";
  ASSERT_TRUE(ParseManifest(v3, result, error)) << error;
  EXPECT_EQ(result.config.cloudflaredToken, "alias-token");
  bool warned = false;
  for (const auto& issue : result.issues) {
    warned = warned || (issue.field == "cloudflared_key" && issue.severity == IssueSeverity::Warning);
  }
  EXPECT_TRUE(warned) << DescribeIssues(result.issues);
}

TEST(ManifestLoaderTests, BuildDefaultManifest_MatchesTemplateFile) {
#ifdef KS_TEMPLATE_PATH
  const std::filesystem::path templatePath(KS_TEMPLATE_PATH);
  std::ifstream in(templatePath, std::ios::binary);
  ASSERT_TRUE(in.is_open()) << "cannot open " << templatePath.string();

  std::string text((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
  if (text.size() >= 3
      && static_cast<unsigned char>(text[0]) == 0xEF
      && static_cast<unsigned char>(text[1]) == 0xBB
      && static_cast<unsigned char>(text[2]) == 0xBF) {
    text.erase(0, 3);
  }

  const json fromFile = json::parse(text, nullptr, false, true);
  ASSERT_FALSE(fromFile.is_discarded()) << "template is not valid JSON";

  const json built = BuildDefaultManifest();
  EXPECT_EQ(built, fromFile) << "deploy_config.template.json and BuildDefaultManifest() differ:\n"
                             << json::diff(fromFile, built).dump(2);
#else
  GTEST_SKIP() << "KS_TEMPLATE_PATH is not defined for this build.";
#endif
}

TEST(ManifestLoaderTests, BuildDefaultManifest_HasNoRealSecrets) {
  const json manifest = BuildDefaultManifest();
  ASSERT_TRUE(manifest.is_object());
  EXPECT_EQ(manifest.at("schema_version").get<int>(), 3);
  EXPECT_EQ(manifest.at("cloudflared_token").get<std::string>(), "");

  const std::regex placeholder("^<[A-Z0-9_]+>$");
  const std::regex hexSecret("^[0-9a-fA-F]{32,}$");
  const std::regex jwt("^eyJ");

  const json& env = manifest.at("env");
  ASSERT_TRUE(env.is_object());

  for (const auto& component : Components()) {
    const json& group = env.at(component.key);
    for (const auto& secretKey : component.secretEnvKeys) {
      ASSERT_TRUE(group.contains(secretKey)) << component.key << "." << secretKey;
      const std::string value = group.at(secretKey).get<std::string>();
      EXPECT_TRUE(std::regex_match(value, placeholder)) << secretKey << " = " << value;
    }
    for (const auto& requiredKey : component.requiredEnvKeys) {
      EXPECT_TRUE(group.contains(requiredKey)) << component.key << "." << requiredKey;
    }
  }

  for (auto groupIt = env.begin(); groupIt != env.end(); ++groupIt) {
    ASSERT_TRUE(groupIt->is_object()) << groupIt.key();
    for (auto it = groupIt->begin(); it != groupIt->end(); ++it) {
      ASSERT_TRUE(it->is_string()) << groupIt.key() << "." << it.key();
      const std::string value = it->get<std::string>();
      EXPECT_FALSE(std::regex_match(value, hexSecret)) << it.key() << " looks like a real secret";
      EXPECT_FALSE(std::regex_search(value, jwt)) << it.key() << " looks like a JWT";
      if (IsSecretKeyName(it.key())) {
        EXPECT_TRUE(std::regex_match(value, placeholder)) << it.key() << " = " << value;
      }
    }
  }

  // The template parses (the GUI loads it) but every placeholder is an Error, so neither the CLI nor
  // BundleBuilder can package it — the README promises "The generator refuses to package a placeholder".
  ManifestParseResult result;
  std::string error;
  ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;
  EXPECT_EQ(result.config.env.at("FINGERPRINT_ENGINE_API_KEY"), "<FINGERPRINT_ENGINE_API_KEY>");
  EXPECT_EQ(result.config.env.at("RELAY_GATEWAY_TOKEN"), "<RELAY_GATEWAY_TOKEN>");
  EXPECT_EQ(result.config.env.at("MQTT_PASSWORD"), "<MQTT_PASSWORD>");

  std::vector<std::string> placeholderFields;
  for (const auto& issue : result.issues) {
    if (issue.severity != IssueSeverity::Error) {
      continue;
    }
    EXPECT_EQ(issue.message, "Replace the placeholder with a real value.") << issue.field;
    placeholderFields.push_back(issue.field);
  }
  std::sort(placeholderFields.begin(), placeholderFields.end());
  const std::vector<std::string> expected{
    "env.fingerprint.FINGERPRINT_ENGINE_API_KEY",
    "env.relay.MQTT_PASSWORD",
    "env.relay.RELAY_GATEWAY_TOKEN",
  };
  EXPECT_EQ(placeholderFields, expected) << DescribeIssues(result.issues);

  // With real values the same manifest has no errors.
  json filledManifest = manifest;
  filledManifest["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "engine-key-1";
  filledManifest["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = "gateway-token-1";
  filledManifest["env"]["relay"]["MQTT_PASSWORD"] = "broker-pass-1";
  ManifestParseResult filled;
  ASSERT_TRUE(ParseManifest(filledManifest, filled, error)) << error;
  EXPECT_FALSE(HasErrorIssue(filled.issues)) << DescribeIssues(filled.issues);

  // A placeholder in a disabled component is not flagged.
  json relayOff = BuildDefaultManifest();
  relayOff["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "engine-key-1";
  relayOff["components"]["relay"]["enabled"] = false;
  ManifestParseResult relayOffResult;
  ASSERT_TRUE(ParseManifest(relayOff, relayOffResult, error)) << error;
  EXPECT_FALSE(HasErrorIssue(relayOffResult.issues)) << DescribeIssues(relayOffResult.issues);
}

TEST(ManifestLoaderTests, ParseManifest_PlaceholderCloudflaredTokenIsError) {
  json manifest = BuildDefaultManifest();
  manifest["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "engine-key-1";
  manifest["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = "gateway-token-1";
  manifest["env"]["relay"]["MQTT_PASSWORD"] = "broker-pass-1";
  manifest["cloudflared_token"] = "<CLOUDFLARED_TOKEN>";

  ManifestParseResult result;
  std::string error;
  ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;
  const ValidationIssue* issue = FindIssue(result.issues, "Replace the placeholder with a real value.");
  ASSERT_NE(issue, nullptr) << DescribeIssues(result.issues);
  EXPECT_EQ(issue->field, "cloudflared_token");
  EXPECT_EQ(issue->severity, IssueSeverity::Error);
}

TEST(ManifestLoaderTests, ParseManifest_DeploymentRulesFlagBadArchitectureAndPaths) {
  json manifest = BuildDefaultManifest();
  manifest["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "engine-key-1";
  manifest["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = "gateway-token-1";
  manifest["env"]["relay"]["MQTT_PASSWORD"] = "broker-pass-1";

  {
    json bad = manifest;
    bad["components"]["fingerprint"]["sdk"]["architecture"] = "arm64";
    ManifestParseResult result;
    std::string error;
    ASSERT_TRUE(ParseManifest(bad, result, error)) << error;
    const ValidationIssue* issue = FindIssue(result.issues, "SDK architecture must be auto, x64 or x86.");
    ASSERT_NE(issue, nullptr) << DescribeIssues(result.issues);
    EXPECT_EQ(issue->severity, IssueSeverity::Error);
  }
  {
    json ok = manifest;
    ok["components"]["fingerprint"]["sdk"]["architecture"] = "X64";
    ManifestParseResult result;
    std::string error;
    ASSERT_TRUE(ParseManifest(ok, result, error)) << error;
    EXPECT_FALSE(HasErrorIssue(result.issues)) << DescribeIssues(result.issues);
  }
  {
    json relative = manifest;
    relative["install_path"] = "GymKioskService";
    ManifestParseResult result;
    std::string error;
    ASSERT_TRUE(ParseManifest(relative, result, error)) << error;
    const ValidationIssue* issue = FindIssue(result.issues, "install_path must be an absolute Windows path.");
    ASSERT_NE(issue, nullptr) << DescribeIssues(result.issues);
    EXPECT_EQ(issue->severity, IssueSeverity::Error);
  }
  {
    json root = manifest;
    root["install_path"] = "D:\\";
    ManifestParseResult result;
    std::string error;
    ASSERT_TRUE(ParseManifest(root, result, error)) << error;
    EXPECT_NE(FindIssue(result.issues, "install_path must be a folder, not a drive root."), nullptr) << DescribeIssues(result.issues);
  }
}

TEST(ManifestLoaderTests, ParseManifest_RelayCredentialsMustBeCommandLineSafe) {
  json manifest = BuildDefaultManifest();
  manifest["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "engine-key-1";
  manifest["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = "gateway-token-1";
  manifest["env"]["relay"]["MQTT_PASSWORD"] = "Gym\"2026";

  ManifestParseResult result;
  std::string error;
  ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;
  const ValidationIssue* issue = FindIssue(result.issues, "MQTT_PASSWORD must not contain a double quote or a backslash.");
  ASSERT_NE(issue, nullptr) << DescribeIssues(result.issues);
  EXPECT_EQ(issue->severity, IssueSeverity::Error);

  manifest["env"]["relay"]["MQTT_PASSWORD"] = "broker-pass-1";
  manifest["env"]["relay"]["MQTT_URL"] = "mqtt://gym_relay:secret@127.0.0.1:1883";
  ManifestParseResult withUrl;
  ASSERT_TRUE(ParseManifest(manifest, withUrl, error)) << error;
  bool found = false;
  for (const auto& entry : withUrl.issues) {
    if (entry.field == "env.relay.MQTT_URL" && entry.severity == IssueSeverity::Error) {
      found = true;
    }
  }
  EXPECT_TRUE(found) << DescribeIssues(withUrl.issues);
}

TEST(ManifestLoaderTests, FlattenEnv_FlatKeyUnderV3IsError) {
  json env = json::object();
  env["shared"]["KIOSK_SERVICE_LOG_RETENTION_DAYS"] = "30";
  env["FINGERPRINT_ENGINE_API_KEY"] = "engine-key";   // v2 shape pasted under schema_version 3

  EnvMap out;
  std::vector<ValidationIssue> issues;
  std::string error;
  ASSERT_TRUE(FlattenEnv(env, kBothEnabled, out, issues, error)) << error;
  const ValidationIssue* issue = FindIssue(issues, "env.FINGERPRINT_ENGINE_API_KEY must be an object.");
  ASSERT_NE(issue, nullptr) << DescribeIssues(issues);
  EXPECT_EQ(issue->severity, IssueSeverity::Error);
}

// ---------------------------------------------------------------------------
// components.database (offline hub)
// ---------------------------------------------------------------------------

namespace {

json HubManifest() {
  json manifest = BuildDefaultManifest();
  manifest["components"]["fingerprint"]["enabled"] = false;
  manifest["components"]["relay"]["enabled"] = false;
  json& database = manifest["components"]["database"];
  database["enabled"] = true;
  database["cloud_url"] = "https://ironparadise.gyms.software";
  database["mysql"]["password"] = "app-Password_123";
  database["mysql"]["root_password"] = "root-Password_456";
  return manifest;
}

bool HasError(const std::vector<ValidationIssue>& issues, const std::string& field) {
  return std::any_of(issues.begin(), issues.end(), [&](const ValidationIssue& issue) {
    return issue.severity == IssueSeverity::Error && issue.field == field;
  });
}

bool HasAnyError(const std::vector<ValidationIssue>& issues) {
  return std::any_of(issues.begin(), issues.end(), [](const ValidationIssue& issue) { return issue.severity == IssueSeverity::Error; });
}

} // namespace

TEST(ManifestLoaderTests, Database_OffByDefaultAndItsPlaceholdersDoNotBlockOtherInstalls) {
  json manifest = BuildDefaultManifest();
  manifest["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "engine-key";
  manifest["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = "gateway-token";
  manifest["env"]["relay"]["MQTT_PASSWORD"] = "broker-pass";

  ManifestParseResult result;
  std::string error;
  ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;

  EXPECT_FALSE(result.config.IsEnabled(ComponentId::Database));
  EXPECT_FALSE(HasAnyError(result.issues)) << DescribeIssues(result.issues);
  EXPECT_EQ(result.config.env.at("DATABASE_SYNC_ENABLED"), "false");
  EXPECT_EQ(result.config.env.count("DATABASE_SYNC_PULL_SECONDS"), 0u) << "a disabled group is not written";
}

TEST(ManifestLoaderTests, Database_EnabledReadsEverySetting) {
  json manifest = HubManifest();
  manifest["components"]["database"]["app_dir"] = "D:\\Gym\\app";
  manifest["components"]["database"]["label"] = "Front desk PC";
  manifest["components"]["database"]["http_port"] = 8081;
  manifest["components"]["database"]["php_workers"] = 6;
  manifest["components"]["database"]["mysql"]["port"] = 3307;

  ManifestParseResult result;
  std::string error;
  ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;
  EXPECT_FALSE(HasAnyError(result.issues)) << DescribeIssues(result.issues);

  const HubOptions& hub = result.config.hub;
  EXPECT_TRUE(result.config.IsEnabled(ComponentId::Database));
  EXPECT_EQ(hub.appDir, L"D:\\Gym\\app");
  EXPECT_EQ(hub.cloudUrl, "https://ironparadise.gyms.software");
  EXPECT_EQ(hub.label, "Front desk PC");
  EXPECT_EQ(hub.httpPort, 8081);
  EXPECT_EQ(hub.phpWorkers, 6);
  EXPECT_EQ(hub.phpFastcgiPort, 9101);
  EXPECT_EQ(hub.mysql.port, 3307);
  EXPECT_EQ(hub.mysql.database, "gym_hub");
  EXPECT_EQ(result.config.env.at("DATABASE_SYNC_ENABLED"), "true");
  EXPECT_EQ(result.config.env.at("DATABASE_SYNC_PULL_SECONDS"), "20") << "the PC's copy stays close to the server's";
  EXPECT_EQ(result.config.env.at("DATABASE_SYNC_STATUS_PORT"), "8788");
}

TEST(ManifestLoaderTests, Database_PlaceholderPasswordsAndUnsafeValuesAreErrors) {
  {
    json manifest = BuildDefaultManifest();
    manifest["components"]["fingerprint"]["enabled"] = false;
    manifest["components"]["relay"]["enabled"] = false;
    manifest["components"]["database"]["enabled"] = true;
    ManifestParseResult result;
    std::string error;
    ASSERT_TRUE(ParseManifest(manifest, result, error)) << error;
    EXPECT_TRUE(HasError(result.issues, "components.database.mysql.password"));
    EXPECT_TRUE(HasError(result.issues, "components.database.mysql.root_password"));
  }

  const auto errorsFor = [](const std::function<void(json&)>& change) {
    json manifest = HubManifest();
    change(manifest["components"]["database"]);
    ManifestParseResult result;
    std::string error;
    EXPECT_TRUE(ParseManifest(manifest, result, error)) << error;
    return result.issues;
  };

  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["mysql"]["password"] = "short"; }), "components.database.mysql.password"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["mysql"]["password"] = "has'quote-in-it"; }), "components.database.mysql.password"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["mysql"]["root_password"] = "app-Password_123"; }), "components.database.mysql.root_password"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["mysql"]["username"] = "root"; }), "components.database.mysql.username"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["mysql"]["database"] = "gym-hub"; }), "components.database.mysql.database"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["app_dir"] = "C:\\"; }), "components.database.app_dir"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["app_dir"] = "C:\\Gym & Co\\app"; }), "components.database.app_dir"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["app_dir"] = "C:\\GymKioskService\\app"; }), "components.database.app_dir"))
      << "inside install_path, which a reinstall replaces";
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["cloud_url"] = "ironparadise.gyms.software"; }), "components.database.cloud_url"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["lan_url"] = "https://192.168.1.50"; }), "components.database.lan_url"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["http_port"] = 8788; }), "components.database.http_port"))
      << "the same port as the sync status page";
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["php_fastcgi_port"] = 8078; db["http_port"] = 8080; }), "components.database.php_fastcgi_port"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["php_workers"] = 0; }), "components.database.php_workers"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["activation_code"] = "tiger lamp cloud"; db["cloud_url"] = ""; }), "components.database.activation_code"));
  EXPECT_TRUE(HasError(errorsFor([](json& db) { db["app_archive_sha256"] = "not-a-hash"; }), "components.database.app_archive_sha256"));

  EXPECT_FALSE(HasAnyError(errorsFor([](json& db) { db["activation_code"] = "tiger lamp cloud"; })));
  EXPECT_FALSE(HasAnyError(errorsFor([](json& db) { db["lan_url"] = "http://192.168.1.50:8080"; })));
}

TEST(ManifestLoaderTests, Database_TheEnableFlagBelongsToTheComponentNotTheEnv) {
  json manifest = HubManifest();
  manifest["env"]["database"]["DATABASE_SYNC_ENABLED"] = "true";

  ManifestParseResult result;
  std::string error;
  EXPECT_FALSE(ParseManifest(manifest, result, error));
  EXPECT_NE(error.find("components.database.enabled"), std::string::npos) << error;
}

} // namespace ks::installer
