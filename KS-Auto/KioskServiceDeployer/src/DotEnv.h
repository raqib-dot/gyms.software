#pragma once

#include "ComponentCatalog.h"

#include <string>
#include <string_view>

// C++ mirror of kiosk-service/src/env.mjs (loadDotEnvFile + unquote): what the service reads back
// is exactly what these rules produce, so Parse(Write(env)) == env for every FormatLine-accepted value.
namespace ks::installer::dotenv {

// Split on \r?\n, trim, skip blank and '#' lines, key = text before the first '=', key must match
// ^[A-Za-z_][A-Za-z0-9_]*$, value trimmed then one matching "..." or '...' pair stripped; first duplicate wins.
[[nodiscard]] EnvMap Parse(std::string_view text);

[[nodiscard]] bool IsValidKey(std::string_view key);

// Produces one .env line (without the trailing newline). Values with leading/trailing whitespace or
// starting with a quote are wrapped in double quotes; everything else is written raw (env.mjs takes
// '\' and '#' literally). Fails for invalid keys, line breaks, and quoted values containing '"'.
[[nodiscard]] bool FormatLine(const std::string& key, const std::string& value, std::string& lineOut, std::string& error);

} // namespace ks::installer::dotenv
