#pragma once

#include "SetupOrchestrator.h"

#include <string>
#include <vector>

namespace ks::installer {

class AppController {
public:
  [[nodiscard]] int Run(const std::vector<std::wstring>& args);

private:
  [[nodiscard]] bool IsElevatedLaunchRequested(const std::vector<std::wstring>& args) const;
  // --no-pause: never wait for a key press on the debug console (used by the generated install script).
  [[nodiscard]] bool IsNoPauseRequested(const std::vector<std::wstring>& args) const;
  [[nodiscard]] std::wstring ResolvePackagePath(const std::vector<std::wstring>& args) const;
  // Re-launches this executable with "runas", forwarding every argument (quoted) plus --elevated.
  [[nodiscard]] bool RelaunchElevated(const std::vector<std::wstring>& args, int& childExitCode, std::string& error) const;

  [[nodiscard]] static std::wstring GetExecutablePath();
  [[nodiscard]] static std::wstring GetExecutableDirectory();
  // Wraps one argument for CommandLineToArgvW: quotes it and escapes embedded quotes and their backslashes.
  [[nodiscard]] static std::wstring QuoteArgument(const std::wstring& argument);

  SetupOrchestrator orchestrator_;
};

} // namespace ks::installer
