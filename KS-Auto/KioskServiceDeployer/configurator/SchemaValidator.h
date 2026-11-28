#pragma once

#include "ComponentCatalog.h"
#include "Types.h"

#include <filesystem>
#include <nlohmann/json.hpp>
#include <string>
#include <vector>

namespace ks::configurator {

// GUI-side manifest validation (rules V01-V34 of the deploy spec). Errors block generation.
// repoRoot, when given, enables the on-disk checks (V34: prebuilt dpudd-addon.node).
// Depends only on nlohmann and the core catalog/loader/dotenv/crypto headers - no ImGui.
class SchemaValidator {
public:
  [[nodiscard]] static std::vector<ValidationIssue> Validate(const nlohmann::json& model, const std::filesystem::path& repoRoot = {});
  [[nodiscard]] static bool HasErrors(const std::vector<ValidationIssue>& issues);

  // Service default for a component port env key (catalog firewall/health/tray specs; MQTT_PORT = 1883); 0 if unknown.
  [[nodiscard]] static int DefaultPort(const ks::installer::ComponentDescriptor& component, const std::string& portEnvKey);
};

} // namespace ks::configurator
