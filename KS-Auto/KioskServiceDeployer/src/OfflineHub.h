#pragma once

#include "ConfigPackageManager.h"

#include <nlohmann/json.hpp>

#include <string>
#include <string_view>
#include <utility>
#include <vector>

// The offline hub (components.database): the text the installer writes to set a gym's PC up as the
// LAN copy of the gym. Everything here is pure, so the tests pin exactly what lands in my.ini,
// php.ini, the Caddyfile, the provisioning SQL and the app's .env. SetupOrchestratorHub.cpp runs it.
// Design: docs/KIOSK_OFFLINE_MODE.md.
namespace ks::installer::hub {

using EnvPairs = std::vector<std::pair<std::string, std::string>>;

// First line of the block the installer owns in my.ini and php.ini.
inline constexpr char kMysqlBlockMarker[] = "# Gyms Software offline hub";
inline constexpr char kPhpBlockBegin[] = "; >>> Gyms Software offline hub";
inline constexpr char kPhpBlockEnd[] = "; <<< Gyms Software offline hub";

// "<serviceName> Offline Hub Web <httpPort>": the inbound rule for the tablets.
[[nodiscard]] std::string HubWebFirewallRuleName(const ConfigData& config);

// PHP extensions the app needs, loaded only when php_<name>.dll is in the ext folder (a PHP build
// that compiles one in statically has no DLL for it, and naming a missing DLL is a startup warning).
[[nodiscard]] const std::vector<std::string>& WantedPhpExtensions();

// [mysqld] gets bind-address=127.0.0.1 and port=<port> right under its header, in a marked block;
// any other bind-address / bind_address / port line in that section is commented out. Adds the
// section when there is none. Applying it twice yields the same text.
[[nodiscard]] std::string UpsertMysqldOptions(const std::string& ini, int port);

// The php.ini block: extension_dir, one extension= per name, opcache when available, and the few
// limits the app needs. `extDir` is written as-is inside double quotes.
[[nodiscard]] std::string BuildPhpIniBlock(const std::string& extDir, const std::vector<std::string>& extensions, bool opcache);

// Replaces the text between kPhpBlockBegin and kPhpBlockEnd (markers included) with `block`, or
// appends it. Outside the block, active extension= / zend_extension= lines naming one of
// `managedExtensions` (or opcache) are commented out so nothing is loaded twice.
[[nodiscard]] std::string UpsertPhpIniBlock(const std::string& ini, const std::string& block, const std::vector<std::string>& managedExtensions);

// CREATE DATABASE / CREATE USER / ALTER USER / GRANT for the app's login on localhost and 127.0.0.1.
// Names and passwords are the ManifestLoader-validated charsets, so they are quoted, never escaped.
[[nodiscard]] std::string BuildProvisionSql(const HubMysqlOptions& mysql);

// Sets root's password (Chocolatey's MySQL starts with a blank one).
[[nodiscard]] std::string BuildRootPasswordSql(const std::string& rootPassword);

// A [client] option file for mysql.exe --defaults-extra-file, so no password is on a command line.
[[nodiscard]] std::string BuildMysqlClientOptions(const std::string& user, const std::string& password, int port);

// "--defaults-file=<path>" (quoted or not) out of a MySQL service's binary path; "" when absent.
[[nodiscard]] std::wstring DefaultsFileFromServicePath(const std::wstring& servicePath);
// The executable out of a service's binary path (first quoted token, or up to the first space).
[[nodiscard]] std::wstring ExecutableFromServicePath(const std::wstring& servicePath);

// What the tablets call this PC: the configured lan_url, else http://<ipv4>[:port] (port omitted for 80).
[[nodiscard]] std::string ResolveLanUrl(const std::string& configuredLanUrl, const std::string& lanIpv4, int httpPort);
// The address a tablet on the gym's LAN can reach: private ranges first (192.168/16, 10/8, 172.16/12),
// then any other IPv4 that is not loopback or link-local. "" when there is none.
[[nodiscard]] std::string PickLanIpv4(const std::vector<std::string>& addresses);

// Caddy serving <appDir>\public, handing PHP to the workers on 127.0.0.1:<firstPort>.., least busy first.
struct CaddySite {
  std::wstring appDir;
  int httpPort{8080};
  int firstFastcgiPort{9101};
  int workers{4};
  std::wstring accessLogPath;
};
[[nodiscard]] std::string BuildCaddyfile(const CaddySite& site);

// service-host.json for the web service: one php-cgi per worker, then Caddy.
struct WebHostLayout {
  std::string serviceName;
  std::wstring phpCgiExecutable;
  std::wstring phpIniPath;
  std::wstring caddyExecutable;
  std::wstring caddyfilePath;
  std::wstring appDir;
  std::wstring logDirectory;
  std::wstring hostLogPath;
  int firstFastcgiPort{9101};
  int workers{4};
};
[[nodiscard]] nlohmann::json BuildWebHostConfig(const WebHostLayout& layout);

// The keys the installer owns in the app's .env, in the order it writes new ones.
// `fingerprintEngineUrl` / `fingerprintApiKey` are empty when the fingerprint component is off.
[[nodiscard]] EnvPairs BuildAppEnv(const HubOptions& hub, const std::string& lanUrl,
                                   const std::string& fingerprintEngineUrl, const std::string& fingerprintApiKey);

// phpdotenv-safe value: raw when it only uses [A-Za-z0-9_./:@+=,-], else single-quoted (literal in
// phpdotenv). Fails for a value holding a single quote or a line break.
[[nodiscard]] bool FormatAppEnvValue(const std::string& value, std::string& out, std::string& error);

// Rewrites the app's .env: every key in `set` replaces its line (or is appended); every key in
// `ifMissing` is appended only when the file has no non-empty value for it. Lines the installer does
// not own — OFFLINE_HUB_TOKEN and the rest `php artisan offline:activate` writes — are kept as they are.
[[nodiscard]] bool UpsertAppEnv(const std::string& existing, const EnvPairs& set, const EnvPairs& ifMissing,
                                std::string& out, std::string& error);

// Value of KEY in a .env text ("" when absent); quotes stripped.
[[nodiscard]] std::string AppEnvValue(const std::string& text, std::string_view key);

// "base64:<44 chars>" from 32 random bytes.
[[nodiscard]] std::string FormatAppKey(const std::vector<unsigned char>& bytes);

// Activate-OfflineHub.ps1: asks for the code, runs `php artisan offline:activate`, fetches the gym once.
struct ActivateScriptContext {
  std::wstring phpExecutable;
  std::wstring appDir;
  std::string cloudUrl;
  std::string lanUrl;
  std::string label;
};
[[nodiscard]] std::string BuildActivateScript(const ActivateScriptContext& context);
[[nodiscard]] std::string BuildActivateLauncher();

} // namespace ks::installer::hub
