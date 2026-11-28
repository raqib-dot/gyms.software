#pragma once

#include "ComponentCatalog.h"
#include "ConfigPackageManager.h"
#include "ValidationIssue.h"

#include <nlohmann/json.hpp>

#include <map>
#include <string>
#include <string_view>
#include <vector>

namespace ks::installer {

struct ManifestParseResult {
  ConfigData config;
  nlohmann::json files;                    // the manifest "files" object (raw, unresolved)
  std::vector<ValidationIssue> issues;
  int detectedSchemaVersion{0};            // 3, or 2 for a legacy manifest without schema_version
};

// Fills every ConfigData field from a v3 manifest (or a legacy v2 one, see deploy spec §2.4),
// applies the legacy aliases, flattens env and derives mosquitto port/username/password from it.
// Returns false (with error) for structural failures; softer problems become issues.
[[nodiscard]] bool ParseManifest(const nlohmann::json& manifest, ManifestParseResult& out, std::string& error);

// env.shared + env.<component> for every enabled component, then FINGERPRINT_SERVICE_ENABLED /
// RELAY_GATEWAY_ENABLED derived from componentEnabled. Empty values are dropped.
[[nodiscard]] bool FlattenEnv(
    const nlohmann::json& envNode,
    const std::map<std::string, bool>& componentEnabled,
    EnvMap& out,
    std::vector<ValidationIssue>& issues,
    std::string& error);

// string as-is; bool -> "true"/"false"; number -> dump(); null -> ""; object/array -> false.
[[nodiscard]] bool EnvValueToString(const nlohmann::json& value, std::string& out);

// Trimmed env.<group>.<key> from a manifest ("" when absent). For a legacy manifest, group "shared"
// reads the flat env.
[[nodiscard]] std::string EnvGroupValue(const nlohmann::json& manifest, std::string_view group, std::string_view key);

// Equals deploy_config.template.json (placeholders only).
[[nodiscard]] nlohmann::json BuildDefaultManifest();

// 1|true|yes|on (case-insensitive) -> true; empty -> fallback; anything else -> false (env.mjs envFlag).
[[nodiscard]] bool ParseFlag(std::string_view text, bool fallback);

// "<UPPER_CASE_NAME>" — the template's unfilled-secret convention. ParseManifest turns any such value of an
// enabled component's required/secret env key (and of cloudflared_token) into an Error, so neither the CLI
// nor the GUI can package it and the installer refuses a package that still carries one.
[[nodiscard]] bool IsPlaceholderValue(std::string_view value);

} // namespace ks::installer
