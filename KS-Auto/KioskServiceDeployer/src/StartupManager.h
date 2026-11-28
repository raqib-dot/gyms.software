#pragma once

#include <string>

namespace ks::installer {

// Registers the tray controller to start at user logon: a Task Scheduler logon task first, a
// HKCU Run value as the fallback. The action's working directory is the folder of the first
// quoted .bat path in `arguments` when there is one.
class StartupManager {
public:
  [[nodiscard]] bool CreateLogonTask(
      const std::wstring& taskName,
      const std::wstring& executable,
      const std::wstring& arguments,
      std::string& error) const;

  [[nodiscard]] bool DeleteTask(const std::wstring& taskName, std::string& error) const;

  [[nodiscard]] bool UpdateTask(
      const std::wstring& taskName,
      const std::wstring& executable,
      const std::wstring& arguments,
      std::string& error) const;

  [[nodiscard]] bool CreateRegistryRunFallback(
      const std::wstring& valueName,
      const std::wstring& executable,
      const std::wstring& arguments,
      std::string& error) const;

  [[nodiscard]] bool DeleteRegistryRunFallback(const std::wstring& valueName, std::string& error) const;
};

} // namespace ks::installer
