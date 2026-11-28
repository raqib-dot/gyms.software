#pragma once

#include <Windows.h>

#include <string>

namespace ks::installer {

struct ProcessResult {
  DWORD exitCode{static_cast<DWORD>(-1)};
  std::string stdoutText;
  std::string stderrText;
  bool timedOut{false};
};

class ProcessController {
public:
  [[nodiscard]] bool runHidden(
      const std::wstring& executable,
      const std::wstring& arguments,
      DWORD timeoutMs,
      ProcessResult& result,
      std::string& error) const;

  [[nodiscard]] bool runElevated(
      const std::wstring& executable,
      const std::wstring& arguments,
      DWORD timeoutMs,
      ProcessResult& result,
      std::string& error) const;

  [[nodiscard]] bool runServiceMode(
      const std::wstring& executable,
      const std::wstring& arguments,
      ProcessResult& result,
      std::string& error) const;

  [[nodiscard]] bool runWithAutoHeal(
      const std::wstring& executable,
      const std::wstring& arguments,
      DWORD timeoutMs,
      ProcessResult& result,
      std::string& error) const;

  // Every later occurrence of this exact value on the debug console (command lines, captured output) is shown as ***.
  static void AddRedactedValue(std::wstring value);
  // Exact registered values first (longest first), then the case-insensitive marker pass (token=, password=, Bearer , ...).
  [[nodiscard]] static std::wstring RedactForLog(const std::wstring& text);

private:
  [[nodiscard]] bool runCreateProcessMode(
      const std::wstring& executable,
      const std::wstring& arguments,
      DWORD timeoutMs,
      DWORD creationFlags,
      bool waitForExit,
      bool captureOutput,
      ProcessResult& result,
      std::string& error) const;

  [[nodiscard]] static std::wstring BuildCommandLine(const std::wstring& executable, const std::wstring& arguments);
  [[nodiscard]] static std::string LastErrorToString(DWORD errorCode);
};

} // namespace ks::installer
