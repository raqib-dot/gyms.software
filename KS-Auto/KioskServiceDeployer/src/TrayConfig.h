#pragma once

#include "ConfigPackageManager.h"

#include <nlohmann/json.hpp>

#include <string>

namespace ks::installer {

// Contents of <installDir>\tray-config.json: service name, install path, log dir and one status entry
// per catalog component (label, status_url through ProbeHost, detail field and texts). Never secrets.
[[nodiscard]] nlohmann::json BuildTrayConfigJson(const ConfigData& config, const std::wstring& installDir);

} // namespace ks::installer
