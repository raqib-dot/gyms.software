#include "OfflineHub.h"

#include "ProductNames.h"

#include <algorithm>
#include <cctype>
#include <filesystem>
#include <sstream>

namespace ks::installer::hub {

namespace {

constexpr const char* kWhitespace = " \t\r\n\v\f";

std::string Trim(std::string_view text) {
  const auto first = text.find_first_not_of(kWhitespace);
  if (first == std::string_view::npos) {
    return {};
  }
  const auto last = text.find_last_not_of(kWhitespace);
  return std::string(text.substr(first, last - first + 1));
}

std::string ToLower(std::string_view text) {
  std::string out(text);
  for (char& ch : out) {
    ch = static_cast<char>(std::tolower(static_cast<unsigned char>(ch)));
  }
  return out;
}

std::wstring ToLowerWide(std::wstring text) {
  for (wchar_t& ch : text) {
    if (ch >= L'A' && ch <= L'Z') {
      ch = static_cast<wchar_t>(ch - L'A' + L'a');
    }
  }
  return text;
}

// ASCII only: every path reaching this module passed ManifestLoader's app_dir charset, and the tool
// paths come from Chocolatey's ASCII folders.
std::string Narrow(const std::wstring& text) {
  std::string out;
  out.reserve(text.size());
  for (const wchar_t ch : text) {
    out.push_back(ch < 0x80 ? static_cast<char>(ch) : '?');
  }
  return out;
}

std::string ForwardSlashes(std::string path) {
  std::replace(path.begin(), path.end(), '\\', '/');
  while (path.size() > 3 && path.back() == '/') {
    path.pop_back();
  }
  return path;
}

std::vector<std::string> SplitLines(const std::string& text) {
  std::vector<std::string> lines;
  std::string current;
  for (const char ch : text) {
    if (ch == '\n') {
      if (!current.empty() && current.back() == '\r') {
        current.pop_back();
      }
      lines.push_back(current);
      current.clear();
      continue;
    }
    current.push_back(ch);
  }
  if (!current.empty()) {
    if (current.back() == '\r') {
      current.pop_back();
    }
    lines.push_back(current);
  }
  return lines;
}

std::string JoinLines(const std::vector<std::string>& lines) {
  std::string out;
  for (const auto& line : lines) {
    out += line;
    out.push_back('\n');
  }
  return out;
}

bool IsSectionHeader(const std::string& line) {
  const std::string trimmed = Trim(line);
  return trimmed.size() >= 2 && trimmed.front() == '[' && trimmed.back() == ']';
}

// "key = value" -> "key" (lowercased, '-' and '_' kept as written); "" for comments and blanks.
std::string IniKey(const std::string& line) {
  const std::string trimmed = Trim(line);
  if (trimmed.empty() || trimmed.front() == '#' || trimmed.front() == ';') {
    return {};
  }
  const auto equals = trimmed.find('=');
  return ToLower(Trim(trimmed.substr(0, equals == std::string::npos ? trimmed.size() : equals)));
}

std::string IniValue(const std::string& line) {
  const std::string trimmed = Trim(line);
  const auto equals = trimmed.find('=');
  if (equals == std::string::npos) {
    return {};
  }
  std::string value = Trim(trimmed.substr(equals + 1));
  if (value.size() >= 2 && (value.front() == '"' || value.front() == '\'') && value.back() == value.front()) {
    value = value.substr(1, value.size() - 2);
  }
  return value;
}

// "php_pdo_mysql.dll" / "pdo_mysql" / "ext\php_zip.dll" -> "pdo_mysql" / "zip".
std::string ExtensionName(std::string value) {
  value = ToLower(value);
  const auto slash = value.find_last_of("/\\");
  if (slash != std::string::npos) {
    value = value.substr(slash + 1);
  }
  if (value.size() > 4 && value.compare(value.size() - 4, 4, ".dll") == 0) {
    value.resize(value.size() - 4);
  }
  if (value.rfind("php_", 0) == 0) {
    value = value.substr(4);
  }
  return value;
}

bool IsSafeRawEnvChar(char ch) {
  return std::isalnum(static_cast<unsigned char>(ch)) != 0
      || ch == '_' || ch == '.' || ch == '/' || ch == ':' || ch == '@' || ch == '+' || ch == '=' || ch == ',' || ch == '-';
}

bool IsPrivateIpv4(unsigned a, unsigned b) {
  return a == 10 || (a == 192 && b == 168) || (a == 172 && b >= 16 && b <= 31);
}

bool ParseIpv4(const std::string& text, unsigned (&octets)[4]) {
  int part = 0;
  unsigned value = 0;
  int digits = 0;
  for (std::size_t i = 0; i <= text.size(); ++i) {
    const char ch = i < text.size() ? text[i] : '.';
    if (ch == '.') {
      if (digits == 0 || part >= 4 || value > 255) {
        return false;
      }
      octets[part++] = value;
      value = 0;
      digits = 0;
      continue;
    }
    if (ch < '0' || ch > '9' || ++digits > 3) {
      return false;
    }
    value = value * 10 + static_cast<unsigned>(ch - '0');
  }
  return part == 4;
}

std::string EscapePowerShellSingleQuoted(const std::string& value) {
  std::string out;
  for (const char ch : value) {
    if (ch == '\'') {
      out += "''";
    } else {
      out.push_back(ch);
    }
  }
  return out;
}

} // namespace

std::string HubWebFirewallRuleName(const ConfigData& config) {
  const std::string serviceName = config.serviceName.empty() ? std::string(product::kServiceNameDefaultUtf8) : config.serviceName;
  return serviceName + " Offline Hub Web " + std::to_string(config.hub.httpPort);
}

const std::vector<std::string>& WantedPhpExtensions() {
  static const std::vector<std::string> kExtensions = {
      "bcmath", "curl", "exif", "fileinfo", "gd", "intl", "mbstring", "mysqli", "openssl", "pdo_mysql", "sockets", "sodium", "zip",
  };
  return kExtensions;
}

std::string UpsertMysqldOptions(const std::string& ini, int port) {
  const std::vector<std::string> block = {
      kMysqlBlockMarker,
      "bind-address=127.0.0.1",
      "port=" + std::to_string(port),
  };
  const auto isManagedKey = [](const std::string& key) {
    return key == "bind-address" || key == "bind_address" || key == "port";
  };

  std::vector<std::string> lines = SplitLines(ini);
  std::vector<std::string> out;
  bool inMysqld = false;
  bool sawMysqld = false;
  for (std::size_t i = 0; i < lines.size(); ++i) {
    const std::string& line = lines[i];
    if (IsSectionHeader(line)) {
      inMysqld = ToLower(Trim(line)) == "[mysqld]";
      out.push_back(line);
      if (inMysqld && !sawMysqld) {
        sawMysqld = true;
        out.insert(out.end(), block.begin(), block.end());
        // Our own block from an earlier run sits right here; drop it, it has just been rewritten.
        if (i + 1 < lines.size() && Trim(lines[i + 1]) == kMysqlBlockMarker) {
          ++i;
          while (i + 1 < lines.size() && isManagedKey(IniKey(lines[i + 1]))) {
            ++i;
          }
        }
      }
      continue;
    }
    if (inMysqld && isManagedKey(IniKey(line))) {
      out.push_back("# " + line + "    # replaced by the Gyms Software offline hub block above");
      continue;
    }
    out.push_back(line);
  }

  if (!sawMysqld) {
    if (!out.empty() && !Trim(out.back()).empty()) {
      out.emplace_back();
    }
    out.emplace_back("[mysqld]");
    out.insert(out.end(), block.begin(), block.end());
  }
  return JoinLines(out);
}

std::string BuildPhpIniBlock(const std::string& extDir, const std::vector<std::string>& extensions, bool opcache) {
  std::ostringstream out;
  out << kPhpBlockBegin << "\n";
  out << "; Written by KioskServiceInstaller for the Gyms Software app. Edits here are replaced on the next install.\n";
  out << "extension_dir=\"" << extDir << "\"\n";
  for (const auto& name : extensions) {
    out << "extension=" << name << "\n";
  }
  if (opcache) {
    out << "zend_extension=opcache\n";
    out << "opcache.enable=1\n";
    out << "opcache.enable_cli=0\n";
    out << "opcache.memory_consumption=128\n";
    out << "opcache.validate_timestamps=1\n";
  }
  out << "memory_limit=512M\n";
  out << "max_execution_time=120\n";
  out << "upload_max_filesize=20M\n";
  out << "post_max_size=25M\n";
  out << "cgi.fix_pathinfo=1\n";
  out << "display_errors=Off\n";
  out << "display_startup_errors=Off\n";
  out << "log_errors=On\n";
  out << kPhpBlockEnd << "\n";
  return out.str();
}

std::string UpsertPhpIniBlock(const std::string& ini, const std::string& block, const std::vector<std::string>& managedExtensions) {
  std::vector<std::string> managed;
  for (const auto& name : managedExtensions) {
    managed.push_back(ExtensionName(name));
  }
  managed.emplace_back("opcache");

  const std::vector<std::string> lines = SplitLines(ini);
  std::vector<std::string> out;
  bool inBlock = false;
  bool placed = false;
  for (const auto& line : lines) {
    const std::string trimmed = Trim(line);
    if (trimmed == kPhpBlockBegin) {
      inBlock = true;
      if (!placed) {
        const std::vector<std::string> blockLines = SplitLines(block);
        out.insert(out.end(), blockLines.begin(), blockLines.end());
        placed = true;
      }
      continue;
    }
    if (inBlock) {
      if (trimmed == kPhpBlockEnd) {
        inBlock = false;
      }
      continue;
    }
    const std::string key = IniKey(line);
    if (key == "extension" || key == "zend_extension") {
      const std::string name = ExtensionName(IniValue(line));
      if (std::find(managed.begin(), managed.end(), name) != managed.end()) {
        out.push_back(";" + line);
        continue;
      }
    }
    if (key == "extension_dir") {
      out.push_back(";" + line);
      continue;
    }
    out.push_back(line);
  }

  if (!placed) {
    if (!out.empty() && !Trim(out.back()).empty()) {
      out.emplace_back();
    }
    const std::vector<std::string> blockLines = SplitLines(block);
    out.insert(out.end(), blockLines.begin(), blockLines.end());
  }
  return JoinLines(out);
}

std::string BuildProvisionSql(const HubMysqlOptions& mysql) {
  const std::string db = "`" + mysql.database + "`";
  const std::string password = "'" + mysql.password + "'";
  std::ostringstream out;
  out << "CREATE DATABASE IF NOT EXISTS " << db << " CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n";
  for (const char* host : {"localhost", "127.0.0.1"}) {
    const std::string account = "'" + mysql.username + "'@'" + host + "'";
    out << "CREATE USER IF NOT EXISTS " << account << " IDENTIFIED BY " << password << ";\n";
    out << "ALTER USER " << account << " IDENTIFIED BY " << password << ";\n";
    out << "GRANT ALL PRIVILEGES ON " << db << ".* TO " << account << ";\n";
  }
  out << "FLUSH PRIVILEGES;\n";
  return out.str();
}

std::string BuildRootPasswordSql(const std::string& rootPassword) {
  return "ALTER USER 'root'@'localhost' IDENTIFIED BY '" + rootPassword + "';\nFLUSH PRIVILEGES;\n";
}

std::string BuildMysqlClientOptions(const std::string& user, const std::string& password, int port) {
  std::string out = "[client]\n";
  out += "user=" + user + "\n";
  if (!password.empty()) {
    out += "password=" + password + "\n";
  }
  out += "host=127.0.0.1\n";
  out += "port=" + std::to_string(port) + "\n";
  return out;
}

std::wstring DefaultsFileFromServicePath(const std::wstring& servicePath) {
  const std::wstring lowered = ToLowerWide(servicePath);
  const std::wstring flag = L"--defaults-file=";
  const auto at = lowered.find(flag);
  if (at == std::wstring::npos) {
    return {};
  }
  std::size_t start = at + flag.size();
  if (start < servicePath.size() && servicePath[start] == L'"') {
    const auto close = servicePath.find(L'"', start + 1);
    return servicePath.substr(start + 1, close == std::wstring::npos ? std::wstring::npos : close - start - 1);
  }
  // `"--defaults-file=C:\x\my.ini"` quotes the whole argument instead.
  const auto end = servicePath.find_first_of(L" \"", start);
  return servicePath.substr(start, end == std::wstring::npos ? std::wstring::npos : end - start);
}

std::wstring ExecutableFromServicePath(const std::wstring& servicePath) {
  std::wstring text = servicePath;
  const auto first = text.find_first_not_of(L" \t");
  if (first == std::wstring::npos) {
    return {};
  }
  text = text.substr(first);
  if (text.front() == L'"') {
    const auto close = text.find(L'"', 1);
    return text.substr(1, close == std::wstring::npos ? std::wstring::npos : close - 1);
  }
  const auto space = text.find(L' ');
  return text.substr(0, space);
}

std::string ResolveLanUrl(const std::string& configuredLanUrl, const std::string& lanIpv4, int httpPort) {
  std::string configured = Trim(configuredLanUrl);
  while (!configured.empty() && configured.back() == '/') {
    configured.pop_back();
  }
  if (!configured.empty()) {
    return configured;
  }
  if (lanIpv4.empty()) {
    return {};
  }
  return "http://" + lanIpv4 + (httpPort == 80 ? std::string() : ":" + std::to_string(httpPort));
}

std::string PickLanIpv4(const std::vector<std::string>& addresses) {
  std::string fallback;
  for (const auto& raw : addresses) {
    const std::string address = Trim(raw);
    unsigned octets[4] = {0, 0, 0, 0};
    if (!ParseIpv4(address, octets)) {
      continue;
    }
    if (octets[0] == 127 || octets[0] == 0 || (octets[0] == 169 && octets[1] == 254) || octets[0] >= 224) {
      continue;
    }
    if (IsPrivateIpv4(octets[0], octets[1])) {
      return address;
    }
    if (fallback.empty()) {
      fallback = address;
    }
  }
  return fallback;
}

std::string BuildCaddyfile(const CaddySite& site) {
  std::ostringstream out;
  out << "# Written by KioskServiceInstaller: the Gyms Software app for the kiosk tablets on this LAN.\n";
  out << "# Replaced on the next install; change components.database in the manifest instead.\n";
  out << "{\n";
  out << "\tadmin off\n";
  out << "\tauto_https off\n";
  out << "\tpersist_config off\n";
  out << "}\n\n";
  out << ":" << site.httpPort << " {\n";
  out << "\troot * \"" << ForwardSlashes(Narrow(site.appDir)) << "/public\"\n";
  out << "\tencode zstd gzip\n";
  out << "\tphp_fastcgi";
  for (int i = 0; i < site.workers; ++i) {
    out << " 127.0.0.1:" << (site.firstFastcgiPort + i);
  }
  out << " {\n";
  // Each php-cgi on Windows serves one request at a time; send the next request to the least busy one
  // and give a busy pool a moment rather than failing the tablet straight away.
  out << "\t\tlb_policy least_conn\n";
  out << "\t\tlb_try_duration 10s\n";
  out << "\t}\n";
  out << "\tfile_server\n";
  if (!site.accessLogPath.empty()) {
    out << "\tlog {\n";
    out << "\t\toutput file \"" << ForwardSlashes(Narrow(site.accessLogPath)) << "\" {\n";
    out << "\t\t\troll_size 10MiB\n";
    out << "\t\t\troll_keep 5\n";
    out << "\t\t}\n";
    out << "\t}\n";
  }
  out << "}\n";
  return out.str();
}

nlohmann::json BuildWebHostConfig(const WebHostLayout& layout) {
  const std::filesystem::path logDir(layout.logDirectory);
  nlohmann::json processes = nlohmann::json::array();
  for (int i = 0; i < layout.workers; ++i) {
    const int port = layout.firstFastcgiPort + i;
    processes.push_back({
        {"name", "php-cgi " + std::to_string(port)},
        {"executable", Narrow(layout.phpCgiExecutable)},
        {"arguments", {"-b", "127.0.0.1:" + std::to_string(port), "-c", Narrow(layout.phpIniPath)}},
        {"working_directory", Narrow(layout.appDir)},
        {"log_path", Narrow((logDir / (L"hub-php-" + std::to_wstring(port) + L".log")).wstring())},
        // php-cgi exits after this many requests; the host starts a fresh one straight away.
        {"environment", {{"PHP_FCGI_MAX_REQUESTS", "5000"}}},
    });
  }
  processes.push_back({
      {"name", "caddy"},
      {"executable", Narrow(layout.caddyExecutable)},
      {"arguments", {"run", "--config", Narrow(layout.caddyfilePath), "--adapter", "caddyfile"}},
      {"working_directory", Narrow(layout.appDir)},
      {"log_path", Narrow((logDir / L"hub-caddy.log").wstring())},
  });

  return {
      {"service_name", layout.serviceName},
      {"log_path", Narrow(layout.hostLogPath)},
      {"processes", std::move(processes)},
  };
}

EnvPairs BuildAppEnv(const HubOptions& hub, const std::string& lanUrl,
                     const std::string& fingerprintEngineUrl, const std::string& fingerprintApiKey) {
  EnvPairs env = {
      {"APP_ENV", "production"},
      {"APP_DEBUG", "false"},
      {"APP_URL", lanUrl},
      // A hub is a LAN copy of one gym's node, never the cluster's admin node (config/cluster.php
      // defaults to admin), and it has one database of its own.
      {"NODE_ROLE", "client"},
      {"TENANCY_MODE", "single_db"},
      {"DB_CONNECTION", "mysql"},
      {"DB_HOST", "127.0.0.1"},
      {"DB_PORT", std::to_string(hub.mysql.port)},
      {"DB_DATABASE", hub.mysql.database},
      {"DB_USERNAME", hub.mysql.username},
      {"DB_PASSWORD", hub.mysql.password},
      // Nothing on the PC runs a queue worker or the scheduler (docs/KIOSK_OFFLINE_MODE.md).
      {"CACHE_STORE", "file"},
      {"SESSION_DRIVER", "file"},
      {"QUEUE_CONNECTION", "sync"},
      {"LOG_CHANNEL", "daily"},
      {"OFFLINE_ROLE", "hub"},
      {"OFFLINE_HUB_LAN_URL", lanUrl},
  };
  if (!hub.cloudUrl.empty()) {
    std::string cloud = hub.cloudUrl;
    while (!cloud.empty() && cloud.back() == '/') {
      cloud.pop_back();
    }
    env.emplace_back("OFFLINE_CLOUD_URL", cloud);
  }
  if (!hub.label.empty()) {
    env.emplace_back("OFFLINE_HUB_LABEL", hub.label);
  }
  if (!fingerprintEngineUrl.empty()) {
    env.emplace_back("BIOMETRIC_URL", fingerprintEngineUrl);
    env.emplace_back("BIOMETRIC_API_KEY", fingerprintApiKey);
  }
  return env;
}

bool FormatAppEnvValue(const std::string& value, std::string& out, std::string& error) {
  if (value.find_first_of("\r\n") != std::string::npos) {
    error = "value has a line break";
    return false;
  }
  if (std::all_of(value.begin(), value.end(), IsSafeRawEnvChar)) {
    out = value;
    return true;
  }
  if (value.find('\'') != std::string::npos) {
    error = "value has a single quote";
    return false;
  }
  out = "'" + value + "'";
  return true;
}

std::string AppEnvValue(const std::string& text, std::string_view key) {
  std::string found;
  for (const auto& line : SplitLines(text)) {
    std::string trimmed = Trim(line);
    if (trimmed.rfind("export ", 0) == 0) {
      trimmed = Trim(trimmed.substr(7));
    }
    const auto equals = trimmed.find('=');
    if (trimmed.empty() || trimmed.front() == '#' || equals == std::string::npos) {
      continue;
    }
    if (Trim(trimmed.substr(0, equals)) != key) {
      continue;
    }
    std::string value = Trim(trimmed.substr(equals + 1));
    if (value.size() >= 2 && (value.front() == '"' || value.front() == '\'') && value.back() == value.front()) {
      value = value.substr(1, value.size() - 2);
    }
    found = value;   // phpdotenv: the last definition wins
  }
  return found;
}

bool UpsertAppEnv(const std::string& existing, const EnvPairs& set, const EnvPairs& ifMissing, std::string& out, std::string& error) {
  std::vector<std::string> lines = SplitLines(existing);
  std::vector<bool> placed(set.size(), false);

  const auto lineKey = [](const std::string& line) {
    std::string trimmed = Trim(line);
    if (trimmed.rfind("export ", 0) == 0) {
      trimmed = Trim(trimmed.substr(7));
    }
    const auto equals = trimmed.find('=');
    if (trimmed.empty() || trimmed.front() == '#' || equals == std::string::npos) {
      return std::string();
    }
    return Trim(trimmed.substr(0, equals));
  };

  std::vector<std::string> result;
  for (const auto& line : lines) {
    const std::string key = lineKey(line);
    bool handled = false;
    for (std::size_t i = 0; i < set.size() && !key.empty(); ++i) {
      if (set[i].first != key) {
        continue;
      }
      handled = true;
      if (placed[i]) {
        break;   // a second definition of a key we own: dropped, so ours is the one phpdotenv reads
      }
      std::string formatted;
      if (!FormatAppEnvValue(set[i].second, formatted, error)) {
        error = set[i].first + ": " + error;
        return false;
      }
      result.push_back(set[i].first + "=" + formatted);
      placed[i] = true;
      break;
    }
    if (!handled) {
      result.push_back(line);
    }
  }

  bool headerWritten = false;
  const auto append = [&](const std::string& key, const std::string& value) -> bool {
    std::string formatted;
    if (!FormatAppEnvValue(value, formatted, error)) {
      error = key + ": " + error;
      return false;
    }
    if (!headerWritten) {
      if (!result.empty() && !Trim(result.back()).empty()) {
        result.emplace_back();
      }
      result.emplace_back("# Offline hub settings written by KioskServiceInstaller");
      headerWritten = true;
    }
    result.push_back(key + "=" + formatted);
    return true;
  };

  for (const auto& [key, value] : ifMissing) {
    if (!AppEnvValue(existing, key).empty()) {
      continue;
    }
    if (!append(key, value)) {
      return false;
    }
  }
  for (std::size_t i = 0; i < set.size(); ++i) {
    if (!placed[i] && !append(set[i].first, set[i].second)) {
      return false;
    }
  }

  out = JoinLines(result);
  return true;
}

std::string FormatAppKey(const std::vector<unsigned char>& bytes) {
  static constexpr char kAlphabet[] = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
  std::string encoded;
  std::size_t i = 0;
  for (; i + 2 < bytes.size(); i += 3) {
    const unsigned value = (bytes[i] << 16) | (bytes[i + 1] << 8) | bytes[i + 2];
    encoded.push_back(kAlphabet[(value >> 18) & 0x3F]);
    encoded.push_back(kAlphabet[(value >> 12) & 0x3F]);
    encoded.push_back(kAlphabet[(value >> 6) & 0x3F]);
    encoded.push_back(kAlphabet[value & 0x3F]);
  }
  if (i < bytes.size()) {
    const unsigned value = (bytes[i] << 16) | (i + 1 < bytes.size() ? bytes[i + 1] << 8 : 0u);
    encoded.push_back(kAlphabet[(value >> 18) & 0x3F]);
    encoded.push_back(kAlphabet[(value >> 12) & 0x3F]);
    encoded.push_back(i + 1 < bytes.size() ? kAlphabet[(value >> 6) & 0x3F] : '=');
    encoded.push_back('=');
  }
  return "base64:" + encoded;
}

std::string BuildActivateScript(const ActivateScriptContext& context) {
  const std::string php = EscapePowerShellSingleQuoted(Narrow(context.phpExecutable));
  const std::string app = EscapePowerShellSingleQuoted(Narrow(context.appDir));
  std::ostringstream out;
  out << "# Connects this PC to the gym so the kiosks keep working when the internet drops.\n";
  out << "# Written by KioskServiceInstaller. Get a code from the gym's Offline mode page first; it lasts 30 minutes.\n";
  out << "$ErrorActionPreference = 'Stop'\n";
  out << "$php = '" << php << "'\n";
  out << "$app = '" << app << "'\n";
  out << "$cloud = '" << EscapePowerShellSingleQuoted(context.cloudUrl) << "'\n";
  out << "$lan = '" << EscapePowerShellSingleQuoted(context.lanUrl) << "'\n";
  out << "$label = '" << EscapePowerShellSingleQuoted(context.label) << "'\n";
  out << "Set-Location -LiteralPath $app\n";
  out << "if (-not $cloud) { $cloud = Read-Host \"The gym's web address (for example https://ironparadise.gyms.software)\" }\n";
  out << "$code = Read-Host 'The activation code (three words)'\n";
  out << "$arguments = @('artisan', 'offline:activate', \"--cloud=$cloud\", \"--code=$code\")\n";
  out << "if ($lan) { $arguments += \"--lan=$lan\" }\n";
  out << "if ($label) { $arguments += \"--label=$label\" }\n";
  out << "$already = & $php artisan offline:status 2>$null | Select-String -SimpleMatch 'gym #'\n";
  out << "if ($already) {\n";
  out << "  $answer = Read-Host 'This PC is already connected. Connect it again (y/N)?'\n";
  out << "  if ($answer -notmatch '^[Yy]') { exit 0 }\n";
  out << "  $arguments += '--force'\n";
  out << "}\n";
  out << "& $php @arguments\n";
  out << "if ($LASTEXITCODE -ne 0) { Write-Host 'Not connected. Check the address and ask the gym for a new code.' -ForegroundColor Red; Read-Host 'Press Enter to close'; exit 1 }\n";
  out << "Write-Host 'Fetching the gym for the first time. This can take a few minutes.'\n";
  out << "& $php artisan offline:sync --pull\n";
  out << "Read-Host 'Done. Press Enter to close'\n";
  return out.str();
}

std::string BuildActivateLauncher() {
  return "@echo off\r\n"
         "rem Connects this PC to the gym for offline mode. Needs to run as administrator.\r\n"
         "net session >nul 2>&1\r\n"
         "if errorlevel 1 (\r\n"
         "  powershell.exe -NoProfile -Command \"Start-Process -FilePath '%~f0' -Verb RunAs\"\r\n"
         "  exit /b\r\n"
         ")\r\n"
         "powershell.exe -NoProfile -ExecutionPolicy Bypass -File \"%~dp0Activate-OfflineHub.ps1\"\r\n";
}

} // namespace ks::installer::hub
