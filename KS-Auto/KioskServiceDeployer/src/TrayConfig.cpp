#include "TrayConfig.h"

#include "ComponentCatalog.h"
#include "ProductNames.h"

#include <Windows.h>

namespace ks::installer {

namespace {

using nlohmann::json;

std::string WideToUtf8(const std::wstring& input) {
  if (input.empty()) {
    return {};
  }

  const int required = WideCharToMultiByte(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), nullptr, 0, nullptr, nullptr);
  if (required <= 0) {
    return {};
  }

  std::string out(static_cast<std::size_t>(required), '\0');
  const int written = WideCharToMultiByte(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), out.data(), required, nullptr, nullptr);
  if (written != required) {
    return {};
  }

  return out;
}

} // namespace

json BuildTrayConfigJson(const ConfigData& config, const std::wstring& installDir) {
  std::wstring directory = installDir;
  while (!directory.empty() && (directory.back() == L'\\' || directory.back() == L'/')) {
    directory.pop_back();
  }
  const std::string installPathUtf8 = WideToUtf8(directory);

  // Same fallback chain as kiosk-service/src/index.mjs (FINGERPRINT_LOG_DIR is the legacy alias).
  std::string logDir = EnvStr(config.env, "KIOSK_SERVICE_LOG_DIR", EnvStr(config.env, "FINGERPRINT_LOG_DIR", {}));
  if (logDir.empty()) {
    logDir = installPathUtf8 + "\\logs";
  }

  json tray = json::object();
  tray["service_name"] = config.serviceName.empty() ? std::string(product::kServiceNameDefaultUtf8) : config.serviceName;
  tray["install_path"] = installPathUtf8;
  tray["log_dir"] = logDir;

  json components = json::object();
  for (const auto& descriptor : Components()) {
    const TrayStatusSpec& spec = descriptor.tray;
    const std::string host = ProbeHost(EnvStr(config.env, spec.hostEnvKey, spec.defaultHost));
    const int port = EnvInt(config.env, spec.portEnvKey, spec.defaultPort);

    json entry = json::object();
    entry["enabled"] = config.IsEnabled(descriptor.id);
    entry["label"] = descriptor.displayName;
    entry["status_url"] = spec.scheme + "://" + host + ":" + std::to_string(port) + spec.path;
    entry["detail_field"] = spec.detailField;
    entry["detail_true"] = spec.detailTrueText;
    entry["detail_false"] = spec.detailFalseText;
    components[descriptor.key] = std::move(entry);
  }
  tray["components"] = std::move(components);

  return tray;
}

} // namespace ks::installer
