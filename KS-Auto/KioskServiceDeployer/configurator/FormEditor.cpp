#include "FormEditor.h"

#include "ComponentCatalog.h"
#include "ManifestLoader.h"
#include "SchemaValidator.h"

#include "imgui.h"
#include "misc/cpp/imgui_stdlib.h"

#include <algorithm>
#include <cfloat>
#include <cstdlib>
#include <initializer_list>
#include <string>
#include <vector>

namespace ks::configurator {

namespace {

using nlohmann::json;
using ks::installer::ComponentDescriptor;
using ks::installer::ComponentId;

constexpr const char* kSharedGroup = "shared";
constexpr const char* kWhitespace = " \t\r\n\v\f";

std::string Trim(const std::string& text) {
  const auto first = text.find_first_not_of(kWhitespace);
  if (first == std::string::npos) {
    return {};
  }
  const auto last = text.find_last_not_of(kWhitespace);
  return text.substr(first, last - first + 1);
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

const json* FindAt(const json& model, std::initializer_list<const char*> path) {
  const json* node = &model;
  for (const char* segment : path) {
    if (!node->is_object()) {
      return nullptr;
    }
    const auto it = node->find(segment);
    if (it == node->end()) {
      return nullptr;
    }
    node = &*it;
  }
  return node;
}

// Creates intermediate objects as needed and returns the leaf node (which may still be null/absent).
json& EnsureAt(json& model, std::initializer_list<const char*> path) {
  json* node = &model;
  for (const char* segment : path) {
    if (!node->is_object()) {
      *node = json::object();
    }
    node = &(*node)[segment];
  }
  return *node;
}

bool BoolAt(const json& model, std::initializer_list<const char*> path, bool fallback) {
  const json* node = FindAt(model, path);
  return node != nullptr && node->is_boolean() ? node->get<bool>() : fallback;
}

std::string StringAt(const json& model, std::initializer_list<const char*> path, const std::string& fallback) {
  const json* node = FindAt(model, path);
  return node != nullptr && node->is_string() ? node->get<std::string>() : fallback;
}

std::string ValueText(const json& value) {
  std::string text;
  if (ks::installer::EnvValueToString(value, text)) {
    return text;
  }
  return value.dump();
}

bool ComponentOn(const json& model, const ComponentDescriptor& descriptor) {
  const json* components = FindObject(model, "components");
  if (components == nullptr) {
    // Legacy manifests (no schema_version) without components are fingerprint-only.
    if (model.is_object() && !model.contains("schema_version")) {
      return descriptor.id == ComponentId::Fingerprint;
    }
    return descriptor.enabledByDefault;
  }
  const json* node = FindObject(*components, descriptor.key.c_str());
  if (node == nullptr) {
    return descriptor.enabledByDefault;
  }
  const auto it = node->find("enabled");
  return it != node->end() && it->is_boolean() ? it->get<bool>() : descriptor.enabledByDefault;
}

// The env group that currently holds `key`: the preferred group first, then shared, then any known group.
std::string FindEnvGroup(const json& model, const std::string& key, const std::string& preferredGroup) {
  const json* env = FindObject(model, "env");
  if (env == nullptr) {
    return {};
  }

  std::vector<std::string> candidates{preferredGroup, kSharedGroup};
  for (const auto& descriptor : ks::installer::Components()) {
    candidates.push_back(descriptor.key);
  }

  for (const auto& group : candidates) {
    const json* node = FindObject(*env, group.c_str());
    if (node != nullptr && node->contains(key)) {
      return group;
    }
  }
  return {};
}

std::string EnvValue(const json& model, const std::string& key, const std::string& preferredGroup) {
  const std::string group = FindEnvGroup(model, key, preferredGroup);
  if (group.empty()) {
    return {};
  }
  const json* node = FindAt(model, {"env"});
  const auto groupIt = node->find(group);
  const auto it = groupIt->find(key);
  return it->is_null() ? std::string{} : ValueText(*it);
}

// Writes into the group that already holds the key, else into the section's group.
void SetEnvValue(json& model, const std::string& key, const std::string& preferredGroup, const std::string& value) {
  std::string group = FindEnvGroup(model, key, preferredGroup);
  if (group.empty()) {
    group = preferredGroup;
  }
  json& env = EnsureAt(model, {"env"});
  if (!env.is_object()) {
    env = json::object();
  }
  json& groupNode = env[group];
  if (!groupNode.is_object()) {
    groupNode = json::object();
  }
  groupNode[key] = value;
}

std::string EffectiveValue(const json& model, const std::string& key, const std::string& preferredGroup, const std::string& fallback) {
  const std::string value = Trim(EnvValue(model, key, preferredGroup));
  return value.empty() ? fallback : value;
}

int EffectivePort(const json& model, const ComponentDescriptor& descriptor, const std::string& portKey) {
  const std::string text = EffectiveValue(model, portKey, descriptor.key, {});
  if (!text.empty()) {
    char* end = nullptr;
    const long value = std::strtol(text.c_str(), &end, 10);
    if (end != nullptr && *end == '\0' && value >= 1 && value <= 65535) {
      return static_cast<int>(value);
    }
  }
  return SchemaValidator::DefaultPort(descriptor, portKey);
}

std::string OnOff(bool value) {
  return value ? "on" : "off";
}

std::vector<std::string> EnvGroupNames() {
  std::vector<std::string> names{kSharedGroup};
  for (const auto& descriptor : ks::installer::Components()) {
    names.push_back(descriptor.key);
  }
  return names;
}

// What a field expects: `example` is shown inside an empty field and repeated in a caption
// under the field together with `rule`, so the format stays visible once a value is typed.
// Required fields get a red asterisk after their label; every other label ends in "(optional)".
struct FieldHint {
  const char* example;
  const char* rule;
  bool required{false};
};

constexpr ImVec4 kRequiredColor{0.90f, 0.30f, 0.30f, 1.0f};

void RenderHintCaption(const FieldHint& hint) {
  ImGui::Indent();
  ImGui::TextDisabled("Example: %s. %s", hint.example, hint.rule);
  ImGui::Unindent();
}

void RenderRequiredMark() {
  ImGui::SameLine(0.0f, 4.0f);
  ImGui::TextColored(kRequiredColor, "*");
}

std::string FieldLabel(const char* label, const FieldHint& hint) {
  return hint.required ? std::string(label) : std::string(label) + " (optional)";
}

void RenderRequiredLegend() {
  ImGui::TextColored(kRequiredColor, "*");
  ImGui::SameLine(0.0f, 4.0f);
  ImGui::TextDisabled("= required. Fields marked (optional) can stay blank; the kiosk service then uses its default.");
  ImGui::Spacing();
}

// Widgets that edit the model. `changed` is set when the model was written.
class FormWidgets {
public:
  FormWidgets(GuiState& state, const char* group, bool& changed) : state_(state), group_(group), changed_(changed) {}

  void Text(const char* label, const char* key, const FieldHint& hint) {
    std::string value = EnvValue(state_.model, key, group_);
    if (ImGui::InputTextWithHint(FieldLabel(label, hint).c_str(), hint.example, &value)) {
      SetEnvValue(state_.model, key, group_, value);
      changed_ = true;
    }
    if (hint.required) {
      RenderRequiredMark();
    }
    RenderHintCaption(hint);
  }

  void Secret(const char* label, const char* key, const char* generateLabel, GuiState::SecretFormat format, const FieldHint& hint) {
    ImGui::PushID(key);
    std::string value = EnvValue(state_.model, key, group_);
    const ImGuiInputTextFlags flags = state_.showSecrets ? ImGuiInputTextFlags_None : ImGuiInputTextFlags_Password;
    if (ImGui::InputTextWithHint(FieldLabel(label, hint).c_str(), hint.example, &value, flags)) {
      SetEnvValue(state_.model, key, group_, value);
      changed_ = true;
    }
    if (hint.required) {
      RenderRequiredMark();
    }
    ImGui::SameLine();
    if (ImGui::Button(generateLabel)) {
      std::string generated;
      std::string error;
      if (GuiState::GenerateSecret(format, generated, error)) {
        SetEnvValue(state_.model, key, group_, generated);
        changed_ = true;
        state_.SetStatus(std::string("New value generated for ") + key + ".");
      } else {
        state_.SetStatus("Random generation failed: " + error);
      }
    }
    RenderHintCaption(hint);
    ImGui::PopID();
  }

  void Flag(const char* label, const char* key) {
    bool value = ks::installer::ParseFlag(EnvValue(state_.model, key, group_), false);
    if (ImGui::Checkbox(label, &value)) {
      SetEnvValue(state_.model, key, group_, value ? "true" : "false");
      changed_ = true;
    }
  }

  void ModelBool(const char* label, std::initializer_list<const char*> path, bool fallback) {
    bool value = BoolAt(state_.model, path, fallback);
    if (ImGui::Checkbox(label, &value)) {
      EnsureAt(state_.model, path) = value;
      changed_ = true;
    }
  }

  void ModelString(const char* label, std::initializer_list<const char*> path, const std::string& fallback, const FieldHint& hint) {
    std::string value = StringAt(state_.model, path, fallback);
    if (ImGui::InputTextWithHint(FieldLabel(label, hint).c_str(), hint.example, &value)) {
      EnsureAt(state_.model, path) = value;
      changed_ = true;
    }
    if (hint.required) {
      RenderRequiredMark();
    }
    RenderHintCaption(hint);
  }

  void ModelSecret(const char* label, std::initializer_list<const char*> path, const char* generateLabel,
                   GuiState::SecretFormat format, const FieldHint& hint) {
    ImGui::PushID(label);
    std::string value = StringAt(state_.model, path, {});
    const ImGuiInputTextFlags flags = state_.showSecrets ? ImGuiInputTextFlags_None : ImGuiInputTextFlags_Password;
    if (ImGui::InputTextWithHint(FieldLabel(label, hint).c_str(), hint.example, &value, flags)) {
      EnsureAt(state_.model, path) = value;
      changed_ = true;
    }
    if (hint.required) {
      RenderRequiredMark();
    }
    ImGui::SameLine();
    if (ImGui::Button(generateLabel)) {
      std::string generated;
      std::string error;
      if (GuiState::GenerateSecret(format, generated, error)) {
        EnsureAt(state_.model, path) = generated;
        changed_ = true;
        state_.SetStatus(std::string("New value generated for ") + label + ".");
      } else {
        state_.SetStatus("Random generation failed: " + error);
      }
    }
    RenderHintCaption(hint);
    ImGui::PopID();
  }

  void ModelInt(const char* label, std::initializer_list<const char*> path, int fallback, int min, int max, const FieldHint& hint) {
    const json* node = FindAt(state_.model, path);
    int value = node != nullptr && node->is_number_integer() ? node->get<int>() : fallback;
    if (ImGui::InputInt(FieldLabel(label, hint).c_str(), &value)) {
      EnsureAt(state_.model, path) = std::clamp(value, min, max);
      changed_ = true;
    }
    if (hint.required) {
      RenderRequiredMark();
    }
    RenderHintCaption(hint);
  }

  void ModelSeconds(const char* label, std::initializer_list<const char*> path, int fallback) {
    const json* node = FindAt(state_.model, path);
    int value = node != nullptr && node->is_number_integer() ? node->get<int>() : fallback;
    if (ImGui::InputInt(label, &value)) {
      EnsureAt(state_.model, path) = std::max(1, value);
      changed_ = true;
    }
  }

private:
  GuiState& state_;
  const char* group_;
  bool& changed_;
};

void RenderDisabledNotice(const ComponentDescriptor& descriptor) {
  ImGui::TextDisabled("%s is turned off. Turn it on in Components to edit these settings.", descriptor.displayName.c_str());
  ImGui::Spacing();
}

void RenderComponents(GuiState& state, bool& changed) {
  ImGui::TextUnformatted("Components installed on this kiosk");
  ImGui::Separator();
  ImGui::TextDisabled("At least one component must be on. Settings for a component that is off are greyed out.");
  ImGui::Spacing();

  const auto& fingerprint = ks::installer::Component(ComponentId::Fingerprint);
  const auto& relay = ks::installer::Component(ComponentId::Relay);

  FormWidgets widgets(state, kSharedGroup, changed);
  widgets.ModelBool("Fingerprint scanner", {"components", "fingerprint", "enabled"}, ComponentOn(state.model, fingerprint));
  ImGui::TextDisabled("Installs the DigitalPersona SDK; engine on port %d, capture on %d.",
                      EffectivePort(state.model, fingerprint, "FINGERPRINT_ENGINE_PORT"),
                      EffectivePort(state.model, fingerprint, "FINGERPRINT_SERVICE_PORT"));
  ImGui::Spacing();

  widgets.ModelBool("Turnstile relay gateway", {"components", "relay", "enabled"}, ComponentOn(state.model, relay));
  ImGui::TextDisabled("Installs Mosquitto; gateway on port %d.", EffectivePort(state.model, relay, "RELAY_GATEWAY_PORT"));
  ImGui::Spacing();

  const auto& database = ks::installer::Component(ComponentId::Database);
  widgets.ModelBool("Offline database (keep the kiosks working when the internet drops)", {"components", "database", "enabled"},
                    ComponentOn(state.model, database));
  ImGui::TextDisabled("Installs MySQL, PHP, Caddy and the Gyms Software app; tablets reach this PC on port %d when the gym's server is down.",
                      [&]() {
                        const json* port = FindAt(state.model, {"components", "database", "http_port"});
                        return port != nullptr && port->is_number_integer() ? port->get<int>() : 8080;
                      }());
}

void RenderOfflineDatabase(GuiState& state, bool& changed) {
  const auto& descriptor = ks::installer::Component(ComponentId::Database);
  const bool on = ComponentOn(state.model, descriptor);

  ImGui::TextUnformatted("Offline database");
  ImGui::Separator();
  ImGui::TextWrapped("This PC keeps a copy of the gym in MySQL and serves it to the kiosk tablets while the gym's server cannot be "
                     "reached. The tablets use the gym's server whenever it answers; this PC sends up what happened on it as soon as "
                     "the line is back. The bundle needs offline-app.zip (KS-Auto\\KioskServiceDeployer\\scripts\\Build-OfflineApp.ps1).");
  ImGui::Spacing();
  if (!on) {
    RenderDisabledNotice(descriptor);
  }

  ImGui::BeginDisabled(!on);
  FormWidgets widgets(state, descriptor.key.c_str(), changed);
  widgets.ModelString("Gym's web address", {"components", "database", "cloud_url"}, "",
                      {"https://ironparadise.gyms.software", "The gym's own server. Blank: activate the PC by hand later with Activate-OfflineHub", false});
  widgets.ModelString("Activation code", {"components", "database", "activation_code"}, "",
                      {"tiger lamp cloud", "From the gym's Offline mode page. It lasts 30 minutes; if it has run out, the install still finishes", false});
  widgets.ModelString("Name for this PC", {"components", "database", "label"}, "",
                      {"Front desk PC", "Shown on the gym's Offline mode page", false});
  widgets.ModelString("App folder", {"components", "database", "app_dir"}, "C:\\GymSoftware\\app",
                      {"C:\\GymSoftware\\app", "Outside the install path. Holds the app and its storage; never removed by the uninstaller", true});
  widgets.ModelInt("Web port for the tablets", {"components", "database", "http_port"}, 8080, 1, 65535,
                   {"8080", "The firewall rule opens it on the LAN", true});
  widgets.ModelString("Address the tablets use", {"components", "database", "lan_url"}, "",
                      {"http://192.168.1.50:8080", "Blank: this PC's LAN IPv4 address and the web port. Give the PC a fixed address on the router", false});
  widgets.ModelInt("PHP workers", {"components", "database", "php_workers"}, 4, 1, 16,
                   {"4", "Requests served at once. One per busy tablet is plenty", true});

  ImGui::Spacing();
  ImGui::TextUnformatted("MySQL on this PC");
  widgets.ModelBool("Install MySQL, PHP and Caddy with Chocolatey", {"components", "database", "install_via_choco"}, true);
  widgets.ModelInt("MySQL port", {"components", "database", "mysql", "port"}, 3306, 1, 65535,
                   {"3306", "MySQL listens on 127.0.0.1 only", true});
  widgets.ModelString("Database name", {"components", "database", "mysql", "database"}, "gym_hub",
                      {"gym_hub", "Letters, digits and _", true});
  widgets.ModelString("App login", {"components", "database", "mysql", "username"}, "gym_hub",
                      {"gym_hub", "Letters, digits and _, not root", true});
  widgets.ModelSecret("App login password", {"components", "database", "mysql", "password"}, "Generate password",
                      GuiState::SecretFormat::Password, {"24 or more characters", "Written to the app's .env. Generate password fills it in", true});
  widgets.ModelSecret("MySQL root password", {"components", "database", "mysql", "root_password"}, "Generate root password",
                      GuiState::SecretFormat::Password,
                      {"24 or more characters", "Set on a fresh MySQL; on a PC that already has one, this must be it. Keep a copy", true});

  ImGui::Spacing();
  ImGui::TextUnformatted("Sync timing");
  widgets.Text("Send every (seconds)", "DATABASE_SYNC_PUSH_SECONDS", {"30", "What happened on this PC goes up this often while the line is up"});
  widgets.Text("Fetch every (seconds)", "DATABASE_SYNC_PULL_SECONDS", {"20", "How fresh this PC's copy is when the line drops"});
  widgets.Text("Check while offline (seconds)", "DATABASE_SYNC_RECONNECT_SECONDS",
               {"5", "How often a cut-off PC asks whether the gym's server is back; it syncs the moment it is"});
  ImGui::EndDisabled();
}

void RenderInstall(GuiState& state, bool& changed) {
  ImGui::TextUnformatted("Windows service and installer behaviour");
  ImGui::Separator();
  ImGui::Spacing();

  FormWidgets widgets(state, kSharedGroup, changed);
  widgets.ModelString("Install path", {"install_path"}, "C:\\GymKioskService",
                      {"C:\\GymKioskService", "Absolute Windows path on the kiosk PC. The installer creates it if it does not exist", true});
  widgets.ModelString("Windows service name", {"service_name"}, "GymKioskService",
                      {"GymKioskService", "Letters, digits, - and _ only, up to 64 characters. Also used for the tray task name", true});
  widgets.ModelBool("Start the service automatically", {"auto_start"}, true);

  const bool fingerprintOn = ComponentOn(state.model, ks::installer::Component(ComponentId::Fingerprint));
  ImGui::BeginDisabled(!fingerprintOn);
  const std::string architecture = StringAt(state.model, {"components", "fingerprint", "sdk", "architecture"}, "auto");
  int archIndex = 0;
  if (architecture == "x64") {
    archIndex = 1;
  } else if (architecture == "x86") {
    archIndex = 2;
  }
  // Adjacent literals keep each "\0" separate from the following digit (no "\0x6.." octal-escape ambiguity).
  if (ImGui::Combo("SDK architecture", &archIndex, "auto (detect)\0" "x64\0" "x86\0")) {
    const char* values[] = {"auto", "x64", "x86"};
    EnsureAt(state.model, {"components", "fingerprint", "sdk", "architecture"}) = values[std::clamp(archIndex, 0, 2)];
    changed = true;
  }
  widgets.ModelBool("Install the DigitalPersona SDK", {"components", "fingerprint", "sdk", "install"}, true);
  ImGui::EndDisabled();

  widgets.ModelBool("Manage Windows Firewall rules", {"firewall", "manage_rules"}, true);
  widgets.ModelBool("Install the tray icon", {"optional_overrides", "tray_enabled"}, true);
  widgets.ModelBool("Remove an old FingerprintService before installing", {"optional_overrides", "retire_legacy_fingerprint_service"}, true);
}

void RenderFingerprint(GuiState& state, bool& changed) {
  const auto& descriptor = ks::installer::Component(ComponentId::Fingerprint);
  const bool on = ComponentOn(state.model, descriptor);

  ImGui::TextUnformatted("Fingerprint scanner");
  ImGui::Separator();
  if (!on) {
    RenderDisabledNotice(descriptor);
  }

  ImGui::BeginDisabled(!on);
  FormWidgets widgets(state, descriptor.key.c_str(), changed);
  widgets.Text("Listen address", "FINGERPRINT_SERVICE_HOST",
               {"127.0.0.1", "127.0.0.1 when the kiosk browser runs on this PC; 0.0.0.0 when tablets on the LAN connect"});
  widgets.Text("WebSocket port", "FINGERPRINT_SERVICE_PORT",
               {"8765", "Whole number 1 to 65535, different from the other ports. Laravel KIOSK_FINGERPRINT_WS_URL points here"});
  widgets.Text("Engine port", "FINGERPRINT_ENGINE_PORT",
               {"8766", "Whole number 1 to 65535. Laravel BIOMETRIC_URL points here"});
  const bool apiKeyRequired = !ks::installer::ParseFlag(EnvValue(state.model, "FINGERPRINT_ENGINE_ALLOW_NO_AUTH", descriptor.key), false);
  widgets.Secret("Engine API key", "FINGERPRINT_ENGINE_API_KEY", "Generate key", GuiState::SecretFormat::Hex32Bytes,
                 {"64 hexadecimal characters",
                  apiKeyRequired ? "Same value as Laravel BIOMETRIC_API_KEY. Generate key fills it in"
                                 : "Not needed while requests without an API key are allowed (development only)",
                  apiKeyRequired});
  widgets.Flag("Allow requests without API key (development only)", "FINGERPRINT_ENGINE_ALLOW_NO_AUTH");
  widgets.Flag("Simulate the scanner (development only)", "FINGERPRINT_SERVICE_SIMULATION");
  widgets.Text("Match threshold", "FINGERPRINT_ENGINE_MATCH_THRESHOLD",
               {"0.92", "Number between 0 and 1. Higher means a stricter match"});
  widgets.Text("Match margin", "FINGERPRINT_ENGINE_MATCH_MARGIN",
               {"0.08", "Number between 0 and 1. The best match must beat the second best by this much"});
  widgets.Text("Minimum capture quality", "FINGERPRINT_MIN_QUALITY",
               {"40", "Whole number 0 to 100. Scans below it are rejected and the member is asked to try again"});
  widgets.Text("DigitalPersona runtime folder", "DPUDD_PATH",
               {"C:\\Program Files\\DigitalPersona\\Bin", "Leave blank for the default folder; set it only when the SDK is installed somewhere else"});
  ImGui::EndDisabled();
}

void RenderRelay(GuiState& state, bool& changed) {
  const auto& descriptor = ks::installer::Component(ComponentId::Relay);
  const bool on = ComponentOn(state.model, descriptor);

  ImGui::TextUnformatted("Turnstile relay gateway");
  ImGui::Separator();
  if (!on) {
    RenderDisabledNotice(descriptor);
  }

  ImGui::BeginDisabled(!on);
  FormWidgets widgets(state, descriptor.key.c_str(), changed);
  widgets.Text("Listen address", "RELAY_GATEWAY_HOST",
               {"0.0.0.0", "0.0.0.0 so kiosk tablets on the LAN can send unlocks; 127.0.0.1 for this PC only"});
  widgets.Text("Gateway port", "RELAY_GATEWAY_PORT",
               {"8787", "Whole number 1 to 65535. The relay gateway URL in Settings > Terminals uses it"});
  widgets.Secret("Gateway token", "RELAY_GATEWAY_TOKEN", "Generate token", GuiState::SecretFormat::Base64Url32Bytes,
                 {"32 or more letters and digits", "Same value as the relay gateway token in Settings > Terminals. Generate token fills it in", true});
  widgets.Text("Relay board topic prefix", "RELAY_TOPIC_PREFIX",
               {"/dingtian/relay100", "Starts with / and matches the board serial shown in the relay board web UI"});
  widgets.Text("Turnstile channel", "RELAY_CHANNEL",
               {"1", "Relay channel wired to the turnstile, 1 to 32"});
  widgets.Text("Channels locked on connect", "RELAY_RESET_CHANNELS",
               {"1 or 1,2", "Comma-separated channels 1 to 32 that are returned to their locked state whenever the broker connects"});
  ImGui::EndDisabled();
}

void RenderMqttBroker(GuiState& state, bool& changed) {
  const auto& descriptor = ks::installer::Component(ComponentId::Relay);
  const bool on = ComponentOn(state.model, descriptor);

  ImGui::TextUnformatted("MQTT broker (Mosquitto)");
  ImGui::Separator();
  if (!on) {
    RenderDisabledNotice(descriptor);
  }

  ImGui::BeginDisabled(!on);
  FormWidgets widgets(state, descriptor.key.c_str(), changed);
  // The installer creates the broker login only when it installs or configures Mosquitto itself.
  const bool brokerManaged = BoolAt(state.model, {"components", "relay", "mosquitto", "install_via_choco"}, true)
      || BoolAt(state.model, {"components", "relay", "mosquitto", "configure_listener"}, true);
  widgets.Text("Broker host", "MQTT_HOST",
               {"127.0.0.1", "127.0.0.1 when Mosquitto runs on this PC, otherwise the broker's IPv4 address"});
  widgets.Text("Broker port", "MQTT_PORT",
               {"1883", "Whole number 1 to 65535. 1883 is the standard MQTT port"});
  widgets.Text("Username", "MQTT_USERNAME",
               {"gym_relay",
                brokerManaged ? "Broker login the gateway uses. The installer creates it in the Mosquitto password file"
                              : "Broker login the gateway uses. Leave blank only if the broker allows anonymous clients",
                brokerManaged});
  widgets.Secret("Password", "MQTT_PASSWORD", "Generate password", GuiState::SecretFormat::Password,
                 {"24 or more characters",
                  brokerManaged ? "Written to .env and to the Mosquitto password file. Generate password fills it in"
                                : "Written to .env. Generate password fills it in",
                  brokerManaged});
  widgets.Text("QoS", "MQTT_QOS",
               {"0", "0, 1 or 2. 0 is enough for a relay pulse"});
  widgets.Text("Broker URL override", "MQTT_URL",
               {"mqtt://192.0.2.10:1883", "Starts with mqtt://, mqtts://, ws:// or wss://. Leave blank to use the host and port above"});

  ImGui::Spacing();
  ImGui::TextUnformatted("Mosquitto on this PC");
  widgets.ModelBool("Install Mosquitto with Chocolatey", {"components", "relay", "mosquitto", "install_via_choco"}, true);
  widgets.ModelBool("Configure the Mosquitto listener on this PC", {"components", "relay", "mosquitto", "configure_listener"}, true);
  widgets.ModelString("Mosquitto folder", {"components", "relay", "mosquitto", "install_dir"}, "C:\\Program Files\\mosquitto",
                      {"C:\\Program Files\\mosquitto", "Folder that holds mosquitto.exe and mosquitto.conf"});
  widgets.ModelString("Listener bind address", {"components", "relay", "mosquitto", "bind_address"}, "0.0.0.0",
                      {"0.0.0.0", "0.0.0.0 so the relay board on the LAN can connect; 127.0.0.1 for this PC only"});
  widgets.ModelBool("Add firewall rule for the broker port", {"components", "relay", "mosquitto", "firewall_rule"}, true);
  ImGui::EndDisabled();
}

void RenderCloudflare(GuiState& state, bool& changed) {
  ImGui::TextUnformatted("Cloudflare tunnel");
  ImGui::Separator();
  ImGui::TextDisabled("Leave blank if this kiosk does not use a Cloudflare tunnel. Cloudflare Zero Trust > Networks > Tunnels > Install connector.");
  ImGui::Spacing();

  std::string token = StringAt(state.model, {"cloudflared_token"}, {});
  const ImGuiInputTextFlags flags = state.showSecrets ? ImGuiInputTextFlags_None : ImGuiInputTextFlags_Password;
  const FieldHint tokenHint{"eyJhIjoi...", "Long base64 text copied from the tunnel's Install connector command, starting with eyJ"};
  if (ImGui::InputTextWithHint("Connector token (optional)", tokenHint.example, &token, flags)) {
    EnsureAt(state.model, {"cloudflared_token"}) = token;
    changed = true;
  }
  RenderHintCaption(tokenHint);

  ImGui::Spacing();
  if (ImGui::Button(state.showSecrets ? "Hide secrets" : "Show secrets")) {
    state.showSecrets = !state.showSecrets;
  }
  ImGui::SameLine();
  ImGui::TextDisabled("Secrets are masked in every section until you show them. Never commit a filled template.");
}

void RenderAdvancedEnv(GuiState& state, bool& changed) {
  ImGui::TextUnformatted("Advanced env");
  ImGui::Separator();
  ImGui::TextDisabled("Every variable written to the kiosk's .env. Groups for a component that is off are not written.");
  ImGui::TextDisabled("Key example: KIOSK_SERVICE_LOG_DIR (letters, digits and _, not starting with a digit). Value example: C:\\GymKioskService\\logs");
  ImGui::Spacing();

  const std::vector<std::string> groupNames = EnvGroupNames();
  std::string comboItems;
  for (const auto& name : groupNames) {
    comboItems += name;
    comboItems.push_back('\0');
  }
  comboItems.push_back('\0');

  state.advancedEnvGroupIndex = std::clamp(state.advancedEnvGroupIndex, 0, static_cast<int>(groupNames.size()) - 1);
  ImGui::Combo("Group", &state.advancedEnvGroupIndex, comboItems.c_str());
  const std::string group = groupNames[static_cast<std::size_t>(state.advancedEnvGroupIndex)];

  json* groupNode = nullptr;
  if (state.model.is_object()) {
    const auto envIt = state.model.find("env");
    if (envIt != state.model.end() && envIt->is_object()) {
      const auto groupIt = envIt->find(group);
      if (groupIt != envIt->end() && groupIt->is_object()) {
        groupNode = &*groupIt;
      }
    }
  }

  std::vector<std::string>& order = state.envRowOrder[group];
  if (groupNode == nullptr) {
    order.clear();
  }

  int removeIndex = -1;
  int renameIndex = -1;
  std::string renameTo;

  if (ImGui::BeginTable("env_table", 3, ImGuiTableFlags_Borders | ImGuiTableFlags_RowBg | ImGuiTableFlags_SizingStretchProp)) {
    ImGui::TableSetupColumn("Key", ImGuiTableColumnFlags_WidthStretch, 0.4f);
    ImGui::TableSetupColumn("Value", ImGuiTableColumnFlags_WidthStretch, 0.5f);
    ImGui::TableSetupColumn("Remove", ImGuiTableColumnFlags_WidthFixed, 70.0f);
    ImGui::TableHeadersRow();

    for (int i = 0; i < static_cast<int>(order.size()); ++i) {
      const std::string& key = order[static_cast<std::size_t>(i)];
      if (groupNode == nullptr || !groupNode->contains(key)) {
        continue;
      }

      ImGui::PushID(i);
      ImGui::TableNextRow();

      ImGui::TableSetColumnIndex(0);
      const bool editingThisKey = state.envKeyEditGroup == group && state.envKeyEditIndex == i;
      std::string keyBuffer = editingThisKey ? state.envKeyEditBuffer : key;
      ImGui::SetNextItemWidth(-FLT_MIN);
      ImGui::InputTextWithHint("##env_key", "VARIABLE_NAME", &keyBuffer);
      if (ImGui::IsItemActive()) {
        state.envKeyEditGroup = group;
        state.envKeyEditIndex = i;
        state.envKeyEditBuffer = keyBuffer;
      }
      if (ImGui::IsItemDeactivatedAfterEdit()) {
        renameIndex = i;
        renameTo = Trim(keyBuffer);
        state.envKeyEditGroup.clear();
        state.envKeyEditIndex = -1;
        state.envKeyEditBuffer.clear();
      } else if (ImGui::IsItemDeactivated() && editingThisKey) {
        state.envKeyEditGroup.clear();
        state.envKeyEditIndex = -1;
        state.envKeyEditBuffer.clear();
      }

      ImGui::TableSetColumnIndex(1);
      std::string value = ValueText((*groupNode)[key]);
      const bool secret = ks::installer::IsSecretKeyName(key);
      ImGui::SetNextItemWidth(-FLT_MIN);
      if (ImGui::InputTextWithHint("##env_value", "value", &value, (secret && !state.showSecrets) ? ImGuiInputTextFlags_Password : ImGuiInputTextFlags_None)) {
        (*groupNode)[key] = value;
        changed = true;
      }

      ImGui::TableSetColumnIndex(2);
      if (ImGui::Button("Remove")) {
        removeIndex = i;
      }

      ImGui::PopID();
    }

    ImGui::EndTable();
  }

  if (groupNode != nullptr && renameIndex >= 0 && renameIndex < static_cast<int>(order.size())) {
    const std::string oldKey = order[static_cast<std::size_t>(renameIndex)];
    if (renameTo.empty()) {
      state.SetStatus("Variable name cannot be empty; rename undone.");
    } else if (renameTo != oldKey) {
      if (groupNode->contains(renameTo)) {
        state.SetStatus("'" + renameTo + "' already exists in " + group + "; rename undone.");
      } else {
        (*groupNode)[renameTo] = (*groupNode)[oldKey];
        groupNode->erase(oldKey);
        order[static_cast<std::size_t>(renameIndex)] = renameTo;
        changed = true;
      }
    }
  }

  if (groupNode != nullptr && removeIndex >= 0 && removeIndex < static_cast<int>(order.size())) {
    groupNode->erase(order[static_cast<std::size_t>(removeIndex)]);
    order.erase(order.begin() + removeIndex);
    changed = true;
  }

  if (ImGui::Button("Add variable")) {
    json& env = EnsureAt(state.model, {"env"});
    if (!env.is_object()) {
      env = json::object();
    }
    json& target = env[group];
    if (!target.is_object()) {
      target = json::object();
    }

    // Not "NEW_KEY": IsSecretKeyName matches KEY, which would mask the value cell until the row is renamed.
    std::string newKey = "NEW_VARIABLE";
    for (int suffix = 2; target.contains(newKey); ++suffix) {
      newKey = "NEW_VARIABLE_" + std::to_string(suffix);
    }
    target[newKey] = "";
    state.envRowOrder[group].push_back(newKey);
    changed = true;
  }

  ImGui::Spacing();
  ImGui::Separator();
  ImGui::TextUnformatted("Installer overrides");
  ImGui::Spacing();

  FormWidgets widgets(state, kSharedGroup, changed);
  widgets.ModelString("npm registry", {"optional_overrides", "npm_registry"}, {},
                      {"https://registry.npmjs.org", "http(s) URL of a package registry. Leave blank to use the default"});
  ImGui::TextDisabled("Timeouts are whole seconds, at least 1.");
  widgets.ModelSeconds("npm install timeout (s)", {"optional_overrides", "npm_install_timeout_seconds"}, 600);
  widgets.ModelSeconds("Chocolatey install timeout (s)", {"optional_overrides", "choco_install_timeout_seconds"}, 1200);
  widgets.ModelSeconds("cloudflared install timeout (s)", {"optional_overrides", "cloudflared_install_timeout_seconds"}, 120);
  widgets.ModelSeconds("Service start delay (s)", {"optional_overrides", "service_startup_delay_seconds"}, 2);
  widgets.ModelSeconds("Health check timeout (s)", {"optional_overrides", "health_check_timeout_seconds"}, 60);
}

void RenderPreview(GuiState& state) {
  ImGui::TextUnformatted("What the bundle will contain");
  ImGui::Separator();
  ImGui::Spacing();

  state.RefreshPreviewIfStale();

  ImGui::Text("Install path: %s", StringAt(state.model, {"install_path"}, "(missing)").c_str());
  ImGui::Text("Windows service: %s", StringAt(state.model, {"service_name"}, "(missing)").c_str());
  ImGui::Text("Start automatically: %s", BoolAt(state.model, {"auto_start"}, true) ? "yes" : "no");

  ImGui::Spacing();
  ImGui::TextUnformatted("Components");
  for (const auto& descriptor : ks::installer::Components()) {
    const bool on = ComponentOn(state.model, descriptor);
    ImGui::BulletText("%s: %s", descriptor.displayName.c_str(), OnOff(on).c_str());
    if (!on) {
      continue;
    }
    for (const auto& portKey : descriptor.portEnvKeys) {
      ImGui::Text("      %s = %d", portKey.c_str(), EffectivePort(state.model, descriptor, portKey));
    }
  }

  ImGui::Spacing();
  const std::string token = Trim(StringAt(state.model, {"cloudflared_token"}, {}));
  ImGui::Text("Cloudflare tunnel: %s", token.empty() ? "no" : "yes");

  const std::string repoRoot = GuiState::WideToUtf8(state.repoRootPath.wstring());
  ImGui::Text("Repository root: %s", repoRoot.empty() ? "not found - set it in Generation Settings" : repoRoot.c_str());

  ImGui::Spacing();
  ImGui::Text("Files to be packaged (%d)", static_cast<int>(state.previewFiles.size()));
  ImGui::SameLine();
  if (ImGui::SmallButton("Refresh")) {
    state.previewDirty = true;
  }

  if (!state.previewError.empty()) {
    ImGui::PushStyleColor(ImGuiCol_Text, ImVec4(0.95f, 0.55f, 0.35f, 1.0f));
    ImGui::TextWrapped("%s", state.previewError.c_str());
    ImGui::PopStyleColor();
  }

  if (ImGui::BeginChild("preview_files", ImVec2(0.0f, 220.0f), 0, ImGuiWindowFlags_HorizontalScrollbar)) {
    for (const auto& line : state.previewFiles) {
      ImGui::TextUnformatted(line.c_str());
    }
    for (const auto& line : state.previewLog) {
      ImGui::TextDisabled("%s", line.c_str());
    }
  }
  ImGui::EndChild();

  ImGui::Spacing();
  ImGui::TextUnformatted("Use Deploy Packages in the left panel.");
}

} // namespace

const char* NavigationSectionLabel(NavigationSection section) {
  switch (section) {
    case NavigationSection::Components:
      return "Components";
    case NavigationSection::Install:
      return "Install";
    case NavigationSection::Fingerprint:
      return "Fingerprint scanner";
    case NavigationSection::Relay:
      return "Turnstile relay";
    case NavigationSection::MqttBroker:
      return "MQTT broker";
    case NavigationSection::OfflineDatabase:
      return "Offline database";
    case NavigationSection::Cloudflare:
      return "Cloudflare tunnel";
    case NavigationSection::AdvancedEnv:
      return "Advanced env";
    case NavigationSection::PreviewGenerate:
      return "Preview & Generate";
    default:
      return "Unknown";
  }
}

void RenderFormEditor(GuiState& state, NavigationSection section) {
  if (!state.model.is_object()) {
    ImGui::TextUnformatted("The template root is not a JSON object. Fix it in the JSON editor or load a template.");
    return;
  }

  bool changed = false;

  if (section != NavigationSection::Components && section != NavigationSection::PreviewGenerate) {
    RenderRequiredLegend();
  }

  switch (section) {
    case NavigationSection::Components:
      RenderComponents(state, changed);
      break;
    case NavigationSection::Install:
      RenderInstall(state, changed);
      break;
    case NavigationSection::Fingerprint:
      RenderFingerprint(state, changed);
      break;
    case NavigationSection::Relay:
      RenderRelay(state, changed);
      break;
    case NavigationSection::MqttBroker:
      RenderMqttBroker(state, changed);
      break;
    case NavigationSection::OfflineDatabase:
      RenderOfflineDatabase(state, changed);
      break;
    case NavigationSection::Cloudflare:
      RenderCloudflare(state, changed);
      break;
    case NavigationSection::AdvancedEnv:
      RenderAdvancedEnv(state, changed);
      break;
    case NavigationSection::PreviewGenerate:
      RenderPreview(state);
      break;
    default:
      ImGui::TextUnformatted("Unknown section.");
      break;
  }

  if (changed) {
    state.OnModelMutated();
  }
}

} // namespace ks::configurator
