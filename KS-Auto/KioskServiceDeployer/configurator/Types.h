#pragma once

#include "ValidationIssue.h"

namespace ks::configurator {

// The GUI shares the core issue type so ManifestLoader / BundleBuilder issues can be listed unchanged.
using IssueSeverity = ks::installer::IssueSeverity;
using ValidationIssue = ks::installer::ValidationIssue;

} // namespace ks::configurator
