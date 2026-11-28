#include "Logger.h"

#include <Windows.h>

#include <algorithm>
#include <cctype>
#include <chrono>
#include <cstdio>
#include <filesystem>
#include <iomanip>
#include <sstream>

namespace ks::installer {

namespace {

// Value after each marker (up to whitespace, or the matching quote) is replaced with ***.
constexpr std::string_view kSecretMarkers[] = {
  "cloudflared_key=",
  "cloudflared_token=",
  "token=",
  "password=",
  "passwd=",
  "secret=",
  "api_key=",
  "_key=",
  "Bearer ",
  "-Password ",
  "service install ",
};

constexpr std::string_view kMask = "***";

std::string ToLowerAscii(std::string_view text) {
  std::string lower(text);
  std::transform(lower.begin(), lower.end(), lower.begin(), [](unsigned char c) {
    return static_cast<char>(std::tolower(c));
  });
  return lower;
}

std::size_t SecretValueEnd(const std::string& text, std::size_t start) {
  if (start >= text.size()) {
    return start;
  }
  const char quote = text[start];
  if (quote == '"' || quote == '\'') {
    const std::size_t close = text.find(quote, start + 1);
    return close == std::string::npos ? text.size() : close + 1;
  }
  const std::size_t end = text.find_first_of(" \r\n\t", start);
  return end == std::string::npos ? text.size() : end;
}

void ReplaceAllExact(std::string& text, const std::string& value) {
  if (value.empty()) {
    return;
  }
  std::size_t pos = 0;
  while ((pos = text.find(value, pos)) != std::string::npos) {
    text.replace(pos, value.size(), kMask);
    pos += kMask.size();
  }
}

void RedactMarkers(std::string& text) {
  std::string lower = ToLowerAscii(text);
  for (const std::string_view marker : kSecretMarkers) {
    const std::string lowerMarker = ToLowerAscii(marker);
    std::size_t pos = 0;
    while ((pos = lower.find(lowerMarker, pos)) != std::string::npos) {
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

} // namespace

Logger& Logger::Instance() {
  static Logger instance;
  return instance;
}

Logger::~Logger() {
  std::lock_guard<std::mutex> lock(mutex_);
  if (stream_.is_open()) {
    stream_.flush();
    stream_.close();
  }
}

bool Logger::Initialize(const std::wstring& logDirectory) {
  std::lock_guard<std::mutex> lock(mutex_);
  return InitializeLocked(logDirectory);
}

bool Logger::InitializeLocked(const std::wstring& logDirectory) {
  logDirectory_ = logDirectory;
  std::error_code ec;
  std::filesystem::create_directories(logDirectory_, ec);
  if (ec) {
    initialized_ = false;
    return false;
  }

  const std::filesystem::path logPath = std::filesystem::path(logDirectory_) / product::kInstallLogFileName;
  stream_.open(logPath, std::ios::out | std::ios::app);
  initialized_ = stream_.is_open();
  return initialized_;
}

void Logger::Debug(std::string_view message) {
  Log(LogLevel::Debug, message);
}

void Logger::Info(std::string_view message) {
  Log(LogLevel::Info, message);
}

void Logger::Warn(std::string_view message) {
  Log(LogLevel::Warn, message);
}

void Logger::Error(std::string_view message) {
  Log(LogLevel::Error, message);
}

void Logger::Log(LogLevel level, std::string_view message) {
  std::lock_guard<std::mutex> lock(mutex_);

  if (!initialized_) {
    if (!InitializeLocked(logDirectory_)) {
      return;
    }
  }

  const std::string sanitized = RedactSecrets(message);
  const std::string line = TimestampNow() + " [" + LevelToString(level) + "] " + sanitized;

  stream_ << line << '\n';
  stream_.flush();

  if (GetConsoleWindow() != nullptr) {
    std::fputs((line + "\n").c_str(), stdout);
    std::fflush(stdout);
  }

  if (level == LogLevel::Warn || level == LogLevel::Error) {
    WriteEventLog(level, sanitized);
  }
}

void Logger::AddRedactedValue(std::string value) {
  if (value.empty()) {
    return;
  }

  std::lock_guard<std::mutex> lock(mutex_);
  if (std::find(redactedValues_.begin(), redactedValues_.end(), value) != redactedValues_.end()) {
    return;
  }
  redactedValues_.push_back(std::move(value));
  std::stable_sort(redactedValues_.begin(), redactedValues_.end(), [](const std::string& a, const std::string& b) {
    return a.size() > b.size();
  });
}

std::string Logger::LevelToString(LogLevel level) {
  switch (level) {
    case LogLevel::Debug:
      return "DEBUG";
    case LogLevel::Info:
      return "INFO";
    case LogLevel::Warn:
      return "WARN";
    case LogLevel::Error:
      return "ERROR";
    default:
      return "UNKNOWN";
  }
}

std::string Logger::TimestampNow() {
  const auto now = std::chrono::system_clock::now();
  const std::time_t nowTime = std::chrono::system_clock::to_time_t(now);

  std::tm localTm{};
  localtime_s(&localTm, &nowTime);

  std::ostringstream oss;
  oss << std::put_time(&localTm, "%Y-%m-%d %H:%M:%S");
  return oss.str();
}

std::string Logger::RedactSecrets(std::string_view message) const {
  std::string out(message);

  for (const std::string& value : redactedValues_) {
    ReplaceAllExact(out, value);
  }

  RedactMarkers(out);
  return out;
}

void Logger::WriteEventLog(LogLevel level, std::string_view sanitizedMessage) {
  HANDLE source = RegisterEventSourceW(nullptr, product::kEventSourceName);
  if (source == nullptr) {
    return;
  }

  std::wstring wideMessage;
  const int required = MultiByteToWideChar(CP_UTF8, 0, sanitizedMessage.data(), static_cast<int>(sanitizedMessage.size()), nullptr, 0);
  if (required > 0) {
    wideMessage.resize(static_cast<std::size_t>(required));
    MultiByteToWideChar(CP_UTF8, 0, sanitizedMessage.data(), static_cast<int>(sanitizedMessage.size()), wideMessage.data(), required);
  } else {
    wideMessage = L"Kiosk service installer event.";
  }

  LPCWSTR strings[1] = {wideMessage.c_str()};
  WORD type = EVENTLOG_INFORMATION_TYPE;
  if (level == LogLevel::Warn) {
    type = EVENTLOG_WARNING_TYPE;
  } else if (level == LogLevel::Error) {
    type = EVENTLOG_ERROR_TYPE;
  }

  ReportEventW(source, type, 0, 0x2000, nullptr, 1, 0, strings, nullptr);
  DeregisterEventSource(source);
}

} // namespace ks::installer
