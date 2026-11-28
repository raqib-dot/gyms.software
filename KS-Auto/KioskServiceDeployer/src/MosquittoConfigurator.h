#pragma once

#include "ConfigPackageManager.h"
#include "FileManager.h"
#include "FirewallManager.h"
#include "ProcessController.h"

#include <filesystem>
#include <string>

namespace ks::installer {

// First line of the listener block. Identical to the marker in
// kiosk-service/scripts/configure-mosquitto-lan.ps1, so a block written by the manual
// script is replaced rather than duplicated.
inline constexpr char kMosquittoListenerMarker[] = "# Gyms Software local relay MQTT listener";

// Native replacement for configure-mosquitto-lan.ps1: password file, listener block,
// config test, firewall rule and broker restart, driven by MosquittoOptions.
class MosquittoConfigurator {
public:
  // The listener block (LF line endings, trailing newline); <dir> is installDir without a
  // trailing separator.
  [[nodiscard]] static std::string BuildListenerBlock(const MosquittoOptions& options);

  // Replaces the text from the marker line up to the next blank line (or EOF) with `block`;
  // appends "\n" + block when the marker is absent. Applying it twice yields the same text.
  [[nodiscard]] static std::string UpsertListenerBlock(const std::string& conf, const std::string& block);

  // Full idempotent configuration of the local broker. Fails with a message naming the
  // missing prerequisite (installation, credentials) or the rejected configuration.
  [[nodiscard]] bool Apply(const MosquittoOptions& options, FirewallManager& firewall, std::string& error) const;

private:
  [[nodiscard]] static bool ResolveInstallDirectory(const MosquittoOptions& options, std::filesystem::path& directoryOut);
  [[nodiscard]] bool RestartBrokerService(std::string& error) const;

  ProcessController processController_;
  FileManager fileManager_;
};

} // namespace ks::installer
