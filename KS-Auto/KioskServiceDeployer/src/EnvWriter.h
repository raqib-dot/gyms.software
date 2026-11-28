#pragma once

#include "ComponentCatalog.h"

#include <string>

namespace ks::installer {

// Writes <installDir>\.env: one header comment, then one dotenv::FormatLine per key in sorted order,
// LF line endings, no BOM. Fails (without writing) if any value cannot be represented.
class EnvWriter {
public:
  [[nodiscard]] bool Write(const std::wstring& filePath, const EnvMap& env, std::string& error) const;
};

} // namespace ks::installer
