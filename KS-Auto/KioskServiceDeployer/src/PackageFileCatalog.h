#pragma once

#include "ComponentCatalog.h"

#include <functional>
#include <map>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace ks::installer {

struct PackagedFileSpec {
  std::string logicalName;
  std::string repoRelativePath;
  std::optional<ComponentId> requiredFor;   // nullopt = required for every deployment
  bool inServiceFallback{false};            // copied to <bundle>/service-fallback
  bool pinBesideInstaller{false};           // BundleBuilder tries <installerDir>/<logicalName> first
};

// The 36 rows of deploy_config.template.json "files", in template order.
[[nodiscard]] const std::vector<PackagedFileSpec>& PackagedFiles();

// Logical names that must be present for the given component set (missing key => descriptor default).
[[nodiscard]] std::vector<std::string> RequiredLogicalNames(const std::map<std::string, bool>& componentEnabled);

// Subset of RequiredLogicalNames flagged inServiceFallback.
[[nodiscard]] std::vector<std::string> ServiceFallbackLogicalNames(const std::map<std::string, bool>& componentEnabled);

// '\\' -> '/', collapse '//' runs.
[[nodiscard]] std::string NormalizeLogicalName(std::string_view logicalName);

[[nodiscard]] std::vector<std::string> MissingLogicalNames(
    const std::vector<std::string>& required,
    const std::function<bool(const std::string&)>& exists);

} // namespace ks::installer
