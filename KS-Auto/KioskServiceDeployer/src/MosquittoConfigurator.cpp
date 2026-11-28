#include "MosquittoConfigurator.h"

#include "Logger.h"
#include "ProductNames.h"

#include <Windows.h>

#include <chrono>
#include <ctime>
#include <fstream>
#include <iterator>
#include <string>
#include <thread>
#include <vector>

namespace ks::installer {

namespace {

constexpr wchar_t kConfFileName[] = L"mosquitto.conf";
constexpr wchar_t kPasswdFileName[] = L"gym_relay.passwd";
constexpr wchar_t kPasswdExecutable[] = L"mosquitto_passwd.exe";
constexpr wchar_t kBrokerExecutable[] = L"mosquitto.exe";
constexpr DWORD kToolTimeoutMs = 30000;
constexpr int kServicePollAttempts = 30;
constexpr int kServicePollIntervalMs = 500;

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

std::wstring QuotePath(const std::wstring& path) {
  return L"\"" + path + L"\"";
}

std::wstring WithoutTrailingSeparator(std::wstring path) {
  while (path.size() > 1 && (path.back() == L'\\' || path.back() == L'/')) {
    path.pop_back();
  }
  return path;
}

std::string BackupTimestamp() {
  const auto now = std::chrono::system_clock::now();
  const auto tt = std::chrono::system_clock::to_time_t(now);
  std::tm tm{};
  localtime_s(&tm, &tt);

  char buffer[32]{};
  std::strftime(buffer, sizeof(buffer), "%Y%m%d-%H%M%S", &tm);
  return std::string(buffer);
}

std::string TrimmedOutput(const ProcessResult& result) {
  std::string text = result.stderrText.empty() ? result.stdoutText : result.stderrText;
  while (!text.empty() && (text.back() == '\r' || text.back() == '\n' || text.back() == ' ')) {
    text.pop_back();
  }
  return text;
}

bool IsBlankLine(const std::string& text, std::size_t lineStart, std::size_t lineEnd) {
  for (std::size_t i = lineStart; i < lineEnd; ++i) {
    const char ch = text[i];
    if (ch != ' ' && ch != '\t' && ch != '\r') {
      return false;
    }
  }
  return true;
}

// Position of the marker when it stands alone on a line (start of text or after '\n'),
// std::string::npos otherwise.
std::size_t FindMarkerLine(const std::string& conf) {
  const std::string marker(kMosquittoListenerMarker);
  std::size_t search = 0;
  while (search <= conf.size()) {
    const std::size_t position = conf.find(marker, search);
    if (position == std::string::npos) {
      return std::string::npos;
    }

    const bool atLineStart = position == 0 || conf[position - 1] == '\n';
    const std::size_t afterMarker = position + marker.size();
    const bool lineEndsAfterMarker = afterMarker >= conf.size()
        || conf[afterMarker] == '\n'
        || conf[afterMarker] == '\r';
    if (atLineStart && lineEndsAfterMarker) {
      return position;
    }

    search = position + 1;
  }
  return std::string::npos;
}

class ServiceHandle {
public:
  explicit ServiceHandle(SC_HANDLE handle) : handle_(handle) {}
  ~ServiceHandle() {
    if (handle_ != nullptr) {
      CloseServiceHandle(handle_);
    }
  }

  ServiceHandle(const ServiceHandle&) = delete;
  ServiceHandle& operator=(const ServiceHandle&) = delete;

  [[nodiscard]] SC_HANDLE get() const { return handle_; }
  [[nodiscard]] bool valid() const { return handle_ != nullptr; }

private:
  SC_HANDLE handle_{nullptr};
};

bool WaitForServiceState(SC_HANDLE service, DWORD desiredState) {
  for (int attempt = 0; attempt < kServicePollAttempts; ++attempt) {
    SERVICE_STATUS status{};
    if (QueryServiceStatus(service, &status) == FALSE) {
      return false;
    }
    if (status.dwCurrentState == desiredState) {
      return true;
    }
    std::this_thread::sleep_for(std::chrono::milliseconds(kServicePollIntervalMs));
  }
  return false;
}

} // namespace

std::string MosquittoConfigurator::BuildListenerBlock(const MosquittoOptions& options) {
  const std::string directory = WideToUtf8(WithoutTrailingSeparator(options.installDir));
  const std::string bindAddress = options.bindAddress.empty() ? std::string("0.0.0.0") : options.bindAddress;

  std::string block;
  block += kMosquittoListenerMarker;
  block += "\n";
  block += "# Written by KioskServiceInstaller for the turnstile relay gateway.\n";
  block += "listener " + std::to_string(options.port) + " " + bindAddress + "\n";
  block += "socket_domain ipv4\n";
  block += "allow_anonymous false\n";
  block += "password_file " + directory + "\\gym_relay.passwd\n";
  block += "persistence true\n";
  block += "log_dest file " + directory + "\\mosquitto.log\n";
  block += "log_type error\n";
  block += "log_type warning\n";
  block += "log_type notice\n";
  block += "log_type information\n";
  block += "connection_messages true\n";
  return block;
}

std::string MosquittoConfigurator::UpsertListenerBlock(const std::string& conf, const std::string& block) {
  const std::size_t markerPosition = FindMarkerLine(conf);
  if (markerPosition == std::string::npos) {
    if (conf.empty()) {
      return block;
    }
    std::string appended = conf;
    if (appended.back() != '\n') {
      appended += "\n";
    }
    appended += "\n";
    appended += block;
    return appended;
  }

  // Skip the marker line itself, then every non-blank line that follows it.
  std::size_t lineStart = conf.find('\n', markerPosition);
  lineStart = (lineStart == std::string::npos) ? conf.size() : lineStart + 1;

  std::size_t blockEnd = conf.size();
  while (lineStart < conf.size()) {
    std::size_t lineEnd = conf.find('\n', lineStart);
    const bool lastLine = lineEnd == std::string::npos;
    if (lastLine) {
      lineEnd = conf.size();
    }

    if (IsBlankLine(conf, lineStart, lineEnd)) {
      blockEnd = lineStart;
      break;
    }

    lineStart = lastLine ? conf.size() : lineEnd + 1;
  }

  std::string result = conf.substr(0, markerPosition);
  result += block;
  result += conf.substr(blockEnd);
  return result;
}

bool MosquittoConfigurator::ResolveInstallDirectory(const MosquittoOptions& options, std::filesystem::path& directoryOut) {
  std::vector<std::filesystem::path> candidates;
  if (!options.installDir.empty()) {
    candidates.emplace_back(WithoutTrailingSeparator(options.installDir));
  }
  candidates.emplace_back(L"C:\\Program Files\\mosquitto");
  candidates.emplace_back(L"C:\\Program Files\\Mosquitto");

  for (const auto& candidate : candidates) {
    std::error_code ec;
    if (std::filesystem::exists(candidate / kConfFileName, ec) && !ec) {
      directoryOut = candidate;
      return true;
    }
  }

  return false;
}

bool MosquittoConfigurator::Apply(const MosquittoOptions& options, FirewallManager& firewall, std::string& error) const {
  error.clear();

  const std::wstring configuredDir = WithoutTrailingSeparator(
      options.installDir.empty() ? std::wstring(L"C:\\Program Files\\mosquitto") : options.installDir);
  const std::string notInstalled = "Mosquitto is not installed at " + WideToUtf8(configuredDir)
      + ". Enable components.relay.mosquitto.install_via_choco or install it first.";

  std::filesystem::path directory;
  if (!ResolveInstallDirectory(options, directory)) {
    error = notInstalled;
    return false;
  }

  const std::filesystem::path confPath = directory / kConfFileName;
  const std::filesystem::path passwdPath = directory / kPasswdFileName;
  const std::filesystem::path passwdExe = directory / kPasswdExecutable;
  const std::filesystem::path brokerExe = directory / kBrokerExecutable;

  std::error_code ec;
  if (!std::filesystem::exists(passwdExe, ec) || !std::filesystem::exists(brokerExe, ec)) {
    error = notInstalled;
    return false;
  }

  if (options.username.empty() || options.password.empty()) {
    error = "MQTT_USERNAME and MQTT_PASSWORD are required to configure the Mosquitto listener.";
    return false;
  }

  if (options.port < 1 || options.port > 65535) {
    error = "MQTT_PORT must be between 1 and 65535 to configure the Mosquitto listener.";
    return false;
  }

  MosquittoOptions effective = options;
  effective.installDir = directory.wstring();

  Logger::Instance().Info("Configuring Mosquitto in: " + WideToUtf8(directory.wstring()));

  const std::filesystem::path backupPath = directory / (L"mosquitto.conf.backup-" + Utf8ToWide(BackupTimestamp()));
  std::filesystem::copy_file(confPath, backupPath, std::filesystem::copy_options::overwrite_existing, ec);
  if (ec) {
    error = "Failed backing up mosquitto.conf: " + ec.message();
    return false;
  }
  Logger::Instance().Info("Backed up mosquitto.conf to: " + WideToUtf8(backupPath.wstring()));

  // The password travels on a command line; keep it out of the debug console and the log.
  ProcessController::AddRedactedValue(Utf8ToWide(options.password));
  Logger::Instance().AddRedactedValue(options.password);

  {
    ProcessResult result{};
    std::string runError;
    const std::wstring arguments = L"-b -c " + QuotePath(passwdPath.wstring())
        + L" " + QuotePath(Utf8ToWide(options.username))
        + L" " + QuotePath(Utf8ToWide(options.password));
    if (!processController_.runHidden(passwdExe.wstring(), arguments, kToolTimeoutMs, result, runError)) {
      error = "mosquitto_passwd.exe failed to run: " + runError;
      return false;
    }
    if (result.exitCode != 0) {
      error = "mosquitto_passwd.exe failed with exit code " + std::to_string(result.exitCode);
      const std::string output = TrimmedOutput(result);
      if (!output.empty()) {
        error += ": " + output;
      }
      return false;
    }
  }

  if (!fileManager_.SetSecureACL(passwdPath.wstring(), error)) {
    return false;
  }

  std::string conf;
  {
    std::ifstream in(confPath, std::ios::binary);
    if (!in.is_open()) {
      error = "Failed reading mosquitto.conf at " + WideToUtf8(confPath.wstring()) + ".";
      return false;
    }
    conf.assign((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
  }

  const std::string updated = UpsertListenerBlock(conf, BuildListenerBlock(effective));
  if (updated != conf) {
    if (!fileManager_.WriteUTF8File(confPath.wstring(), updated, false, error)) {
      return false;
    }
    Logger::Instance().Info("Wrote the Gyms Software listener block to mosquitto.conf.");
  } else {
    Logger::Instance().Info("mosquitto.conf already contains the current listener block.");
  }

  {
    ProcessResult result{};
    std::string runError;
    const std::wstring arguments = L"-c " + QuotePath(confPath.wstring()) + L" --test-config";
    if (!processController_.runHidden(brokerExe.wstring(), arguments, kToolTimeoutMs, result, runError)) {
      error = "mosquitto.exe --test-config failed to run: " + runError;
      return false;
    }
    if (result.exitCode != 0) {
      error = "Mosquitto rejected the configuration: " + TrimmedOutput(result);
      return false;
    }
  }

  if (options.firewallRule) {
    const std::wstring ruleName = L"Mosquitto MQTT " + std::to_wstring(options.port);
    bool created = false;
    std::string firewallError;
    if (!firewall.EnsureInboundTcpRule(ruleName, options.port, created, firewallError)) {
      error = "Failed creating firewall rule '" + WideToUtf8(ruleName) + "': " + firewallError;
      return false;
    }
    Logger::Instance().Info(created
        ? "Created firewall rule '" + WideToUtf8(ruleName) + "'."
        : "Firewall rule '" + WideToUtf8(ruleName) + "' already present.");
  }

  if (!RestartBrokerService(error)) {
    return false;
  }

  Logger::Instance().Info("Mosquitto listener configured on " + effective.bindAddress + ":" + std::to_string(options.port) + ".");
  return true;
}

bool MosquittoConfigurator::RestartBrokerService(std::string& error) const {
  ServiceHandle manager(OpenSCManagerW(nullptr, nullptr, SC_MANAGER_CONNECT));
  if (!manager.valid()) {
    error = "Failed opening the service control manager (error " + std::to_string(GetLastError()) + ").";
    return false;
  }

  ServiceHandle service(OpenServiceW(manager.get(), product::kMosquittoServiceName, SERVICE_STOP | SERVICE_START | SERVICE_QUERY_STATUS));
  if (!service.valid()) {
    error = "Windows service '" + WideToUtf8(product::kMosquittoServiceName)
        + "' is not registered; the listener was written but the broker could not be restarted.";
    return false;
  }

  SERVICE_STATUS status{};
  if (QueryServiceStatus(service.get(), &status) == FALSE) {
    error = "Failed querying the mosquitto service (error " + std::to_string(GetLastError()) + ").";
    return false;
  }

  if (status.dwCurrentState != SERVICE_STOPPED) {
    Logger::Instance().Info("Stopping the mosquitto service to apply the listener.");
    if (ControlService(service.get(), SERVICE_CONTROL_STOP, &status) == FALSE) {
      const DWORD code = GetLastError();
      if (code != ERROR_SERVICE_NOT_ACTIVE) {
        error = "Failed stopping the mosquitto service (error " + std::to_string(code) + ").";
        return false;
      }
    }
    if (!WaitForServiceState(service.get(), SERVICE_STOPPED)) {
      error = "The mosquitto service did not stop within 15 seconds.";
      return false;
    }
  }

  Logger::Instance().Info("Starting the mosquitto service.");
  if (StartServiceW(service.get(), 0, nullptr) == FALSE) {
    const DWORD code = GetLastError();
    if (code != ERROR_SERVICE_ALREADY_RUNNING) {
      error = "Failed starting the mosquitto service (error " + std::to_string(code) + ").";
      return false;
    }
  }

  if (!WaitForServiceState(service.get(), SERVICE_RUNNING)) {
    error = "The mosquitto service did not reach the running state within 15 seconds.";
    return false;
  }

  return true;
}

} // namespace ks::installer
