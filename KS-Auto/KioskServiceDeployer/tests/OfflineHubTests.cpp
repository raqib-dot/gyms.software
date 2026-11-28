#include "OfflineHub.h"

#include <gtest/gtest.h>

#include <string>
#include <vector>

namespace ks::installer::hub {

namespace {

bool Contains(const std::string& haystack, const std::string& needle) {
  return haystack.find(needle) != std::string::npos;
}

std::size_t Count(const std::string& haystack, const std::string& needle) {
  std::size_t count = 0;
  for (std::size_t at = haystack.find(needle); at != std::string::npos; at = haystack.find(needle, at + needle.size())) {
    ++count;
  }
  return count;
}

HubOptions SampleHub() {
  HubOptions hub;
  hub.appDir = L"C:\\GymSoftware\\app";
  hub.cloudUrl = "https://ironparadise.gyms.software/";
  hub.label = "Front desk PC";
  hub.httpPort = 8080;
  hub.mysql.port = 3307;
  hub.mysql.database = "gym_hub";
  hub.mysql.username = "gym_hub";
  hub.mysql.password = "app-Password_123";
  hub.mysql.rootPassword = "root-Password_456";
  return hub;
}

} // namespace

// ----- my.ini -----

TEST(OfflineHubTests, UpsertMysqldOptions_PinsLoopbackAndPortUnderMysqld) {
  const std::string ini =
      "[client]\n"
      "port=3306\n"
      "\n"
      "[mysqld]\n"
      "basedir=C:\\tools\\mysql\\current\n"
      "port = 3306\n"
      "bind-address=0.0.0.0\n"
      "datadir=C:\\ProgramData\\MySQL\\data\n";

  const std::string out = UpsertMysqldOptions(ini, 3307);

  EXPECT_TRUE(Contains(out, "[mysqld]\n# Gyms Software offline hub\nbind-address=127.0.0.1\nport=3307\n"));
  EXPECT_TRUE(Contains(out, "# port = 3306    # replaced by the Gyms Software offline hub block above"));
  EXPECT_TRUE(Contains(out, "# bind-address=0.0.0.0    # replaced"));
  EXPECT_TRUE(Contains(out, "[client]\nport=3306\n")) << "other sections are left alone";
  EXPECT_TRUE(Contains(out, "datadir=C:\\ProgramData\\MySQL\\data\n"));

  // Twice is the same as once, and a port change rewrites the block rather than adding a second.
  EXPECT_EQ(UpsertMysqldOptions(out, 3307), out);
  const std::string moved = UpsertMysqldOptions(out, 3308);
  EXPECT_EQ(Count(moved, "# Gyms Software offline hub"), 1u);
  EXPECT_TRUE(Contains(moved, "port=3308\n"));
  EXPECT_FALSE(Contains(moved, "\nport=3307\n"));
}

TEST(OfflineHubTests, UpsertMysqldOptions_AddsTheSectionWhenThereIsNone) {
  EXPECT_EQ(UpsertMysqldOptions("", 3306), "[mysqld]\n# Gyms Software offline hub\nbind-address=127.0.0.1\nport=3306\n");
  EXPECT_EQ(UpsertMysqldOptions("[client]\nuser=x\n", 3306),
            "[client]\nuser=x\n\n[mysqld]\n# Gyms Software offline hub\nbind-address=127.0.0.1\nport=3306\n");
}

// ----- php.ini -----

TEST(OfflineHubTests, PhpIniBlock_LoadsEachExtensionOnceAndReplacesItself) {
  const std::string ini =
      "[PHP]\n"
      "memory_limit = 128M\n"
      ";extension=curl\n"
      "extension=openssl\n"
      "extension=php_pdo_mysql.dll\n"
      "extension=ldap\n"
      "zend_extension=opcache\n"
      "extension_dir = \"ext\"\n";

  const std::vector<std::string> wanted = {"curl", "openssl", "pdo_mysql"};
  const std::string block = BuildPhpIniBlock("C:\\tools\\php85\\ext", wanted, true);
  const std::string out = UpsertPhpIniBlock(ini, block, WantedPhpExtensions());

  EXPECT_TRUE(Contains(out, ";extension=openssl\n"));
  EXPECT_TRUE(Contains(out, ";extension=php_pdo_mysql.dll\n"));
  EXPECT_TRUE(Contains(out, ";zend_extension=opcache\n"));
  EXPECT_TRUE(Contains(out, ";extension_dir = \"ext\"\n"));
  EXPECT_TRUE(Contains(out, "extension=ldap\n")) << "extensions the app does not manage stay loaded";
  EXPECT_TRUE(Contains(out, "extension_dir=\"C:\\tools\\php85\\ext\"\n"));
  EXPECT_EQ(Count(out, "\nextension=openssl\n"), 1u);
  EXPECT_EQ(Count(out, "\nextension=pdo_mysql\n"), 1u);
  EXPECT_EQ(Count(out, "\nzend_extension=opcache\n"), 1u);
  EXPECT_TRUE(Contains(out, "memory_limit=512M\n"));

  EXPECT_EQ(UpsertPhpIniBlock(out, block, WantedPhpExtensions()), out);

  const std::string smaller = UpsertPhpIniBlock(out, BuildPhpIniBlock("C:\\tools\\php85\\ext", {"openssl"}, false), WantedPhpExtensions());
  EXPECT_EQ(Count(smaller, kPhpBlockBegin), 1u);
  EXPECT_FALSE(Contains(smaller, "\nextension=pdo_mysql\n"));
  EXPECT_FALSE(Contains(smaller, "\nzend_extension=opcache\n"));
}

TEST(OfflineHubTests, WantedPhpExtensions_CoverWhatTheAppNeedsOnMysql) {
  const auto& wanted = WantedPhpExtensions();
  for (const char* name : {"pdo_mysql", "openssl", "mbstring", "fileinfo", "curl", "intl", "zip", "gd"}) {
    EXPECT_NE(std::find(wanted.begin(), wanted.end(), name), wanted.end()) << name;
  }
}

// ----- MySQL -----

TEST(OfflineHubTests, ProvisionSql_CreatesTheLoginOnBothLoopbackNamesAndResetsItsPassword) {
  const std::string sql = BuildProvisionSql(SampleHub().mysql);

  EXPECT_TRUE(Contains(sql, "CREATE DATABASE IF NOT EXISTS `gym_hub` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"));
  for (const char* host : {"localhost", "127.0.0.1"}) {
    const std::string account = std::string("'gym_hub'@'") + host + "'";
    EXPECT_TRUE(Contains(sql, "CREATE USER IF NOT EXISTS " + account + " IDENTIFIED BY 'app-Password_123';"));
    EXPECT_TRUE(Contains(sql, "ALTER USER " + account + " IDENTIFIED BY 'app-Password_123';")) << "a changed password is applied";
    EXPECT_TRUE(Contains(sql, "GRANT ALL PRIVILEGES ON `gym_hub`.* TO " + account + ";"));
  }
  EXPECT_FALSE(Contains(sql, "*.*")) << "never the whole server";
  EXPECT_EQ(BuildRootPasswordSql("root-Password_456"), "ALTER USER 'root'@'localhost' IDENTIFIED BY 'root-Password_456';\nFLUSH PRIVILEGES;\n");
}

TEST(OfflineHubTests, MysqlClientOptions_KeepThePasswordOffTheCommandLine) {
  EXPECT_EQ(BuildMysqlClientOptions("root", "secret-Pass_1", 3307), "[client]\nuser=root\npassword=secret-Pass_1\nhost=127.0.0.1\nport=3307\n");
  EXPECT_EQ(BuildMysqlClientOptions("root", "", 3306), "[client]\nuser=root\nhost=127.0.0.1\nport=3306\n") << "blank root on a fresh install";
}

TEST(OfflineHubTests, ServicePath_FindsTheDefaultsFileAndTheServer) {
  const std::wstring quoted = L"\"C:\\tools\\mysql\\current\\bin\\mysqld.exe\" --defaults-file=\"C:\\tools\\mysql\\current\\my.ini\" MySQL";
  EXPECT_EQ(DefaultsFileFromServicePath(quoted), L"C:\\tools\\mysql\\current\\my.ini");
  EXPECT_EQ(ExecutableFromServicePath(quoted), L"C:\\tools\\mysql\\current\\bin\\mysqld.exe");

  const std::wstring bare = L"C:\\mysql\\bin\\mysqld.exe --defaults-file=C:\\mysql\\my.ini MySQL";
  EXPECT_EQ(DefaultsFileFromServicePath(bare), L"C:\\mysql\\my.ini");
  EXPECT_EQ(ExecutableFromServicePath(bare), L"C:\\mysql\\bin\\mysqld.exe");

  const std::wstring wholeArgQuoted = L"\"C:\\m\\bin\\mysqld.exe\" \"--defaults-file=C:\\m\\my.ini\" MySQL";
  EXPECT_EQ(DefaultsFileFromServicePath(wholeArgQuoted), L"C:\\m\\my.ini");

  EXPECT_EQ(DefaultsFileFromServicePath(L"\"C:\\m\\bin\\mysqld.exe\" MySQL"), L"");
}

// ----- LAN address -----

TEST(OfflineHubTests, PickLanIpv4_PrefersThePrivateAddressATabletCanReach) {
  EXPECT_EQ(PickLanIpv4({"169.254.3.4", "172.20.0.5", "192.168.1.50"}), "172.20.0.5");
  EXPECT_EQ(PickLanIpv4({"25.1.2.3", "10.0.0.8"}), "10.0.0.8");
  EXPECT_EQ(PickLanIpv4({"127.0.0.1", "169.254.1.1", "25.1.2.3"}), "25.1.2.3");
  EXPECT_EQ(PickLanIpv4({"172.32.0.1"}), "172.32.0.1") << "outside 172.16/12 but still usable";
  EXPECT_EQ(PickLanIpv4({"127.0.0.1", "169.254.1.1", "not-an-ip", "300.1.1.1"}), "");
}

TEST(OfflineHubTests, ResolveLanUrl_ConfiguredWinsElseTheDetectedAddress) {
  EXPECT_EQ(ResolveLanUrl("http://hub.gym.lan:8080/", "192.168.1.50", 8080), "http://hub.gym.lan:8080");
  EXPECT_EQ(ResolveLanUrl("", "192.168.1.50", 8080), "http://192.168.1.50:8080");
  EXPECT_EQ(ResolveLanUrl("", "192.168.1.50", 80), "http://192.168.1.50");
  EXPECT_EQ(ResolveLanUrl("", "", 8080), "");
}

// ----- Caddy and the web service -----

TEST(OfflineHubTests, Caddyfile_ServesPublicAndSpreadsPhpOverEveryWorker) {
  CaddySite site;
  site.appDir = L"C:\\Gyms Software\\app\\";
  site.httpPort = 8080;
  site.firstFastcgiPort = 9101;
  site.workers = 3;
  site.accessLogPath = L"C:\\GymKioskService\\logs\\hub-web-access.log";

  const std::string caddyfile = BuildCaddyfile(site);

  EXPECT_TRUE(Contains(caddyfile, "\tadmin off\n"));
  EXPECT_TRUE(Contains(caddyfile, "\tauto_https off\n"));
  EXPECT_TRUE(Contains(caddyfile, ":8080 {\n"));
  EXPECT_TRUE(Contains(caddyfile, "\troot * \"C:/Gyms Software/app/public\"\n"));
  EXPECT_TRUE(Contains(caddyfile, "\tphp_fastcgi 127.0.0.1:9101 127.0.0.1:9102 127.0.0.1:9103 {\n"));
  EXPECT_TRUE(Contains(caddyfile, "\t\tlb_policy least_conn\n"));
  EXPECT_TRUE(Contains(caddyfile, "output file \"C:/GymKioskService/logs/hub-web-access.log\""));
  EXPECT_FALSE(Contains(caddyfile, "\\")) << "Caddy takes forward slashes";
}

TEST(OfflineHubTests, WebHostConfig_RunsEachWorkerOnItsOwnPortThenCaddy) {
  WebHostLayout layout;
  layout.serviceName = "GymKioskService-Web";
  layout.phpCgiExecutable = L"C:\\tools\\php85\\php-cgi.exe";
  layout.phpIniPath = L"C:\\tools\\php85\\php.ini";
  layout.caddyExecutable = L"C:\\ProgramData\\chocolatey\\lib\\caddy\\tools\\caddy.exe";
  layout.caddyfilePath = L"C:\\GymKioskService\\hub\\Caddyfile";
  layout.appDir = L"C:\\GymSoftware\\app";
  layout.logDirectory = L"C:\\GymKioskService\\logs";
  layout.hostLogPath = L"C:\\GymKioskService\\logs\\hub-web-stdout.log";
  layout.firstFastcgiPort = 9101;
  layout.workers = 2;

  const nlohmann::json config = BuildWebHostConfig(layout);

  EXPECT_EQ(config.at("service_name"), "GymKioskService-Web");
  ASSERT_EQ(config.at("processes").size(), 3u);
  const auto& first = config.at("processes")[0];
  EXPECT_EQ(first.at("executable"), "C:\\tools\\php85\\php-cgi.exe");
  EXPECT_EQ(first.at("arguments"), nlohmann::json({"-b", "127.0.0.1:9101", "-c", "C:\\tools\\php85\\php.ini"}));
  EXPECT_EQ(first.at("environment").at("PHP_FCGI_MAX_REQUESTS"), "5000");
  EXPECT_EQ(config.at("processes")[1].at("arguments")[1], "127.0.0.1:9102");
  const auto& caddy = config.at("processes")[2];
  EXPECT_EQ(caddy.at("name"), "caddy");
  EXPECT_EQ(caddy.at("arguments"), nlohmann::json({"run", "--config", "C:\\GymKioskService\\hub\\Caddyfile", "--adapter", "caddyfile"}));
}

TEST(OfflineHubTests, FirewallRuleName_NamesTheServiceAndPort) {
  ConfigData config;
  config.serviceName = "GymKioskService";
  config.hub.httpPort = 8080;
  EXPECT_EQ(HubWebFirewallRuleName(config), "GymKioskService Offline Hub Web 8080");
}

// ----- The app's .env -----

TEST(OfflineHubTests, AppEnv_MakesThisPcAHubOfOneGymNeverTheAdminNode) {
  const EnvPairs env = BuildAppEnv(SampleHub(), "http://192.168.1.50:8080", "http://127.0.0.1:8766", "engine-key");
  const auto value = [&](const std::string& key) {
    for (const auto& [k, v] : env) {
      if (k == key) {
        return v;
      }
    }
    return std::string("<absent>");
  };

  EXPECT_EQ(value("OFFLINE_ROLE"), "hub");
  EXPECT_EQ(value("NODE_ROLE"), "client");
  EXPECT_EQ(value("TENANCY_MODE"), "single_db");
  EXPECT_EQ(value("QUEUE_CONNECTION"), "sync");
  EXPECT_EQ(value("APP_URL"), "http://192.168.1.50:8080");
  EXPECT_EQ(value("OFFLINE_HUB_LAN_URL"), "http://192.168.1.50:8080");
  EXPECT_EQ(value("OFFLINE_CLOUD_URL"), "https://ironparadise.gyms.software");
  EXPECT_EQ(value("OFFLINE_HUB_LABEL"), "Front desk PC");
  EXPECT_EQ(value("DB_PORT"), "3307");
  EXPECT_EQ(value("DB_PASSWORD"), "app-Password_123");
  EXPECT_EQ(value("BIOMETRIC_URL"), "http://127.0.0.1:8766");
  EXPECT_EQ(value("BIOMETRIC_API_KEY"), "engine-key");

  const EnvPairs noFingerprint = BuildAppEnv(HubOptions{}, "http://10.0.0.2:8080", "", "");
  for (const auto& [key, v] : noFingerprint) {
    EXPECT_NE(key, "BIOMETRIC_URL");
    EXPECT_NE(key, "OFFLINE_CLOUD_URL");
  }
}

TEST(OfflineHubTests, UpsertAppEnv_KeepsWhatActivationWroteAndTheAppKey) {
  const std::string existing =
      "APP_NAME=\"Iron Paradise\"\n"
      "APP_KEY=base64:existingkeyexistingkeyexistingkeyexist=\n"
      "DB_PASSWORD=old\n"
      "# a comment the operator left\n"
      "OFFLINE_HUB_UUID=9a4d\n"
      "OFFLINE_HUB_TOKEN=\"tok$en with space\"\n"
      "DB_PASSWORD=duplicate\n";

  std::string out;
  std::string error;
  ASSERT_TRUE(UpsertAppEnv(existing, {{"DB_PASSWORD", "new-Pass_1"}, {"APP_URL", "http://192.168.1.50:8080"}},
                           {{"APP_KEY", "base64:fresh"}, {"APP_NAME", "Gyms Software"}, {"MAIL_MAILER", "log"}}, out, error))
      << error;

  EXPECT_TRUE(Contains(out, "APP_NAME=\"Iron Paradise\"\n"));
  EXPECT_TRUE(Contains(out, "APP_KEY=base64:existingkeyexistingkeyexistingkeyexist=\n"));
  EXPECT_FALSE(Contains(out, "base64:fresh"));
  EXPECT_TRUE(Contains(out, "OFFLINE_HUB_TOKEN=\"tok$en with space\"\n")) << "lines the installer does not own are untouched";
  EXPECT_TRUE(Contains(out, "# a comment the operator left\n"));
  EXPECT_EQ(Count(out, "DB_PASSWORD="), 1u) << "a duplicate of an owned key is dropped so ours is the one read";
  EXPECT_TRUE(Contains(out, "DB_PASSWORD=new-Pass_1\n"));
  EXPECT_TRUE(Contains(out, "APP_URL=http://192.168.1.50:8080\n"));
  EXPECT_TRUE(Contains(out, "MAIL_MAILER=log\n"));
  EXPECT_EQ(AppEnvValue(out, "OFFLINE_HUB_TOKEN"), "tok$en with space");

  std::string again;
  ASSERT_TRUE(UpsertAppEnv(out, {{"DB_PASSWORD", "new-Pass_1"}, {"APP_URL", "http://192.168.1.50:8080"}},
                           {{"APP_KEY", "base64:fresh"}, {"APP_NAME", "Gyms Software"}, {"MAIL_MAILER", "log"}}, again, error));
  EXPECT_EQ(again, out);
}

TEST(OfflineHubTests, UpsertAppEnv_FreshFileAndQuoting) {
  std::string out;
  std::string error;
  ASSERT_TRUE(UpsertAppEnv("", {{"OFFLINE_HUB_LABEL", "Front desk PC"}}, {{"APP_NAME", "Gyms Software"}}, out, error));
  EXPECT_EQ(out, "# Offline hub settings written by KioskServiceInstaller\nAPP_NAME='Gyms Software'\nOFFLINE_HUB_LABEL='Front desk PC'\n");

  EXPECT_FALSE(UpsertAppEnv("", {{"OFFLINE_HUB_LABEL", "Bob's PC"}}, {}, out, error));
  EXPECT_FALSE(UpsertAppEnv("", {{"X", "a\nb"}}, {}, out, error));

  std::string formatted;
  ASSERT_TRUE(FormatAppEnvValue("base64:AbC+/9=", formatted, error));
  EXPECT_EQ(formatted, "base64:AbC+/9=");
  ASSERT_TRUE(FormatAppEnvValue("a$b", formatted, error));
  EXPECT_EQ(formatted, "'a$b'") << "single quotes stop phpdotenv reading $ as a variable";
}

TEST(OfflineHubTests, FormatAppKey_IsLaravelsBase64Form) {
  std::vector<unsigned char> bytes(32, 0);
  EXPECT_EQ(FormatAppKey(bytes), "base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=");
  EXPECT_EQ(FormatAppKey({0xFF, 0xEE}), "base64:/+4=");
  EXPECT_EQ(FormatAppKey({'M', 'a', 'n'}), "base64:TWFu");
}

// ----- Activation -----

TEST(OfflineHubTests, ActivateScript_AsksForTheCodeAndFetchesTheGym) {
  ActivateScriptContext context;
  context.phpExecutable = L"C:\\tools\\php85\\php.exe";
  context.appDir = L"C:\\GymSoftware\\app";
  context.cloudUrl = "https://ironparadise.gyms.software";
  context.lanUrl = "http://192.168.1.50:8080";
  context.label = "Bob's desk";

  const std::string script = BuildActivateScript(context);

  EXPECT_TRUE(Contains(script, "$php = 'C:\\tools\\php85\\php.exe'"));
  EXPECT_TRUE(Contains(script, "$label = 'Bob''s desk'"));
  EXPECT_TRUE(Contains(script, "Read-Host 'The activation code (three words)'"));
  EXPECT_TRUE(Contains(script, "'offline:activate'"));
  EXPECT_TRUE(Contains(script, "& $php artisan offline:sync --pull"));
  EXPECT_TRUE(Contains(BuildActivateLauncher(), "Activate-OfflineHub.ps1"));
  EXPECT_TRUE(Contains(BuildActivateLauncher(), "-Verb RunAs"));
}

} // namespace ks::installer::hub
