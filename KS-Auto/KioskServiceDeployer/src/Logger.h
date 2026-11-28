#pragma once

#include "ProductNames.h"

#include <fstream>
#include <mutex>
#include <string>
#include <string_view>
#include <vector>

namespace ks::installer {

enum class LogLevel {
  Debug,
  Info,
  Warn,
  Error,
};

class Logger {
public:
  static Logger& Instance();

  bool Initialize(const std::wstring& logDirectory = product::kProgramDataDir);

  void Debug(std::string_view message);
  void Info(std::string_view message);
  void Warn(std::string_view message);
  void Error(std::string_view message);

  void Log(LogLevel level, std::string_view message);

  // Every later occurrence of this exact value (a token, password, API key) is written as ***.
  void AddRedactedValue(std::string value);

private:
  [[nodiscard]] bool InitializeLocked(const std::wstring& logDirectory);

  Logger() = default;
  ~Logger();

  Logger(const Logger&) = delete;
  Logger& operator=(const Logger&) = delete;

  [[nodiscard]] static std::string LevelToString(LogLevel level);
  [[nodiscard]] static std::string TimestampNow();
  // Exact registered values first (longest first), then the case-insensitive marker pass. Caller holds mutex_.
  [[nodiscard]] std::string RedactSecrets(std::string_view message) const;

  void WriteEventLog(LogLevel level, std::string_view sanitizedMessage);

  std::mutex mutex_;
  std::ofstream stream_;
  std::wstring logDirectory_{product::kProgramDataDir};
  bool initialized_{false};
  std::vector<std::string> redactedValues_;   // sorted longest first
};

} // namespace ks::installer
