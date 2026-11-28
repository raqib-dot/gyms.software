#pragma once

#include <string>

namespace ks::installer {

enum class IssueSeverity {
  Info,
  Warning,
  Error,
};

struct ValidationIssue {
  IssueSeverity severity{IssueSeverity::Info};
  std::string field;
  std::string message;
};

} // namespace ks::installer
