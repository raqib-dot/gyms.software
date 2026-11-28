#include "EnvWriter.h"

#include "DotEnv.h"

#include <Windows.h>

#include <filesystem>
#include <fstream>
#include <string>

namespace ks::installer {

namespace {

constexpr const char* kHeaderLine = "# Written by KioskServiceInstaller. Re-running the installer rewrites this file.";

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

bool EnvWriter::Write(const std::wstring& filePath, const EnvMap& env, std::string& error) const {
  std::string content;
  content.reserve(256 + env.size() * 48);
  content += kHeaderLine;
  content += '\n';

  // EnvMap is a std::map, so iteration order is already sorted by key.
  for (const auto& [key, value] : env) {
    std::string line;
    if (!dotenv::FormatLine(key, value, line, error)) {
      return false;
    }
    content += line;
    content += '\n';
  }

  const std::filesystem::path target(filePath);
  const std::filesystem::path parent = target.parent_path();
  if (!parent.empty()) {
    std::error_code ec;
    std::filesystem::create_directories(parent, ec);
    if (ec) {
      error = "Failed creating directory for .env: " + ec.message();
      return false;
    }
  }

  std::ofstream out(target, std::ios::binary | std::ios::trunc);
  if (!out.is_open()) {
    error = "Unable to open .env for writing: " + WideToUtf8(filePath);
    return false;
  }

  out.write(content.data(), static_cast<std::streamsize>(content.size()));
  out.flush();
  if (!out.good()) {
    error = "Failed writing .env: " + WideToUtf8(filePath);
    return false;
  }

  return true;
}

} // namespace ks::installer
