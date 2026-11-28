#include "SchemaValidator.h"

#include "ComponentCatalog.h"
#include "CryptoUtils.h"
#include "ManifestLoader.h"
#include "ValidationIssue.h"

#include <gtest/gtest.h>
#include <nlohmann/json.hpp>

#include <chrono>
#include <filesystem>
#include <fstream>
#include <string>
#include <string_view>
#include <vector>

namespace ks::configurator {

namespace {

using nlohmann::json;
using ks::installer::IssueSeverity;
using IssueList = std::vector<ks::installer::ValidationIssue>;

constexpr const char* kApiKey = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef";
constexpr const char* kRelayToken = "relay-token-0123456789abcdefXYZ";
constexpr const char* kMqttPassword = "broker-password-123456";

constexpr const char* kPlaceholderMessage = "Replace the placeholder with a real value.";
constexpr const char* kPortMessage = "Port must be a whole number between 1 and 65535.";
constexpr const char* kHostMessage = "Use 127.0.0.1, 0.0.0.0 or an IPv4 address.";
constexpr const char* kTokenShapeMessage = "Not a Cloudflare connector token (expected base64 JSON with a, t and s).";
constexpr const char* kSecondsMessage = "Expected a whole number of seconds (at least 1).";

// The shipped template with its three placeholders replaced by plausible values.
json Filled() {
  json manifest = ks::installer::BuildDefaultManifest();
  manifest["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = kApiKey;
  manifest["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = kRelayToken;
  manifest["env"]["relay"]["MQTT_PASSWORD"] = kMqttPassword;
  return manifest;
}

std::string Describe(const IssueList& issues) {
  std::string out;
  for (const auto& issue : issues) {
    const char* severity = issue.severity == IssueSeverity::Error ? "E" : (issue.severity == IssueSeverity::Warning ? "W" : "I");
    out += std::string("[") + severity + "] " + issue.field + ": " + issue.message + "\n";
  }
  return out.empty() ? std::string("(no issues)") : out;
}

bool Has(const IssueList& issues, IssueSeverity severity, std::string_view message, std::string_view fieldContains = {}) {
  for (const auto& issue : issues) {
    if (issue.severity != severity || issue.message != message) {
      continue;
    }
    if (!fieldContains.empty() && issue.field.find(fieldContains) == std::string::npos) {
      continue;
    }
    return true;
  }
  return false;
}

bool HasAnyOnField(const IssueList& issues, IssueSeverity severity, std::string_view fieldContains) {
  for (const auto& issue : issues) {
    if (issue.severity == severity && issue.field.find(fieldContains) != std::string::npos) {
      return true;
    }
  }
  return false;
}

bool HasSeverity(const IssueList& issues, IssueSeverity severity) {
  for (const auto& issue : issues) {
    if (issue.severity == severity) {
      return true;
    }
  }
  return false;
}

bool HasMessagePrefix(const IssueList& issues, IssueSeverity severity, std::string_view prefix, std::string_view alsoContains) {
  for (const auto& issue : issues) {
    if (issue.severity == severity
        && issue.message.compare(0, prefix.size(), prefix) == 0
        && issue.message.find(alsoContains) != std::string::npos) {
      return true;
    }
  }
  return false;
}

std::string Base64(std::string_view text) {
  ks::installer::crypto::ByteVector bytes(text.begin(), text.end());
  std::string encoded;
  std::string error;
  if (!ks::installer::crypto::Base64Encode(bytes, encoded, error)) {
    ADD_FAILURE() << "Base64Encode failed: " << error;
  }
  return encoded;
}

} // namespace

TEST(SchemaValidatorTests, DefaultTemplateWithSecretsFilledIsValid) {
  const IssueList issues = SchemaValidator::Validate(Filled());

  EXPECT_FALSE(SchemaValidator::HasErrors(issues)) << Describe(issues);
  EXPECT_FALSE(HasSeverity(issues, IssueSeverity::Error)) << Describe(issues);
  EXPECT_FALSE(HasSeverity(issues, IssueSeverity::Warning)) << Describe(issues);
}

TEST(SchemaValidatorTests, PlaceholdersAreErrors) {
  json manifest = ks::installer::BuildDefaultManifest();
  manifest["cloudflared_token"] = "<CLOUDFLARED_TOKEN>";

  const IssueList issues = SchemaValidator::Validate(manifest);

  EXPECT_TRUE(SchemaValidator::HasErrors(issues));
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kPlaceholderMessage, "FINGERPRINT_ENGINE_API_KEY")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kPlaceholderMessage, "RELAY_GATEWAY_TOKEN")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kPlaceholderMessage, "MQTT_PASSWORD")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kPlaceholderMessage, "cloudflared_token")) << Describe(issues);

  // A placeholder in a disabled component is not an error.
  json relayOff = ks::installer::BuildDefaultManifest();
  relayOff["components"]["relay"]["enabled"] = false;
  relayOff["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = kApiKey;
  const IssueList relayOffIssues = SchemaValidator::Validate(relayOff);
  EXPECT_FALSE(Has(relayOffIssues, IssueSeverity::Error, kPlaceholderMessage, "RELAY_GATEWAY_TOKEN")) << Describe(relayOffIssues);
}

TEST(SchemaValidatorTests, NoComponentEnabledIsError) {
  json manifest = Filled();
  manifest["components"]["fingerprint"]["enabled"] = false;
  manifest["components"]["relay"]["enabled"] = false;

  const IssueList issues = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, "Enable at least one component.")) << Describe(issues);

  json notBool = Filled();
  notBool["components"]["fingerprint"]["enabled"] = "yes";
  const IssueList notBoolIssues = SchemaValidator::Validate(notBool);
  EXPECT_TRUE(Has(notBoolIssues, IssueSeverity::Error, "components.fingerprint.enabled must be true or false.")) << Describe(notBoolIssues);
}

TEST(SchemaValidatorTests, DuplicatePortsAcrossComponents) {
  json manifest = Filled();
  manifest["env"]["relay"]["RELAY_GATEWAY_PORT"] = "8765";   // same as FINGERPRINT_SERVICE_PORT

  const IssueList issues = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(HasMessagePrefix(issues, IssueSeverity::Error, "Ports must be different:", "8765")) << Describe(issues);
  EXPECT_TRUE(HasMessagePrefix(issues, IssueSeverity::Error, "Ports must be different:", "RELAY_GATEWAY_PORT")) << Describe(issues);
  EXPECT_TRUE(HasMessagePrefix(issues, IssueSeverity::Error, "Ports must be different:", "FINGERPRINT_SERVICE_PORT")) << Describe(issues);

  // Ports of a disabled component do not count.
  json relayOff = Filled();
  relayOff["components"]["relay"]["enabled"] = false;
  relayOff["env"]["relay"]["RELAY_GATEWAY_PORT"] = "8765";
  const IssueList relayOffIssues = SchemaValidator::Validate(relayOff);
  EXPECT_FALSE(HasMessagePrefix(relayOffIssues, IssueSeverity::Error, "Ports must be different:", "")) << Describe(relayOffIssues);

  // Same component, two ports.
  json sameComponent = Filled();
  sameComponent["env"]["fingerprint"]["FINGERPRINT_ENGINE_PORT"] = "8765";
  const IssueList sameIssues = SchemaValidator::Validate(sameComponent);
  EXPECT_TRUE(HasMessagePrefix(sameIssues, IssueSeverity::Error, "Ports must be different:", "8765")) << Describe(sameIssues);
}

TEST(SchemaValidatorTests, PortOutOfRange) {
  for (const char* bad : {"70000", "0", "abc", "-1", "80.5"}) {
    json manifest = Filled();
    manifest["env"]["fingerprint"]["FINGERPRINT_ENGINE_PORT"] = bad;
    const IssueList issues = SchemaValidator::Validate(manifest);
    EXPECT_TRUE(Has(issues, IssueSeverity::Error, kPortMessage, "FINGERPRINT_ENGINE_PORT")) << "value " << bad << "\n" << Describe(issues);
  }

  json ok = Filled();
  ok["env"]["relay"]["MQTT_PORT"] = "65535";
  const IssueList okIssues = SchemaValidator::Validate(ok);
  EXPECT_FALSE(Has(okIssues, IssueSeverity::Error, kPortMessage, "MQTT_PORT")) << Describe(okIssues);
}

TEST(SchemaValidatorTests, HostMustBeIpv4OrAny) {
  json manifest = Filled();
  manifest["env"]["relay"]["RELAY_GATEWAY_HOST"] = "relay.local";
  manifest["components"]["relay"]["mosquitto"]["bind_address"] = "::";

  const IssueList issues = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kHostMessage, "RELAY_GATEWAY_HOST")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kHostMessage, "bind_address")) << Describe(issues);

  // MQTT_HOST is skipped when MQTT_URL is set.
  json withUrl = Filled();
  withUrl["env"]["relay"]["MQTT_HOST"] = "broker.example.test";
  withUrl["env"]["relay"]["MQTT_URL"] = "mqtts://broker.example.test:8883";
  const IssueList urlIssues = SchemaValidator::Validate(withUrl);
  EXPECT_FALSE(Has(urlIssues, IssueSeverity::Error, kHostMessage, "MQTT_HOST")) << Describe(urlIssues);

  json withoutUrl = Filled();
  withoutUrl["env"]["relay"]["MQTT_HOST"] = "broker.example.test";
  const IssueList noUrlIssues = SchemaValidator::Validate(withoutUrl);
  EXPECT_TRUE(Has(noUrlIssues, IssueSeverity::Error, kHostMessage, "MQTT_HOST")) << Describe(noUrlIssues);

  json badUrl = Filled();
  badUrl["env"]["relay"]["MQTT_URL"] = "http://broker.example.test";
  const IssueList badUrlIssues = SchemaValidator::Validate(badUrl);
  EXPECT_TRUE(Has(badUrlIssues, IssueSeverity::Error, "Broker URL must start with mqtt://, mqtts://, ws:// or wss://.", "MQTT_URL")) << Describe(badUrlIssues);

  json anyHost = Filled();
  anyHost["env"]["fingerprint"]["FINGERPRINT_SERVICE_HOST"] = "0.0.0.0";
  const IssueList anyIssues = SchemaValidator::Validate(anyHost);
  EXPECT_FALSE(Has(anyIssues, IssueSeverity::Error, kHostMessage, "FINGERPRINT_SERVICE_HOST")) << Describe(anyIssues);
}

TEST(SchemaValidatorTests, ApiKeyOptionalWithAllowNoAuth) {
  json allowed = Filled();
  allowed["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "";
  allowed["env"]["fingerprint"]["FINGERPRINT_ENGINE_ALLOW_NO_AUTH"] = "true";

  const IssueList allowedIssues = SchemaValidator::Validate(allowed);
  EXPECT_FALSE(HasAnyOnField(allowedIssues, IssueSeverity::Error, "FINGERPRINT_ENGINE_API_KEY")) << Describe(allowedIssues);
  EXPECT_TRUE(Has(allowedIssues, IssueSeverity::Warning, "The engine accepts requests without an API key. Development only.")) << Describe(allowedIssues);

  json required = Filled();
  required["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "";
  const IssueList requiredIssues = SchemaValidator::Validate(required);
  EXPECT_TRUE(Has(requiredIssues, IssueSeverity::Error,
                  "The engine API key is required unless FINGERPRINT_ENGINE_ALLOW_NO_AUTH is true.",
                  "FINGERPRINT_ENGINE_API_KEY")) << Describe(requiredIssues);

  json shortKey = Filled();
  shortKey["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "short-key";
  const IssueList shortIssues = SchemaValidator::Validate(shortKey);
  EXPECT_TRUE(Has(shortIssues, IssueSeverity::Warning, "API key is shorter than 32 characters.", "FINGERPRINT_ENGINE_API_KEY")) << Describe(shortIssues);
  EXPECT_FALSE(HasAnyOnField(shortIssues, IssueSeverity::Error, "FINGERPRINT_ENGINE_API_KEY")) << Describe(shortIssues);

  json simulated = Filled();
  simulated["env"]["fingerprint"]["FINGERPRINT_SERVICE_SIMULATION"] = "true";
  const IssueList simulatedIssues = SchemaValidator::Validate(simulated);
  EXPECT_TRUE(Has(simulatedIssues, IssueSeverity::Warning, "The scanner is simulated. Development only.")) << Describe(simulatedIssues);

  // Fingerprint disabled: no key demanded at all.
  json fingerprintOff = Filled();
  fingerprintOff["components"]["fingerprint"]["enabled"] = false;
  fingerprintOff["env"]["fingerprint"]["FINGERPRINT_ENGINE_API_KEY"] = "";
  const IssueList offIssues = SchemaValidator::Validate(fingerprintOff);
  EXPECT_FALSE(HasAnyOnField(offIssues, IssueSeverity::Error, "FINGERPRINT_ENGINE_API_KEY")) << Describe(offIssues);
}

TEST(SchemaValidatorTests, RelayTokenRequired) {
  json manifest = Filled();
  manifest["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = "";

  const IssueList issues = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, "The relay gateway token is required.", "RELAY_GATEWAY_TOKEN")) << Describe(issues);

  json shortToken = Filled();
  shortToken["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = "short";
  const IssueList shortIssues = SchemaValidator::Validate(shortToken);
  EXPECT_TRUE(Has(shortIssues, IssueSeverity::Warning, "Token is shorter than 16 characters.", "RELAY_GATEWAY_TOKEN")) << Describe(shortIssues);
  EXPECT_FALSE(HasAnyOnField(shortIssues, IssueSeverity::Error, "RELAY_GATEWAY_TOKEN")) << Describe(shortIssues);

  json relayOff = Filled();
  relayOff["components"]["relay"]["enabled"] = false;
  relayOff["env"]["relay"]["RELAY_GATEWAY_TOKEN"] = "";
  const IssueList offIssues = SchemaValidator::Validate(relayOff);
  EXPECT_FALSE(HasAnyOnField(offIssues, IssueSeverity::Error, "RELAY_GATEWAY_TOKEN")) << Describe(offIssues);
}

TEST(SchemaValidatorTests, MqttPasswordRequiredWhenBrokerManaged) {
  const char* passwordMessage = "A broker password is required when the installer sets up Mosquitto.";
  const char* usernameMessage = "A broker username is required when the installer sets up Mosquitto.";

  json manifest = Filled();
  manifest["env"]["relay"]["MQTT_PASSWORD"] = "";
  manifest["env"]["relay"]["MQTT_USERNAME"] = "";
  const IssueList issues = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, passwordMessage, "MQTT_PASSWORD")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, usernameMessage, "MQTT_USERNAME")) << Describe(issues);

  // configure_listener alone still manages the broker.
  json listenerOnly = Filled();
  listenerOnly["components"]["relay"]["mosquitto"]["install_via_choco"] = false;
  listenerOnly["env"]["relay"]["MQTT_PASSWORD"] = "";
  const IssueList listenerIssues = SchemaValidator::Validate(listenerOnly);
  EXPECT_TRUE(Has(listenerIssues, IssueSeverity::Error, passwordMessage, "MQTT_PASSWORD")) << Describe(listenerIssues);

  // External broker: nothing to manage, so no requirement.
  json external = Filled();
  external["components"]["relay"]["mosquitto"]["install_via_choco"] = false;
  external["components"]["relay"]["mosquitto"]["configure_listener"] = false;
  external["env"]["relay"]["MQTT_PASSWORD"] = "";
  external["env"]["relay"]["MQTT_USERNAME"] = "";
  const IssueList externalIssues = SchemaValidator::Validate(external);
  EXPECT_FALSE(Has(externalIssues, IssueSeverity::Error, passwordMessage)) << Describe(externalIssues);
  EXPECT_FALSE(Has(externalIssues, IssueSeverity::Error, usernameMessage)) << Describe(externalIssues);

  // Listener configured here but MQTT_HOST points elsewhere.
  json elsewhere = Filled();
  elsewhere["env"]["relay"]["MQTT_HOST"] = "192.0.2.50";
  const IssueList elsewhereIssues = SchemaValidator::Validate(elsewhere);
  EXPECT_TRUE(Has(elsewhereIssues, IssueSeverity::Warning, "Mosquitto is configured on this PC but MQTT_HOST points elsewhere.", "MQTT_HOST")) << Describe(elsewhereIssues);
}

TEST(SchemaValidatorTests, TopicPrefixWithoutSlashIsWarning) {
  json manifest = Filled();
  manifest["env"]["relay"]["RELAY_TOPIC_PREFIX"] = "dingtian/relay100";

  const IssueList issues = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(Has(issues, IssueSeverity::Warning, "Topic prefix usually starts with '/' (the gateway normalises it).", "RELAY_TOPIC_PREFIX")) << Describe(issues);
  EXPECT_FALSE(HasAnyOnField(issues, IssueSeverity::Error, "RELAY_TOPIC_PREFIX")) << Describe(issues);
  EXPECT_FALSE(SchemaValidator::HasErrors(issues)) << Describe(issues);
}

TEST(SchemaValidatorTests, ChannelRange) {
  for (const char* bad : {"0", "33", "abc", "-1"}) {
    json manifest = Filled();
    manifest["env"]["relay"]["RELAY_CHANNEL"] = bad;
    const IssueList issues = SchemaValidator::Validate(manifest);
    EXPECT_TRUE(Has(issues, IssueSeverity::Error, "Channel must be between 1 and 32.", "RELAY_CHANNEL")) << "value " << bad << "\n" << Describe(issues);
  }

  json ok = Filled();
  ok["env"]["relay"]["RELAY_CHANNEL"] = "32";
  const IssueList okIssues = SchemaValidator::Validate(ok);
  EXPECT_FALSE(HasAnyOnField(okIssues, IssueSeverity::Error, "RELAY_CHANNEL")) << Describe(okIssues);
}

TEST(SchemaValidatorTests, ResetChannelsList) {
  const char* message = "Use a comma-separated list of channels between 1 and 32.";
  for (const char* bad : {"1,x", "1,33", "0", "1,,2", "abc"}) {
    json manifest = Filled();
    manifest["env"]["relay"]["RELAY_RESET_CHANNELS"] = bad;
    const IssueList issues = SchemaValidator::Validate(manifest);
    EXPECT_TRUE(Has(issues, IssueSeverity::Error, message, "RELAY_RESET_CHANNELS")) << "value " << bad << "\n" << Describe(issues);
  }

  for (const char* good : {"1", "1,2,3", "1, 2, 32"}) {
    json manifest = Filled();
    manifest["env"]["relay"]["RELAY_RESET_CHANNELS"] = good;
    const IssueList issues = SchemaValidator::Validate(manifest);
    EXPECT_FALSE(HasAnyOnField(issues, IssueSeverity::Error, "RELAY_RESET_CHANNELS")) << "value " << good << "\n" << Describe(issues);
  }
}

TEST(SchemaValidatorTests, ThresholdMarginRange) {
  const char* message = "Must be a number between 0 and 1.";

  json threshold = Filled();
  threshold["env"]["fingerprint"]["FINGERPRINT_ENGINE_MATCH_THRESHOLD"] = "1.5";
  const IssueList thresholdIssues = SchemaValidator::Validate(threshold);
  EXPECT_TRUE(Has(thresholdIssues, IssueSeverity::Error, message, "FINGERPRINT_ENGINE_MATCH_THRESHOLD")) << Describe(thresholdIssues);

  json margin = Filled();
  margin["env"]["fingerprint"]["FINGERPRINT_ENGINE_MATCH_MARGIN"] = "-0.1";
  const IssueList marginIssues = SchemaValidator::Validate(margin);
  EXPECT_TRUE(Has(marginIssues, IssueSeverity::Error, message, "FINGERPRINT_ENGINE_MATCH_MARGIN")) << Describe(marginIssues);

  json text = Filled();
  text["env"]["fingerprint"]["FINGERPRINT_ENGINE_MATCH_THRESHOLD"] = "high";
  const IssueList textIssues = SchemaValidator::Validate(text);
  EXPECT_TRUE(Has(textIssues, IssueSeverity::Error, message, "FINGERPRINT_ENGINE_MATCH_THRESHOLD")) << Describe(textIssues);

  json ok = Filled();
  ok["env"]["fingerprint"]["FINGERPRINT_ENGINE_MATCH_THRESHOLD"] = "1";
  ok["env"]["fingerprint"]["FINGERPRINT_ENGINE_MATCH_MARGIN"] = "0";
  const IssueList okIssues = SchemaValidator::Validate(ok);
  EXPECT_FALSE(Has(okIssues, IssueSeverity::Error, message)) << Describe(okIssues);
}

TEST(SchemaValidatorTests, MinQualityRange) {
  const char* message = "Must be a whole number between 0 and 100.";
  for (const char* bad : {"101", "-1", "40.5", "abc"}) {
    json manifest = Filled();
    manifest["env"]["fingerprint"]["FINGERPRINT_MIN_QUALITY"] = bad;
    const IssueList issues = SchemaValidator::Validate(manifest);
    EXPECT_TRUE(Has(issues, IssueSeverity::Error, message, "FINGERPRINT_MIN_QUALITY")) << "value " << bad << "\n" << Describe(issues);
  }

  json ok = Filled();
  ok["env"]["fingerprint"]["FINGERPRINT_MIN_QUALITY"] = "100";
  const IssueList okIssues = SchemaValidator::Validate(ok);
  EXPECT_FALSE(HasAnyOnField(okIssues, IssueSeverity::Error, "FINGERPRINT_MIN_QUALITY")) << Describe(okIssues);
}

TEST(SchemaValidatorTests, CloudflaredTokenEmptyIsInfo) {
  const IssueList issues = SchemaValidator::Validate(Filled());
  EXPECT_TRUE(Has(issues, IssueSeverity::Info, "No Cloudflare tunnel will be installed.", "cloudflared_token")) << Describe(issues);
  EXPECT_FALSE(HasAnyOnField(issues, IssueSeverity::Error, "cloudflared_token")) << Describe(issues);
}

TEST(SchemaValidatorTests, CloudflaredTokenBadBase64IsError) {
  json manifest = Filled();
  manifest["cloudflared_token"] = "this is not base64 !!";

  const IssueList issues = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kTokenShapeMessage, "cloudflared_token")) << Describe(issues);
  EXPECT_FALSE(Has(issues, IssueSeverity::Info, "No Cloudflare tunnel will be installed.")) << Describe(issues);

  json notJson = Filled();
  notJson["cloudflared_token"] = Base64("plain text, not json");
  const IssueList notJsonIssues = SchemaValidator::Validate(notJson);
  EXPECT_TRUE(Has(notJsonIssues, IssueSeverity::Error, kTokenShapeMessage, "cloudflared_token")) << Describe(notJsonIssues);
}

TEST(SchemaValidatorTests, CloudflaredTokenMissingClaimIsError) {
  json missingSecret = Filled();
  missingSecret["cloudflared_token"] = Base64(R"({"a":"account-id","t":"tunnel-id"})");
  const IssueList missingIssues = SchemaValidator::Validate(missingSecret);
  EXPECT_TRUE(Has(missingIssues, IssueSeverity::Error, kTokenShapeMessage, "cloudflared_token")) << Describe(missingIssues);

  json wrongType = Filled();
  wrongType["cloudflared_token"] = Base64(R"({"a":"account-id","t":"tunnel-id","s":42})");
  const IssueList wrongTypeIssues = SchemaValidator::Validate(wrongType);
  EXPECT_TRUE(Has(wrongTypeIssues, IssueSeverity::Error, kTokenShapeMessage, "cloudflared_token")) << Describe(wrongTypeIssues);

  json complete = Filled();
  complete["cloudflared_token"] = Base64(R"({"a":"account-id","t":"tunnel-id","s":"tunnel-secret"})");
  const IssueList completeIssues = SchemaValidator::Validate(complete);
  EXPECT_FALSE(HasAnyOnField(completeIssues, IssueSeverity::Error, "cloudflared_token")) << Describe(completeIssues);
  EXPECT_FALSE(Has(completeIssues, IssueSeverity::Info, "No Cloudflare tunnel will be installed.")) << Describe(completeIssues);
}

TEST(SchemaValidatorTests, LegacyManifestWarning) {
  json legacy = Filled();
  legacy.erase("schema_version");

  const IssueList issues = SchemaValidator::Validate(legacy);
  EXPECT_TRUE(Has(issues, IssueSeverity::Warning, "schema_version missing; treated as a legacy fingerprint-only manifest.", "schema_version")) << Describe(issues);

  json wrongVersion = Filled();
  wrongVersion["schema_version"] = 2;
  const IssueList wrongIssues = SchemaValidator::Validate(wrongVersion);
  EXPECT_TRUE(Has(wrongIssues, IssueSeverity::Error, "schema_version must be 3.", "schema_version")) << Describe(wrongIssues);

  const IssueList rootIssues = SchemaValidator::Validate(json::array());
  EXPECT_TRUE(Has(rootIssues, IssueSeverity::Error, "Root must be a JSON object.")) << Describe(rootIssues);
}

TEST(SchemaValidatorTests, EnableKeyInEnvIsError) {
  json manifest = Filled();
  manifest["env"]["shared"]["FINGERPRINT_SERVICE_ENABLED"] = "true";
  manifest["env"]["relay"]["RELAY_GATEWAY_ENABLED"] = "false";

  const IssueList issues = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, "FINGERPRINT_SERVICE_ENABLED is set by the component checkbox. Remove it from env.", "FINGERPRINT_SERVICE_ENABLED")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, "RELAY_GATEWAY_ENABLED is set by the component checkbox. Remove it from env.", "RELAY_GATEWAY_ENABLED")) << Describe(issues);

  json duplicate = Filled();
  duplicate["env"]["shared"]["MQTT_HOST"] = "127.0.0.1";
  const IssueList duplicateIssues = SchemaValidator::Validate(duplicate);
  // V10 names both groups; the validator walks env in nlohmann key order (alphabetical), so either
  // ordering of the two group names is acceptable.
  EXPECT_TRUE(Has(duplicateIssues, IssueSeverity::Error, "'MQTT_HOST' is defined in both 'shared' and 'relay'.")
              || Has(duplicateIssues, IssueSeverity::Error, "'MQTT_HOST' is defined in both 'relay' and 'shared'."))
      << Describe(duplicateIssues);

  json badKey = Filled();
  badKey["env"]["shared"]["9BAD"] = "x";
  const IssueList badKeyIssues = SchemaValidator::Validate(badKey);
  EXPECT_TRUE(Has(badKeyIssues, IssueSeverity::Error, "'9BAD' is not a valid variable name.")) << Describe(badKeyIssues);
}

TEST(SchemaValidatorTests, OverridesMustBePositive) {
  json manifest = Filled();
  manifest["optional_overrides"]["npm_install_timeout_seconds"] = 0;
  manifest["optional_overrides"]["health_check_timeout_seconds"] = -5;
  manifest["optional_overrides"]["service_startup_delay_seconds"] = "2";
  manifest["optional_overrides"]["npm_registry"] = "ftp://registry.example.test";
  manifest["optional_overrides"]["tray_enabled"] = "yes";

  const IssueList issues = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kSecondsMessage, "npm_install_timeout_seconds")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kSecondsMessage, "health_check_timeout_seconds")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, kSecondsMessage, "service_startup_delay_seconds")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, "Registry must be an http(s) URL.", "npm_registry")) << Describe(issues);
  EXPECT_TRUE(Has(issues, IssueSeverity::Error, "Expected true or false.", "tray_enabled")) << Describe(issues);

  json ok = Filled();
  ok["optional_overrides"]["npm_install_timeout_seconds"] = 1;
  ok["optional_overrides"]["npm_registry"] = "https://registry.npmjs.org";
  const IssueList okIssues = SchemaValidator::Validate(ok);
  EXPECT_FALSE(HasAnyOnField(okIssues, IssueSeverity::Error, "optional_overrides")) << Describe(okIssues);
}

TEST(SchemaValidatorTests, AddonMissingIsWarning) {
  const char* message = "dpudd-addon.node is not built; run 'npm run build:addon' in kiosk-service before packaging.";

  const auto stamp = std::chrono::steady_clock::now().time_since_epoch().count();
  const std::filesystem::path repoRoot = std::filesystem::temp_directory_path() / ("ks-validator-repo-" + std::to_string(stamp));
  std::error_code ec;
  std::filesystem::create_directories(repoRoot, ec);
  ASSERT_FALSE(ec) << ec.message();

  const IssueList issues = SchemaValidator::Validate(Filled(), repoRoot);
  EXPECT_TRUE(Has(issues, IssueSeverity::Warning, message, "build/Release/dpudd-addon.node")) << Describe(issues);
  EXPECT_FALSE(SchemaValidator::HasErrors(issues)) << Describe(issues);

  // Fingerprint disabled: the addon is not needed.
  json relayOnly = Filled();
  relayOnly["components"]["fingerprint"]["enabled"] = false;
  const IssueList relayOnlyIssues = SchemaValidator::Validate(relayOnly, repoRoot);
  EXPECT_FALSE(Has(relayOnlyIssues, IssueSeverity::Warning, message)) << Describe(relayOnlyIssues);

  // No repo root: the check is skipped.
  const IssueList noRootIssues = SchemaValidator::Validate(Filled());
  EXPECT_FALSE(Has(noRootIssues, IssueSeverity::Warning, message)) << Describe(noRootIssues);

  // Present file: no warning.
  std::filesystem::create_directories(repoRoot / "kiosk-service" / "build" / "Release", ec);
  {
    std::ofstream addon(repoRoot / "kiosk-service" / "build" / "Release" / "dpudd-addon.node", std::ios::binary);
    addon << "stub";
  }
  const IssueList presentIssues = SchemaValidator::Validate(Filled(), repoRoot);
  EXPECT_FALSE(Has(presentIssues, IssueSeverity::Warning, message)) << Describe(presentIssues);

  std::filesystem::remove_all(repoRoot, ec);
}

TEST(SchemaValidatorTests, OfflineDatabaseUsesTheLoaderRules) {
  json manifest = Filled();
  manifest["components"]["database"]["enabled"] = true;
  manifest["components"]["database"]["cloud_url"] = "https://ironparadise.gyms.software";

  const IssueList placeholders = SchemaValidator::Validate(manifest);
  EXPECT_TRUE(HasAnyOnField(placeholders, IssueSeverity::Error, "components.database.mysql.password"));
  EXPECT_TRUE(HasAnyOnField(placeholders, IssueSeverity::Error, "components.database.mysql.root_password"));

  manifest["components"]["database"]["mysql"]["password"] = "app-Password_123";
  manifest["components"]["database"]["mysql"]["root_password"] = "root-Password_456";
  const IssueList filled = SchemaValidator::Validate(manifest);
  EXPECT_FALSE(HasSeverity(filled, IssueSeverity::Error)) << Describe(filled);

  manifest["components"]["database"]["http_port"] = 8787;   // the relay gateway's port
  EXPECT_TRUE(HasAnyOnField(SchemaValidator::Validate(manifest), IssueSeverity::Error, "components.database.http_port"));
}

} // namespace ks::configurator
