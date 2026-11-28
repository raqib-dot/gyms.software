#include "ProcessController.h"

#include "Logger.h"

#include <shellapi.h>

#include <algorithm>
#include <chrono>
#include <cstdio>
#include <cwctype>
#include <mutex>
#include <sstream>
#include <string_view>
#include <thread>
#include <utility>
#include <vector>

namespace ks::installer {

namespace {

// Value after each marker (up to whitespace, or the matching quote) is replaced with ***.
constexpr std::wstring_view kSecretMarkers[] = {
  L"cloudflared_key=",
  L"cloudflared_token=",
  L"token=",
  L"password=",
  L"passwd=",
  L"secret=",
  L"api_key=",
  L"_key=",
  L"Bearer ",
  L"-Password ",
  L"service install ",
};

constexpr std::wstring_view kMask = L"***";

std::mutex& RedactionMutex() {
  static std::mutex mutex;
  return mutex;
}

std::vector<std::wstring>& RedactedValues() {
  static std::vector<std::wstring> values;   // sorted longest first
  return values;
}

std::wstring ToLowerAscii(std::wstring_view text) {
  std::wstring lower(text);
  std::transform(lower.begin(), lower.end(), lower.begin(), [](wchar_t c) {
    return (c < 128) ? static_cast<wchar_t>(std::towlower(static_cast<wint_t>(c))) : c;
  });
  return lower;
}

std::size_t SecretValueEnd(const std::wstring& text, std::size_t start) {
  if (start >= text.size()) {
    return start;
  }
  const wchar_t quote = text[start];
  if (quote == L'"' || quote == L'\'') {
    const std::size_t close = text.find(quote, start + 1);
    return close == std::wstring::npos ? text.size() : close + 1;
  }
  const std::size_t end = text.find_first_of(L" \r\n\t", start);
  return end == std::wstring::npos ? text.size() : end;
}

void ReplaceAllExact(std::wstring& text, const std::wstring& value) {
  if (value.empty()) {
    return;
  }
  std::size_t pos = 0;
  while ((pos = text.find(value, pos)) != std::wstring::npos) {
    text.replace(pos, value.size(), kMask);
    pos += kMask.size();
  }
}

void RedactMarkers(std::wstring& text) {
  std::wstring lower = ToLowerAscii(text);
  for (const std::wstring_view marker : kSecretMarkers) {
    const std::wstring lowerMarker = ToLowerAscii(marker);
    std::size_t pos = 0;
    while ((pos = lower.find(lowerMarker, pos)) != std::wstring::npos) {
      const std::size_t start = pos + lowerMarker.size();
      const std::size_t end = SecretValueEnd(text, start);
      if (end > start && text.compare(start, end - start, kMask) != 0) {
        text.replace(start, end - start, kMask);
        lower.replace(start, end - start, kMask);
      }
      pos = start;
    }
  }
}

class ScopedHandle {
public:
  ScopedHandle() = default;
  explicit ScopedHandle(HANDLE handle) : handle_(handle) {}
  ~ScopedHandle() {
    reset();
  }

  ScopedHandle(const ScopedHandle&) = delete;
  ScopedHandle& operator=(const ScopedHandle&) = delete;

  ScopedHandle(ScopedHandle&& other) noexcept : handle_(other.handle_) {
    other.handle_ = nullptr;
  }

  ScopedHandle& operator=(ScopedHandle&& other) noexcept {
    if (this != &other) {
      reset();
      handle_ = other.handle_;
      other.handle_ = nullptr;
    }
    return *this;
  }

  void reset(HANDLE newHandle = nullptr) {
    if (handle_ != nullptr && handle_ != INVALID_HANDLE_VALUE) {
      CloseHandle(handle_);
    }
    handle_ = newHandle;
  }

  [[nodiscard]] HANDLE get() const {
    return handle_;
  }

  [[nodiscard]] HANDLE release() {
    HANDLE temp = handle_;
    handle_ = nullptr;
    return temp;
  }

private:
  HANDLE handle_{nullptr};
};

std::string ReadAllFromPipe(HANDLE readPipe) {
  std::string output;
  constexpr DWORD bufferSize = 4096;
  std::vector<char> buffer(bufferSize);

  while (true) {
    DWORD bytesRead = 0;
    const BOOL ok = ReadFile(readPipe, buffer.data(), bufferSize, &bytesRead, nullptr);
    if (ok == FALSE || bytesRead == 0) {
      break;
    }
    output.append(buffer.data(), buffer.data() + bytesRead);
  }

  return output;
}

std::wstring Utf8ToWide(const std::string& input) {
  if (input.empty()) {
    return {};
  }

  const int required = MultiByteToWideChar(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), nullptr, 0);
  if (required <= 0) {
    return {};
  }

  std::wstring out(static_cast<std::size_t>(required), L'\0');
  const int written = MultiByteToWideChar(CP_UTF8, 0, input.data(), static_cast<int>(input.size()), out.data(), required);
  if (written != required) {
    return {};
  }

  return out;
}

std::wstring UIntToWide(DWORD value) {
  wchar_t buffer[32]{};
  _snwprintf_s(buffer, _countof(buffer), _TRUNCATE, L"%lu", static_cast<unsigned long>(value));
  return std::wstring(buffer);
}

void EnsureDebugConsoleVisible() {
  static std::once_flag once;
  std::call_once(once, []() {
    if (GetConsoleWindow() == nullptr) {
      AllocConsole();
    }

    SetConsoleTitleW(L"KioskServiceInstaller Debug Process Monitor");

    // Disable Quick Edit Mode so clicking the console window doesn't freeze
    // the installer waiting for the user to press Enter to deselect.
    HANDLE hIn = GetStdHandle(STD_INPUT_HANDLE);
    if (hIn != nullptr && hIn != INVALID_HANDLE_VALUE) {
      DWORD consoleMode = 0;
      if (GetConsoleMode(hIn, &consoleMode)) {
        SetConsoleMode(hIn, consoleMode & ~ENABLE_QUICK_EDIT_MODE);
      }
    }

    FILE* stream = nullptr;
    (void)freopen_s(&stream, "CONOUT$", "w", stdout);
    (void)freopen_s(&stream, "CONOUT$", "w", stderr);
    (void)freopen_s(&stream, "CONIN$", "r", stdin);
  });
}

void DebugProcessLine(const std::wstring& line) {
  EnsureDebugConsoleVisible();

  HANDLE out = GetStdHandle(STD_OUTPUT_HANDLE);
  if (out == nullptr || out == INVALID_HANDLE_VALUE) {
    return;
  }

  const std::wstring full = ProcessController::RedactForLog(line) + L"\r\n";
  DWORD written = 0;
  (void)WriteConsoleW(out, full.c_str(), static_cast<DWORD>(full.size()), &written, nullptr);
}

void EmitCapturedStream(const std::wstring& tag, const std::string& text, const std::wstring& commandLine) {
  if (text.empty()) {
    return;
  }

  (void)commandLine;
  const std::size_t maxLines = 400;

  std::istringstream in(text);
  std::string line;
  std::size_t linesPrinted = 0;

  while (std::getline(in, line)) {
    if (!line.empty() && line.back() == '\r') {
      line.pop_back();
    }

    DebugProcessLine(L"[" + tag + L"] " + Utf8ToWide(line));
    ++linesPrinted;
    if (linesPrinted >= maxLines) {
      break;
    }
  }

  if (linesPrinted >= maxLines) {
    DebugProcessLine(L"[" + tag + L"] ... output truncated ...");
  }
}

} // namespace

void ProcessController::AddRedactedValue(std::wstring value) {
  if (value.empty()) {
    return;
  }

  std::lock_guard<std::mutex> lock(RedactionMutex());
  std::vector<std::wstring>& values = RedactedValues();
  if (std::find(values.begin(), values.end(), value) != values.end()) {
    return;
  }
  values.push_back(std::move(value));
  std::stable_sort(values.begin(), values.end(), [](const std::wstring& a, const std::wstring& b) {
    return a.size() > b.size();
  });
}

std::wstring ProcessController::RedactForLog(const std::wstring& text) {
  std::wstring out = text;
  {
    std::lock_guard<std::mutex> lock(RedactionMutex());
    for (const std::wstring& value : RedactedValues()) {
      ReplaceAllExact(out, value);
    }
  }
  RedactMarkers(out);
  return out;
}

bool ProcessController::runHidden(
    const std::wstring& executable,
    const std::wstring& arguments,
    DWORD timeoutMs,
    ProcessResult& result,
    std::string& error) const {
  DebugProcessLine(L"[START hidden] " + BuildCommandLine(executable, arguments));
  return runCreateProcessMode(executable, arguments, timeoutMs, CREATE_NO_WINDOW, true, true, result, error);
}

bool ProcessController::runElevated(
    const std::wstring& executable,
    const std::wstring& arguments,
    DWORD timeoutMs,
    ProcessResult& result,
    std::string& error) const {
  DebugProcessLine(L"[START elevated] " + BuildCommandLine(executable, arguments));

  SHELLEXECUTEINFOW shellInfo{};
  shellInfo.cbSize = sizeof(shellInfo);
  shellInfo.fMask = SEE_MASK_NOCLOSEPROCESS;
  shellInfo.hwnd = nullptr;
  shellInfo.lpVerb = L"runas";
  shellInfo.lpFile = executable.c_str();
  shellInfo.lpParameters = arguments.c_str();
  shellInfo.nShow = SW_HIDE;

  if (ShellExecuteExW(&shellInfo) == FALSE || shellInfo.hProcess == nullptr) {
    error = "ShellExecuteExW failed: " + LastErrorToString(GetLastError());
    DebugProcessLine(L"[FAIL elevated] " + BuildCommandLine(executable, arguments) + L" :: " + Utf8ToWide(error));
    return false;
  }

  ScopedHandle process(shellInfo.hProcess);

  const DWORD wait = WaitForSingleObject(process.get(), timeoutMs);
  if (wait == WAIT_TIMEOUT) {
    result.timedOut = true;
    TerminateProcess(process.get(), 0xDEAD);
    error = "Elevated process timed out.";
    DebugProcessLine(L"[TIMEOUT elevated] " + BuildCommandLine(executable, arguments));
    return false;
  }

  DWORD exitCode = 0;
  if (GetExitCodeProcess(process.get(), &exitCode) == FALSE) {
    error = "GetExitCodeProcess failed: " + LastErrorToString(GetLastError());
    DebugProcessLine(L"[FAIL elevated] " + BuildCommandLine(executable, arguments) + L" :: " + Utf8ToWide(error));
    return false;
  }

  result.exitCode = exitCode;
  DebugProcessLine(L"[EXIT elevated] code=" + UIntToWide(result.exitCode) + L" :: " + BuildCommandLine(executable, arguments));
  return true;
}

bool ProcessController::runServiceMode(
    const std::wstring& executable,
    const std::wstring& arguments,
    ProcessResult& result,
    std::string& error) const {
  DebugProcessLine(L"[START service] " + BuildCommandLine(executable, arguments));
  return runCreateProcessMode(
      executable,
      arguments,
      0,
      DETACHED_PROCESS | CREATE_NEW_PROCESS_GROUP | CREATE_NO_WINDOW,
      false,
      false,
      result,
      error);
}

bool ProcessController::runWithAutoHeal(
    const std::wstring& executable,
    const std::wstring& arguments,
    DWORD timeoutMs,
    ProcessResult& result,
    std::string& error) const {
  constexpr int maxAttempts = 3;

  for (int attempt = 1; attempt <= maxAttempts; ++attempt) {
    DebugProcessLine(L"[AUTOHEAL attempt " + UIntToWide(static_cast<DWORD>(attempt)) + L"] " + BuildCommandLine(executable, arguments));
    ProcessResult current{};
    std::string attemptError;

    const bool useElevation = (attempt == maxAttempts);
    const bool started = useElevation
        ? runElevated(executable, arguments, timeoutMs, current, attemptError)
        : runHidden(executable, arguments, timeoutMs, current, attemptError);

    if (started && current.exitCode == 0 && !current.timedOut) {
      result = std::move(current);
      return true;
    }

    std::string logLine = "Auto-heal attempt " + std::to_string(attempt) + " failed.";
    if (!attemptError.empty()) {
      logLine += " error=" + attemptError;
    }
    if (current.exitCode != static_cast<DWORD>(-1)) {
      logLine += " exit=" + std::to_string(current.exitCode);
    }
    Logger::Instance().Warn(logLine);
    DebugProcessLine(L"[AUTOHEAL fail] " + Utf8ToWide(logLine));

    result = std::move(current);

    if (attempt < maxAttempts) {
      const int backoffMs = 1000 * (1 << (attempt - 1));
      std::this_thread::sleep_for(std::chrono::milliseconds(backoffMs));
    }
  }

  if (result.timedOut) {
    error = "runWithAutoHeal exhausted retries due to timeout.";
  } else if (result.exitCode != static_cast<DWORD>(-1)) {
    error = "runWithAutoHeal exhausted retries; last exit code=" + std::to_string(result.exitCode);
  } else {
    error = "runWithAutoHeal exhausted retries.";
  }

  return false;
}

bool ProcessController::runCreateProcessMode(
    const std::wstring& executable,
    const std::wstring& arguments,
    DWORD timeoutMs,
    DWORD creationFlags,
    bool waitForExit,
    bool captureOutput,
    ProcessResult& result,
    std::string& error) const {
  const std::wstring commandLine = BuildCommandLine(executable, arguments);
  DebugProcessLine(L"[SPAWN] " + commandLine);

  SECURITY_ATTRIBUTES sa{};
  sa.nLength = sizeof(sa);
  sa.lpSecurityDescriptor = nullptr;
  sa.bInheritHandle = TRUE;

  ScopedHandle stdoutRead;
  ScopedHandle stdoutWrite;
  ScopedHandle stderrRead;
  ScopedHandle stderrWrite;

  if (captureOutput) {
    HANDLE readHandle = nullptr;
    HANDLE writeHandle = nullptr;
    if (CreatePipe(&readHandle, &writeHandle, &sa, 0) == FALSE) {
      error = "CreatePipe(stdout) failed: " + LastErrorToString(GetLastError());
      return false;
    }
    stdoutRead.reset(readHandle);
    stdoutWrite.reset(writeHandle);

    if (SetHandleInformation(stdoutRead.get(), HANDLE_FLAG_INHERIT, 0) == FALSE) {
      error = "SetHandleInformation(stdoutRead) failed: " + LastErrorToString(GetLastError());
      return false;
    }

    readHandle = nullptr;
    writeHandle = nullptr;
    if (CreatePipe(&readHandle, &writeHandle, &sa, 0) == FALSE) {
      error = "CreatePipe(stderr) failed: " + LastErrorToString(GetLastError());
      return false;
    }
    stderrRead.reset(readHandle);
    stderrWrite.reset(writeHandle);

    if (SetHandleInformation(stderrRead.get(), HANDLE_FLAG_INHERIT, 0) == FALSE) {
      error = "SetHandleInformation(stderrRead) failed: " + LastErrorToString(GetLastError());
      return false;
    }
  }

  STARTUPINFOW startup{};
  startup.cb = sizeof(startup);
  startup.dwFlags = STARTF_USESHOWWINDOW;
  startup.wShowWindow = SW_HIDE;

  if (captureOutput) {
    startup.dwFlags |= STARTF_USESTDHANDLES;
    startup.hStdInput = GetStdHandle(STD_INPUT_HANDLE);
    startup.hStdOutput = stdoutWrite.get();
    startup.hStdError = stderrWrite.get();
  }

  PROCESS_INFORMATION process{};

  std::wstring cmdLine = commandLine;
  std::vector<wchar_t> mutableCmd(cmdLine.begin(), cmdLine.end());
  mutableCmd.push_back(L'\0');

  const BOOL created = CreateProcessW(
      nullptr,
      mutableCmd.data(),
      nullptr,
      nullptr,
      captureOutput ? TRUE : FALSE,
      creationFlags,
      nullptr,
      nullptr,
      &startup,
      &process);

  if (captureOutput) {
    stdoutWrite.reset();
    stderrWrite.reset();
  }

  if (created == FALSE) {
    error = "CreateProcessW failed: " + LastErrorToString(GetLastError());
    DebugProcessLine(L"[SPAWN FAIL] " + commandLine + L" :: " + Utf8ToWide(error));
    return false;
  }

  ScopedHandle processHandle(process.hProcess);
  ScopedHandle threadHandle(process.hThread);

  if (!waitForExit) {
    result.exitCode = 0;
    DebugProcessLine(L"[DETACHED] " + commandLine);
    return true;
  }

  std::string capturedStdout;
  std::string capturedStderr;

  std::thread outReader;
  std::thread errReader;
  if (captureOutput) {
    outReader = std::thread([&]() { capturedStdout = ReadAllFromPipe(stdoutRead.get()); });
    errReader = std::thread([&]() { capturedStderr = ReadAllFromPipe(stderrRead.get()); });
  }

  const DWORD waitResult = WaitForSingleObject(processHandle.get(), timeoutMs);
  if (waitResult == WAIT_TIMEOUT) {
    result.timedOut = true;
    TerminateProcess(processHandle.get(), 0xDEAD);
    WaitForSingleObject(processHandle.get(), 2000);
  }

  if (GetExitCodeProcess(processHandle.get(), &result.exitCode) == FALSE) {
    result.exitCode = static_cast<DWORD>(-1);
  }

  if (captureOutput) {
    stdoutRead.reset();
    stderrRead.reset();

    if (outReader.joinable()) {
      outReader.join();
    }
    if (errReader.joinable()) {
      errReader.join();
    }

    result.stdoutText = std::move(capturedStdout);
    result.stderrText = std::move(capturedStderr);
    EmitCapturedStream(L"STDOUT", result.stdoutText, commandLine);
    EmitCapturedStream(L"STDERR", result.stderrText, commandLine);
  }

  if (result.timedOut) {
    error = "Process execution timed out.";
    DebugProcessLine(L"[TIMEOUT] " + commandLine);
    return false;
  }

  DebugProcessLine(L"[EXIT] code=" + UIntToWide(result.exitCode) + L" :: " + commandLine);

  return true;
}

std::wstring ProcessController::BuildCommandLine(const std::wstring& executable, const std::wstring& arguments) {
  std::wstring cmd = L"\"" + executable + L"\"";
  if (!arguments.empty()) {
    cmd.push_back(L' ');
    cmd.append(arguments);
  }
  return cmd;
}

std::string ProcessController::LastErrorToString(DWORD errorCode) {
  LPWSTR buffer = nullptr;
  const DWORD flags = FORMAT_MESSAGE_ALLOCATE_BUFFER | FORMAT_MESSAGE_FROM_SYSTEM | FORMAT_MESSAGE_IGNORE_INSERTS;
  const DWORD len = FormatMessageW(flags, nullptr, errorCode, MAKELANGID(LANG_NEUTRAL, SUBLANG_DEFAULT), reinterpret_cast<LPWSTR>(&buffer), 0, nullptr);

  if (len == 0 || buffer == nullptr) {
    return "Windows error " + std::to_string(errorCode);
  }

  std::wstring wide(buffer, len);
  LocalFree(buffer);

  const int required = WideCharToMultiByte(CP_UTF8, 0, wide.c_str(), static_cast<int>(wide.size()), nullptr, 0, nullptr, nullptr);
  if (required <= 0) {
    return "Windows error " + std::to_string(errorCode);
  }

  std::string out(static_cast<std::size_t>(required), '\0');
  const int written = WideCharToMultiByte(CP_UTF8, 0, wide.c_str(), static_cast<int>(wide.size()), out.data(), required, nullptr, nullptr);
  if (written <= 0) {
    return "Windows error " + std::to_string(errorCode);
  }

  return out;
}

} // namespace ks::installer
