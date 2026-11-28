// GymKioskServiceHost.exe: the Windows service that runs `node.exe src\index.mjs` (the merged
// kiosk service: fingerprint engine + turnstile relay gateway + database sync) and restarts it after
// a crash. The same executable, copied into <installDir>\hub with its own service-host.json, is the
// offline hub's web service: it keeps several php-cgi workers and Caddy running side by side.
//
// service-host.json either names one node script (node_executable + script_path) or lists
// "processes": [{name, executable, arguments[], working_directory, log_path, environment{}}].
// Each process is supervised on its own thread with its own restart backoff.

#include <Windows.h>

#include <nlohmann/json.hpp>

#include "ProductNames.h"
#include "RestartBackoff.h"

#include <cstdint>
#include <cwctype>
#include <filesystem>
#include <fstream>
#include <map>
#include <memory>
#include <mutex>
#include <string>
#include <thread>
#include <vector>

namespace {

namespace product = ks::installer::product;

// service-stdout.log is renamed to service-stdout.log.1 before a child start once it grows past this.
constexpr std::uintmax_t kHostLogRotateBytes = 10ull * 1024ull * 1024ull;

struct CaseInsensitiveLess {
  bool operator()(const std::wstring& a, const std::wstring& b) const {
    return _wcsicmp(a.c_str(), b.c_str()) < 0;
  }
};

struct ProcessSpec {
  std::wstring name{L"kiosk service"};
  std::wstring executable;
  std::vector<std::wstring> arguments;
  std::wstring workingDirectory;
  std::wstring logPath;
  std::map<std::wstring, std::wstring, CaseInsensitiveLess> environment;   // added to the host's own
};

struct HostConfig {
  std::wstring serviceName{product::kServiceNameDefault};
  std::wstring logPath;
  std::vector<ProcessSpec> processes;
};

SERVICE_STATUS_HANDLE g_statusHandle = nullptr;
SERVICE_STATUS g_status{};
HANDLE g_stopEvent = nullptr;
HostConfig g_config;
std::mutex g_logMutex;
std::mutex g_statusMutex;
// Held from creating a child's inheritable handles until they are closed, so a sibling started on
// another supervisor thread cannot inherit them (which would keep that log open and unrotatable).
std::mutex g_spawnMutex;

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

std::filesystem::path ExecutablePath() {
  std::vector<wchar_t> buffer(MAX_PATH);
  DWORD length = 0;

  while (true) {
    length = GetModuleFileNameW(nullptr, buffer.data(), static_cast<DWORD>(buffer.size()));
    if (length == 0) {
      return {};
    }

    if (length < buffer.size() - 1) {
      return std::filesystem::path(std::wstring(buffer.data(), length));
    }

    buffer.resize(buffer.size() * 2);
  }
}

std::wstring QuoteArgument(const std::wstring& value) {
  std::wstring out;
  out.reserve(value.size() + 2);
  out.push_back(L'"');

  std::size_t backslashCount = 0;
  for (const wchar_t ch : value) {
    if (ch == L'\\') {
      ++backslashCount;
      continue;
    }

    if (ch == L'"') {
      out.append(backslashCount * 2 + 1, L'\\');
      out.push_back(ch);
      backslashCount = 0;
      continue;
    }

    if (backslashCount > 0) {
      out.append(backslashCount, L'\\');
      backslashCount = 0;
    }
    out.push_back(ch);
  }

  if (backslashCount > 0) {
    out.append(backslashCount * 2, L'\\');
  }

  out.push_back(L'"');
  return out;
}

void WriteHostLog(const std::string& message) {
  if (g_config.logPath.empty()) {
    return;
  }

  const std::lock_guard<std::mutex> lock(g_logMutex);
  std::error_code ec;
  std::filesystem::create_directories(std::filesystem::path(g_config.logPath).parent_path(), ec);

  std::ofstream out(std::filesystem::path(g_config.logPath), std::ios::binary | std::ios::app);
  if (!out.is_open()) {
    return;
  }

  out << "[host] " << message << "\r\n";
}

void SetServiceStatusState(DWORD state, DWORD win32ExitCode = NO_ERROR, DWORD waitHint = 0) {
  if (g_statusHandle == nullptr) {
    return;
  }

  const std::lock_guard<std::mutex> lock(g_statusMutex);
  g_status.dwServiceType = SERVICE_WIN32_OWN_PROCESS;
  g_status.dwCurrentState = state;
  g_status.dwWin32ExitCode = win32ExitCode;
  g_status.dwWaitHint = waitHint;
  g_status.dwControlsAccepted = (state == SERVICE_RUNNING) ? (SERVICE_ACCEPT_STOP | SERVICE_ACCEPT_SHUTDOWN) : 0;

  static DWORD checkpoint = 1;
  if (state == SERVICE_START_PENDING || state == SERVICE_STOP_PENDING) {
    g_status.dwCheckPoint = checkpoint++;
  } else {
    g_status.dwCheckPoint = 0;
  }

  SetServiceStatus(g_statusHandle, &g_status);
}

bool LoadHostConfig(HostConfig& config, std::string& error) {
  const std::filesystem::path exePath = ExecutablePath();
  if (exePath.empty()) {
    error = "Unable to resolve service host executable path.";
    return false;
  }

  const std::filesystem::path exeDir = exePath.parent_path();

  // Defaults are relative to the executable's folder; the installer writes absolute paths.
  const std::wstring defaultLog = (exeDir / product::kHostStdoutLogRelative).wstring();
  const auto defaultNodeProcess = [&exeDir, &defaultLog]() {
    ProcessSpec spec;
    spec.executable = L"node.exe";
    spec.arguments = {(exeDir / product::kServiceEntryScript).wstring()};
    spec.workingDirectory = exeDir.wstring();
    spec.logPath = defaultLog;
    return spec;
  };

  config = HostConfig{};
  config.logPath = defaultLog;

  const std::string configName = WideToUtf8(product::kServiceHostConfigName);
  const std::filesystem::path configPath = exeDir / product::kServiceHostConfigName;
  std::error_code existsError;
  if (!std::filesystem::exists(configPath, existsError)) {
    config.processes.push_back(defaultNodeProcess());
    return true;
  }

  std::ifstream in(configPath, std::ios::binary);
  if (!in.is_open()) {
    error = "Unable to open " + configName + ".";
    return false;
  }

  // Empty values fall back to the defaults; relative paths resolve from the executable's folder.
  const auto resolvePath = [&exeDir](const std::wstring& value, const std::wstring& fallback) {
    if (value.empty()) {
      return fallback;
    }
    const std::filesystem::path candidate(value);
    return candidate.is_relative() ? (exeDir / candidate).wstring() : value;
  };

  try {
    const nlohmann::json payload = nlohmann::json::parse(in, nullptr, true, true);
    if (!payload.is_object()) {
      error = configName + " must contain a JSON object.";
      return false;
    }
    config.serviceName = Utf8ToWide(payload.value("service_name", WideToUtf8(product::kServiceNameDefault)));
    if (config.serviceName.empty()) {
      config.serviceName = product::kServiceNameDefault;
    }
    config.logPath = resolvePath(Utf8ToWide(payload.value("log_path", std::string())), defaultLog);

    const auto processesIt = payload.find("processes");
    if (processesIt == payload.end()) {
      // The kiosk service: one node script.
      ProcessSpec spec = defaultNodeProcess();
      const std::wstring node = Utf8ToWide(payload.value("node_executable", std::string()));
      if (!node.empty()) {
        spec.executable = node;
      }
      spec.arguments = {resolvePath(Utf8ToWide(payload.value("script_path", std::string())), spec.arguments.front())};
      spec.workingDirectory = resolvePath(Utf8ToWide(payload.value("working_directory", std::string())), spec.workingDirectory);
      spec.logPath = config.logPath;
      config.processes.push_back(std::move(spec));
      return true;
    }

    if (!processesIt->is_array() || processesIt->empty()) {
      error = configName + ": processes must be a non-empty list.";
      return false;
    }
    for (const auto& entry : *processesIt) {
      if (!entry.is_object()) {
        error = configName + ": every process must be an object.";
        return false;
      }
      ProcessSpec spec;
      spec.name = Utf8ToWide(entry.value("name", std::string("process")));
      spec.executable = Utf8ToWide(entry.value("executable", std::string()));
      if (spec.executable.empty()) {
        error = configName + ": process '" + WideToUtf8(spec.name) + "' has no executable.";
        return false;
      }
      if (const auto args = entry.find("arguments"); args != entry.end() && args->is_array()) {
        for (const auto& argument : *args) {
          if (argument.is_string()) {
            spec.arguments.push_back(Utf8ToWide(argument.get<std::string>()));
          }
        }
      }
      spec.workingDirectory = resolvePath(Utf8ToWide(entry.value("working_directory", std::string())), exeDir.wstring());
      spec.logPath = resolvePath(Utf8ToWide(entry.value("log_path", std::string())), config.logPath);
      if (const auto env = entry.find("environment"); env != entry.end() && env->is_object()) {
        for (auto it = env->begin(); it != env->end(); ++it) {
          if (it->is_string()) {
            spec.environment[Utf8ToWide(it.key())] = Utf8ToWide(it->get<std::string>());
          }
        }
      }
      config.processes.push_back(std::move(spec));
    }
  } catch (const std::exception& ex) {
    error = "Failed parsing " + configName + ": " + ex.what();
    return false;
  }

  return true;
}

// The host's own environment plus `extra`, as a sorted CREATE_UNICODE_ENVIRONMENT block. Empty when
// there is nothing to add, so the child simply inherits.
std::vector<wchar_t> BuildEnvironmentBlock(const std::map<std::wstring, std::wstring, CaseInsensitiveLess>& extra) {
  std::vector<wchar_t> block;
  if (extra.empty()) {
    return block;
  }

  std::map<std::wstring, std::wstring, CaseInsensitiveLess> merged;
  if (wchar_t* current = GetEnvironmentStringsW(); current != nullptr) {
    for (const wchar_t* entry = current; *entry != L'\0'; entry += wcslen(entry) + 1) {
      const std::wstring text(entry);
      const std::size_t equals = text.find(L'=', 1);   // "=C:=C:\..." entries start with '='
      if (equals == std::wstring::npos) {
        continue;
      }
      merged[text.substr(0, equals)] = text.substr(equals + 1);
    }
    FreeEnvironmentStringsW(current);
  }
  for (const auto& [key, value] : extra) {
    merged[key] = value;
  }

  for (const auto& [key, value] : merged) {
    block.insert(block.end(), key.begin(), key.end());
    block.push_back(L'=');
    block.insert(block.end(), value.begin(), value.end());
    block.push_back(L'\0');
  }
  block.push_back(L'\0');
  return block;
}

// Rename a log to <log>.1 when it has grown past kHostLogRotateBytes. Called before every child
// start, when that child no longer holds the file open.
void RotateLogIfNeeded(const std::wstring& path) {
  if (path.empty()) {
    return;
  }

  const std::filesystem::path logPath(path);
  std::error_code ec;
  const std::uintmax_t size = std::filesystem::file_size(logPath, ec);
  if (ec || size <= kHostLogRotateBytes) {
    return;
  }

  const std::filesystem::path rotatedPath(path + L".1");
  std::filesystem::remove(rotatedPath, ec);
  ec.clear();
  std::filesystem::rename(logPath, rotatedPath, ec);
  if (ec) {
    WriteHostLog("Log rotation failed. Windows error " + std::to_string(ec.value()));
    return;
  }

  WriteHostLog("Rotated " + std::to_string(size) + " byte log to " + WideToUtf8(rotatedPath.wstring()) + ".");
}

// Runs one child process until it exits or the stop event fires. Returns the child's exit code
// (or the Windows error when it could not be started); runMs receives how long it ran.
DWORD StartChildOnce(const ProcessSpec& spec, HANDLE stopEvent, bool& stopRequested, DWORD& runMs) {
  stopRequested = false;
  runMs = 0;

  const std::string name = WideToUtf8(spec.name);
  RotateLogIfNeeded(spec.logPath);

  SECURITY_ATTRIBUTES inheritSecurity{};
  inheritSecurity.nLength = sizeof(inheritSecurity);
  inheritSecurity.bInheritHandle = TRUE;

  std::error_code ec;
  std::filesystem::create_directories(std::filesystem::path(spec.logPath).parent_path(), ec);

  std::unique_lock<std::mutex> spawnLock(g_spawnMutex);
  HANDLE logHandle = CreateFileW(
      spec.logPath.c_str(),
      FILE_APPEND_DATA,
      FILE_SHARE_READ | FILE_SHARE_WRITE,
      &inheritSecurity,
      OPEN_ALWAYS,
      FILE_ATTRIBUTE_NORMAL,
      nullptr);

  if (logHandle == INVALID_HANDLE_VALUE) {
    const DWORD openError = GetLastError();
    WriteHostLog("Failed opening the log for " + name + ". Windows error " + std::to_string(openError));
    return openError == NO_ERROR ? ERROR_GEN_FAILURE : openError;
  }

  HANDLE nulHandle = CreateFileW(
      L"NUL",
      GENERIC_READ,
      FILE_SHARE_READ | FILE_SHARE_WRITE,
      &inheritSecurity,
      OPEN_EXISTING,
      FILE_ATTRIBUTE_NORMAL,
      nullptr);

  STARTUPINFOW startup{};
  startup.cb = sizeof(startup);
  startup.dwFlags = STARTF_USESTDHANDLES | STARTF_USESHOWWINDOW;
  startup.wShowWindow = SW_HIDE;
  startup.hStdInput = (nulHandle == INVALID_HANDLE_VALUE) ? nullptr : nulHandle;
  startup.hStdOutput = logHandle;
  startup.hStdError = logHandle;

  PROCESS_INFORMATION process{};
  std::wstring commandLine = QuoteArgument(spec.executable);
  for (const auto& argument : spec.arguments) {
    commandLine += L" " + QuoteArgument(argument);
  }
  std::vector<wchar_t> mutableCommand(commandLine.begin(), commandLine.end());
  mutableCommand.push_back(L'\0');
  std::vector<wchar_t> environment = BuildEnvironmentBlock(spec.environment);

  WriteHostLog("Starting " + name + ".");
  const ULONGLONG startedAt = GetTickCount64();
  const BOOL created = CreateProcessW(
      nullptr,
      mutableCommand.data(),
      nullptr,
      nullptr,
      TRUE,
      CREATE_NO_WINDOW | (environment.empty() ? 0 : CREATE_UNICODE_ENVIRONMENT),
      environment.empty() ? nullptr : environment.data(),
      spec.workingDirectory.empty() ? nullptr : spec.workingDirectory.c_str(),
      &startup,
      &process);
  // Read before CloseHandle can disturb the thread's last-error value.
  const DWORD createError = (created == FALSE) ? GetLastError() : NO_ERROR;

  CloseHandle(logHandle);
  if (nulHandle != INVALID_HANDLE_VALUE) {
    CloseHandle(nulHandle);
  }
  spawnLock.unlock();

  if (created == FALSE) {
    WriteHostLog("Failed starting " + name + ". Windows error " + std::to_string(createError));
    // Never report 0 here: the backoff treats exit code 0 as a healthy run.
    return createError == NO_ERROR ? ERROR_GEN_FAILURE : createError;
  }

  HANDLE waitHandles[] = {stopEvent, process.hProcess};
  const DWORD waitResult = WaitForMultipleObjects(2, waitHandles, FALSE, INFINITE);
  const ULONGLONG elapsedMs = GetTickCount64() - startedAt;
  runMs = (elapsedMs > MAXDWORD) ? MAXDWORD : static_cast<DWORD>(elapsedMs);
  DWORD childExitCode = 0;

  if (waitResult == WAIT_OBJECT_0) {
    stopRequested = true;
    WriteHostLog("Stop requested. Terminating " + name + ".");
    TerminateProcess(process.hProcess, 0);
    WaitForSingleObject(process.hProcess, 10000);
  } else if (waitResult == WAIT_OBJECT_0 + 1) {
    if (GetExitCodeProcess(process.hProcess, &childExitCode) == FALSE) {
      childExitCode = GetLastError();
    }
    WriteHostLog(name + " exited with code " + std::to_string(childExitCode) + " after " + std::to_string(runMs) + " ms.");
  } else {
    childExitCode = GetLastError();
    WriteHostLog("Unexpected wait failure. Windows error " + std::to_string(childExitCode));
    // Do not leave an orphan holding the ports while the loop starts another child.
    TerminateProcess(process.hProcess, 1);
    WaitForSingleObject(process.hProcess, 10000);
    if (childExitCode == NO_ERROR) {
      childExitCode = ERROR_GEN_FAILURE;
    }
  }

  CloseHandle(process.hThread);
  CloseHandle(process.hProcess);

  return childExitCode;
}

DWORD SuperviseUntilStopped(const ProcessSpec& spec) {
  ks::installer::RestartBackoff backoff;
  while (WaitForSingleObject(g_stopEvent, 0) != WAIT_OBJECT_0) {
    bool stopRequested = false;
    DWORD runMs = 0;
    const DWORD exitCode = StartChildOnce(spec, g_stopEvent, stopRequested, runMs);
    if (stopRequested) {
      return NO_ERROR;
    }

    const DWORD restartDelayMs = backoff.NextDelay(runMs, exitCode);
    WriteHostLog("Restarting " + WideToUtf8(spec.name) + " in " + std::to_string(restartDelayMs) + " ms.");
    if (WaitForSingleObject(g_stopEvent, restartDelayMs) == WAIT_OBJECT_0) {
      return NO_ERROR;
    }
  }

  return NO_ERROR;
}

// One supervisor per process; returns once the stop event has fired and every child is gone.
DWORD RunChildrenUntilStopped() {
  if (g_config.processes.size() == 1) {
    return SuperviseUntilStopped(g_config.processes.front());
  }

  std::vector<std::thread> supervisors;
  supervisors.reserve(g_config.processes.size());
  for (const ProcessSpec& spec : g_config.processes) {
    supervisors.emplace_back([&spec]() { (void)SuperviseUntilStopped(spec); });
  }
  for (auto& supervisor : supervisors) {
    supervisor.join();
  }
  return NO_ERROR;
}

void WINAPI ServiceControlHandler(DWORD controlCode) {
  if (controlCode == SERVICE_CONTROL_STOP || controlCode == SERVICE_CONTROL_SHUTDOWN) {
    SetServiceStatusState(SERVICE_STOP_PENDING, NO_ERROR, 10000);
    if (g_stopEvent != nullptr) {
      SetEvent(g_stopEvent);
    }
  }
}

void WINAPI ServiceMain(DWORD, LPWSTR*) {
  g_statusHandle = RegisterServiceCtrlHandlerW(g_config.serviceName.c_str(), ServiceControlHandler);
  if (g_statusHandle == nullptr) {
    return;
  }

  SetServiceStatusState(SERVICE_START_PENDING, NO_ERROR, 10000);
  g_stopEvent = CreateEventW(nullptr, TRUE, FALSE, nullptr);
  if (g_stopEvent == nullptr) {
    SetServiceStatusState(SERVICE_STOPPED, GetLastError());
    return;
  }

  SetServiceStatusState(SERVICE_RUNNING);
  const DWORD exitCode = RunChildrenUntilStopped();

  CloseHandle(g_stopEvent);
  g_stopEvent = nullptr;
  SetServiceStatusState(SERVICE_STOPPED, exitCode);
}

} // namespace

int WINAPI wWinMain(HINSTANCE, HINSTANCE, PWSTR, int) {
  std::string error;
  if (!LoadHostConfig(g_config, error)) {
    WriteHostLog(error);
    return 1;
  }

  SERVICE_TABLE_ENTRYW serviceTable[] = {
    {g_config.serviceName.data(), ServiceMain},
    {nullptr, nullptr},
  };

  if (StartServiceCtrlDispatcherW(serviceTable) == FALSE) {
    const DWORD errorCode = GetLastError();
    if (errorCode == ERROR_FAILED_SERVICE_CONTROLLER_CONNECT) {
      g_stopEvent = CreateEventW(nullptr, TRUE, FALSE, nullptr);
      if (g_stopEvent == nullptr) {
        return 1;
      }

      const DWORD childExitCode = RunChildrenUntilStopped();
      CloseHandle(g_stopEvent);
      g_stopEvent = nullptr;
      return static_cast<int>(childExitCode);
    }

    WriteHostLog("StartServiceCtrlDispatcher failed. Windows error " + std::to_string(errorCode));
    return static_cast<int>(errorCode);
  }

  return 0;
}
