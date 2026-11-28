#include "AppController.h"

#include "Logger.h"
#include "ProductNames.h"
#include "SystemDetector.h"

#include <Windows.h>
#include <conio.h>
#include <shellapi.h>

#include <algorithm>
#include <cstdio>
#include <filesystem>
#include <iterator>
#include <mutex>

namespace ks::installer {

namespace {

constexpr wchar_t kElevatedFlag[] = L"--elevated";
constexpr wchar_t kNoPauseFlag[] = L"--no-pause";
constexpr wchar_t kPackageFlag[] = L"--package";

void EnsureDebugConsoleVisible() {
  static std::once_flag once;
  std::call_once(once, []() {
    if (GetConsoleWindow() == nullptr) {
      AllocConsole();
    }

    SetConsoleTitleW(product::kEventSourceName);

    FILE* stream = nullptr;
    (void)freopen_s(&stream, "CONOUT$", "w", stdout);
    (void)freopen_s(&stream, "CONOUT$", "w", stderr);
    (void)freopen_s(&stream, "CONIN$", "r", stdin);
  });
}

void WriteConsoleLine(const std::wstring& text) {
  EnsureDebugConsoleVisible();
  HANDLE out = GetStdHandle(STD_OUTPUT_HANDLE);
  if (out == nullptr || out == INVALID_HANDLE_VALUE) {
    return;
  }

  const std::wstring line = text + L"\r\n";
  DWORD written = 0;
  (void)WriteConsoleW(out, line.c_str(), static_cast<DWORD>(line.size()), &written, nullptr);
}

void WaitForDebugCloseKey(bool noPause) {
  if (noPause) {
    WriteConsoleLine(L"[DEBUG] Installer finished.");
    return;
  }
  WriteConsoleLine(L"[DEBUG] Installer finished. Press any key to close this window.");
  (void)_getwch();
}

} // namespace

int AppController::Run(const std::vector<std::wstring>& args) {
  EnsureDebugConsoleVisible();

  const bool noPause = IsNoPauseRequested(args);
  int exitCode = 1;

  // The unelevated launcher instance only forwards to the UAC prompt; it must not need write access to
  // %ProgramData%\KioskServiceInstaller\install.log (owned by Administrators once installed), so only
  // the elevated instance opens the log.
  const bool elevatedLaunchRequested = IsElevatedLaunchRequested(args);
  SystemDetector detector;
  const bool isAdmin = detector.isAdmin();
  if (!isAdmin && !elevatedLaunchRequested) {
    int elevatedExitCode = 1;
    std::string elevateError;
    if (!RelaunchElevated(args, elevatedExitCode, elevateError)) {
      WriteConsoleLine(L"[ERROR] Elevation fallback failed: " + std::wstring(elevateError.begin(), elevateError.end()));
      WaitForDebugCloseKey(noPause);
      return exitCode;
    }
    WaitForDebugCloseKey(noPause);
    return elevatedExitCode;
  }

  if (!Logger::Instance().Initialize()) {
    WriteConsoleLine(L"[ERROR] Failed to initialize installer logging.");
    WaitForDebugCloseKey(noPause);
    return exitCode;
  }

  const std::wstring packagePath = ResolvePackagePath(args);
  std::string error;
  if (!orchestrator_.Execute(packagePath, error)) {
    Logger::Instance().Error("Installation failed: " + error);
    WriteConsoleLine(L"[ERROR] Installation failed.");
    WaitForDebugCloseKey(noPause);
    return exitCode;
  }

  Logger::Instance().Info("Installer completed successfully.");
  exitCode = 0;
  WaitForDebugCloseKey(noPause);
  return exitCode;
}

bool AppController::IsElevatedLaunchRequested(const std::vector<std::wstring>& args) const {
  return std::find(args.begin(), args.end(), kElevatedFlag) != args.end();
}

bool AppController::IsNoPauseRequested(const std::vector<std::wstring>& args) const {
  return std::find(args.begin(), args.end(), kNoPauseFlag) != args.end();
}

std::wstring AppController::ResolvePackagePath(const std::vector<std::wstring>& args) const {
  for (std::size_t i = 0; i < args.size(); ++i) {
    if (args[i] == kPackageFlag && (i + 1) < args.size()) {
      return args[i + 1];
    }
  }

  return (std::filesystem::path(GetExecutableDirectory()) / L"config.pkg").wstring();
}

bool AppController::RelaunchElevated(const std::vector<std::wstring>& args, int& childExitCode, std::string& error) const {
  std::wstring params;
  for (std::size_t i = 1; i < args.size(); ++i) {
    if (args[i] == kElevatedFlag) {
      continue;   // appended once below
    }
    if (!params.empty()) {
      params.push_back(L' ');
    }
    params += QuoteArgument(args[i]);
  }

  if (!params.empty()) {
    params.push_back(L' ');
  }
  params += kElevatedFlag;

  const std::wstring executable = GetExecutablePath();

  SHELLEXECUTEINFOW sei{};
  sei.cbSize = sizeof(sei);
  sei.fMask = SEE_MASK_NOCLOSEPROCESS;
  sei.lpVerb = L"runas";
  sei.lpFile = executable.c_str();
  sei.lpParameters = params.c_str();
  sei.nShow = SW_SHOWNORMAL;

  if (ShellExecuteExW(&sei) == FALSE || sei.hProcess == nullptr) {
    error = "ShellExecuteExW(runas) failed.";
    return false;
  }

  const DWORD waitResult = WaitForSingleObject(sei.hProcess, INFINITE);
  if (waitResult != WAIT_OBJECT_0) {
    CloseHandle(sei.hProcess);
    error = "WaitForSingleObject failed for elevated process.";
    return false;
  }

  DWORD exitCode = 1;
  if (GetExitCodeProcess(sei.hProcess, &exitCode) == FALSE) {
    CloseHandle(sei.hProcess);
    error = "GetExitCodeProcess failed for elevated process.";
    return false;
  }

  CloseHandle(sei.hProcess);
  childExitCode = static_cast<int>(exitCode);
  return true;
}

std::wstring AppController::GetExecutablePath() {
  wchar_t buffer[MAX_PATH]{};
  const DWORD len = GetModuleFileNameW(nullptr, buffer, static_cast<DWORD>(std::size(buffer)));
  if (len == 0 || len >= std::size(buffer)) {
    return L"";
  }
  return std::wstring(buffer, len);
}

std::wstring AppController::GetExecutableDirectory() {
  return std::filesystem::path(GetExecutablePath()).parent_path().wstring();
}

std::wstring AppController::QuoteArgument(const std::wstring& argument) {
  // CommandLineToArgvW rules: backslashes are literal unless they precede a double quote, in which case
  // they are doubled and the quote itself is escaped as \".
  std::wstring out = L"\"";
  std::size_t pendingBackslashes = 0;
  for (const wchar_t ch : argument) {
    if (ch == L'\\') {
      ++pendingBackslashes;
      continue;
    }
    if (ch == L'"') {
      out.append(pendingBackslashes * 2 + 1, L'\\');
      pendingBackslashes = 0;
      out.push_back(L'"');
      continue;
    }
    out.append(pendingBackslashes, L'\\');
    pendingBackslashes = 0;
    out.push_back(ch);
  }
  out.append(pendingBackslashes * 2, L'\\');
  out.push_back(L'"');
  return out;
}

} // namespace ks::installer
