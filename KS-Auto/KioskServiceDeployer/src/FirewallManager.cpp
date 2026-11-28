#include "FirewallManager.h"

#include <Windows.h>

#include <string>

namespace ks::installer {

namespace {

constexpr wchar_t kNetshExecutable[] = L"netsh.exe";
constexpr DWORD kQueryTimeoutMs = 15000;
constexpr DWORD kChangeTimeoutMs = 30000;
constexpr char kNoRulesMatchMarker[] = "No rules match";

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

std::wstring QuotedName(const std::wstring& displayName) {
  return L"name=\"" + displayName + L"\"";
}

bool MentionsNoRulesMatch(const ProcessResult& result) {
  return result.stdoutText.find(kNoRulesMatchMarker) != std::string::npos
      || result.stderrText.find(kNoRulesMatchMarker) != std::string::npos;
}

std::string ProcessOutputForError(const ProcessResult& result) {
  std::string text = result.stderrText.empty() ? result.stdoutText : result.stderrText;
  while (!text.empty() && (text.back() == '\r' || text.back() == '\n' || text.back() == ' ')) {
    text.pop_back();
  }
  return text;
}

} // namespace

bool FirewallManager::RuleExists(const std::wstring& displayName, bool& exists, std::string& error) const {
  exists = false;
  error.clear();

  ProcessResult result{};
  std::string runError;
  if (!processController_.runHidden(
          kNetshExecutable,
          L"advfirewall firewall show rule " + QuotedName(displayName),
          kQueryTimeoutMs,
          result,
          runError)) {
    error = "Failed querying firewall rule '" + WideToUtf8(displayName) + "': " + runError;
    return false;
  }

  exists = (result.exitCode == 0) && !MentionsNoRulesMatch(result);
  return true;
}

bool FirewallManager::EnsureInboundTcpRule(const std::wstring& displayName, int port, bool& created, std::string& error) const {
  created = false;
  error.clear();

  if (port < 1 || port > 65535) {
    error = "Firewall rule '" + WideToUtf8(displayName) + "' has an invalid port " + std::to_string(port) + ".";
    return false;
  }

  bool exists = false;
  if (!RuleExists(displayName, exists, error)) {
    return false;
  }

  const std::wstring portText = std::to_wstring(port);
  std::wstring arguments;
  if (exists) {
    arguments = L"advfirewall firewall set rule " + QuotedName(displayName) + L" new localport=" + portText;
  } else {
    arguments = L"advfirewall firewall add rule " + QuotedName(displayName)
        + L" dir=in action=allow protocol=TCP localport=" + portText + L" profile=any";
  }

  ProcessResult result{};
  std::string runError;
  if (!processController_.runWithAutoHeal(kNetshExecutable, arguments, kChangeTimeoutMs, result, runError)) {
    error = std::string(exists ? "netsh set rule" : "netsh add rule") + " failed for '" + WideToUtf8(displayName) + "': " + runError;
    return false;
  }

  if (result.exitCode != 0) {
    error = std::string(exists ? "netsh set rule" : "netsh add rule") + " failed for '" + WideToUtf8(displayName)
        + "' with exit code " + std::to_string(result.exitCode);
    const std::string output = ProcessOutputForError(result);
    if (!output.empty()) {
      error += ": " + output;
    }
    return false;
  }

  created = !exists;
  return true;
}

bool FirewallManager::DeleteRule(const std::wstring& displayName, std::string& error) const {
  error.clear();

  ProcessResult result{};
  std::string runError;
  if (!processController_.runHidden(
          kNetshExecutable,
          L"advfirewall firewall delete rule " + QuotedName(displayName),
          kChangeTimeoutMs,
          result,
          runError)) {
    error = "Failed deleting firewall rule '" + WideToUtf8(displayName) + "': " + runError;
    return false;
  }

  if (result.exitCode == 0 || MentionsNoRulesMatch(result)) {
    return true;
  }

  error = "netsh delete rule failed for '" + WideToUtf8(displayName) + "' with exit code " + std::to_string(result.exitCode);
  const std::string output = ProcessOutputForError(result);
  if (!output.empty()) {
    error += ": " + output;
  }
  return false;
}

} // namespace ks::installer
