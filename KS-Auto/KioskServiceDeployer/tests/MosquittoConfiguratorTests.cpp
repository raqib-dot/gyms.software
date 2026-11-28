#include "MosquittoConfigurator.h"

#include "ConfigPackageManager.h"

#include <gtest/gtest.h>

#include <string>

namespace ks::installer {

namespace {

// Must equal $marker in kiosk-service/scripts/configure-mosquitto-lan.ps1 so a block written by the
// manual script is replaced instead of duplicated.
constexpr const char* kMarker = "# Gyms Software local relay MQTT listener";

std::string ExpectedBlock(int port, const std::string& bindAddress, const std::string& dir) {
  return std::string(kMarker) + "\n"
      + "# Written by KioskServiceInstaller for the turnstile relay gateway.\n"
      + "listener " + std::to_string(port) + " " + bindAddress + "\n"
      + "socket_domain ipv4\n"
      + "allow_anonymous false\n"
      + "password_file " + dir + "\\gym_relay.passwd\n"
      + "persistence true\n"
      + "log_dest file " + dir + "\\mosquitto.log\n"
      + "log_type error\n"
      + "log_type warning\n"
      + "log_type notice\n"
      + "log_type information\n"
      + "connection_messages true\n";
}

std::string TrimTrailingNewlines(std::string text) {
  while (!text.empty() && (text.back() == '\n' || text.back() == '\r')) {
    text.pop_back();
  }
  return text;
}

std::size_t Count(const std::string& text, const std::string& needle) {
  std::size_t count = 0;
  for (std::size_t pos = text.find(needle); pos != std::string::npos; pos = text.find(needle, pos + needle.size())) {
    ++count;
  }
  return count;
}

MosquittoOptions Options(int port, const std::string& bindAddress, const std::wstring& installDir) {
  MosquittoOptions options;
  options.installDir = installDir;
  options.bindAddress = bindAddress;
  options.port = port;
  options.username = "gym_relay";
  options.password = "not-used-by-these-tests";
  return options;
}

// The block configure-mosquitto-lan.ps1 appends (its here-string, LF line endings).
std::string ScriptWrittenBlock() {
  return std::string("\n") + kMarker + "\n"
      + "# Added for Dingtian dry-contact turnstile relay board access from LAN.\n"
      + "listener 1883 0.0.0.0\n"
      + "socket_domain ipv4\n"
      + "allow_anonymous false\n"
      + "password_file C:\\Program Files\\Mosquitto\\gym_relay.passwd\n"
      + "persistence true\n"
      + "log_dest file C:\\Program Files\\Mosquitto\\mosquitto.log\n"
      + "log_type error\n"
      + "log_type warning\n"
      + "log_type notice\n"
      + "log_type information\n"
      + "connection_messages true\n";
}

const std::string kBaseConf =
    "# Mosquitto default configuration\n"
    "persistence_location C:\\mosq\\data\n"
    "\n"
    "include_dir C:\\mosq\\conf.d\n";

} // namespace

TEST(MosquittoConfiguratorTests, BuildListenerBlock_ExactText) {
  const std::string block = MosquittoConfigurator::BuildListenerBlock(Options(1884, "192.0.2.5", L"D:\\Mosquitto\\"));

  EXPECT_EQ(TrimTrailingNewlines(block), TrimTrailingNewlines(ExpectedBlock(1884, "192.0.2.5", "D:\\Mosquitto")))
      << "trailing separator must be stripped from install_dir";
  EXPECT_EQ(block.find('\r'), std::string::npos) << "LF line endings only";
  EXPECT_EQ(block.compare(0, std::string(kMarker).size(), kMarker), 0) << "the marker is the first line";

  const std::string defaults = MosquittoConfigurator::BuildListenerBlock(MosquittoOptions{});
  EXPECT_EQ(TrimTrailingNewlines(defaults), TrimTrailingNewlines(ExpectedBlock(1883, "0.0.0.0", "C:\\Program Files\\mosquitto")));

  // No credentials ever land in the conf.
  EXPECT_EQ(block.find("not-used-by-these-tests"), std::string::npos);
  EXPECT_EQ(block.find("gym_relay\n"), std::string::npos);
}

TEST(MosquittoConfiguratorTests, UpsertListenerBlock_AppendsWhenAbsent) {
  const std::string block = MosquittoConfigurator::BuildListenerBlock(MosquittoOptions{});

  const std::string result = MosquittoConfigurator::UpsertListenerBlock(kBaseConf, block);

  EXPECT_EQ(result, kBaseConf + "\n" + block);
  EXPECT_EQ(Count(result, kMarker), 1u);
  EXPECT_EQ(result.compare(0, kBaseConf.size(), kBaseConf), 0) << "existing lines stay untouched";

  const std::string fromEmpty = MosquittoConfigurator::UpsertListenerBlock("", block);
  EXPECT_NE(fromEmpty.find(block), std::string::npos);
  EXPECT_EQ(Count(fromEmpty, kMarker), 1u);
}

TEST(MosquittoConfiguratorTests, UpsertListenerBlock_ReplacesExistingBlockOnly) {
  const std::string oldBlock = MosquittoConfigurator::BuildListenerBlock(Options(1883, "0.0.0.0", L"C:\\Program Files\\mosquitto"));
  const std::string newBlock = MosquittoConfigurator::BuildListenerBlock(Options(1884, "192.0.2.5", L"D:\\Mosquitto"));

  const std::string conf =
      "persistence_location C:\\mosq\\data\n"
      "\n"
      + TrimTrailingNewlines(oldBlock) + "\n"
      "\n"
      "include_dir C:\\mosq\\conf.d\n"
      "max_connections 100\n";

  const std::string result = MosquittoConfigurator::UpsertListenerBlock(conf, newBlock);

  EXPECT_NE(result.find("persistence_location C:\\mosq\\data"), std::string::npos);
  EXPECT_NE(result.find("include_dir C:\\mosq\\conf.d"), std::string::npos);
  EXPECT_NE(result.find("max_connections 100"), std::string::npos);
  EXPECT_NE(result.find("listener 1884 192.0.2.5"), std::string::npos);
  EXPECT_NE(result.find("password_file D:\\Mosquitto\\gym_relay.passwd"), std::string::npos);
  EXPECT_EQ(result.find("listener 1883"), std::string::npos) << "old listener line must be gone";
  EXPECT_EQ(result.find("C:\\Program Files\\mosquitto"), std::string::npos) << "old paths must be gone";
  EXPECT_EQ(Count(result, kMarker), 1u);
  EXPECT_EQ(Count(result, "listener "), 1u);
  EXPECT_EQ(Count(result, "connection_messages true"), 1u);
}

TEST(MosquittoConfiguratorTests, UpsertListenerBlock_ReplacesScriptWrittenBlock) {
  const std::string conf = kBaseConf + ScriptWrittenBlock();
  const std::string block = MosquittoConfigurator::BuildListenerBlock(Options(1883, "0.0.0.0", L"C:\\Program Files\\mosquitto"));

  const std::string result = MosquittoConfigurator::UpsertListenerBlock(conf, block);

  EXPECT_EQ(Count(result, kMarker), 1u) << "the script's marker line must be recognised, not duplicated";
  EXPECT_EQ(result.find("# Added for Dingtian"), std::string::npos) << "the script's comment line belongs to the replaced block";
  EXPECT_EQ(result.find("C:\\Program Files\\Mosquitto\\gym_relay.passwd"), std::string::npos) << "the script's fixed paths are replaced";
  EXPECT_NE(result.find("# Written by KioskServiceInstaller for the turnstile relay gateway."), std::string::npos);
  EXPECT_NE(result.find("password_file C:\\Program Files\\mosquitto\\gym_relay.passwd"), std::string::npos);
  EXPECT_EQ(Count(result, "listener "), 1u);
  EXPECT_EQ(Count(result, "allow_anonymous false"), 1u);
  EXPECT_NE(result.find("include_dir C:\\mosq\\conf.d"), std::string::npos) << "lines before the block survive";
}

TEST(MosquittoConfiguratorTests, UpsertListenerBlock_Idempotent) {
  const std::string block = MosquittoConfigurator::BuildListenerBlock(Options(1883, "0.0.0.0", L"C:\\Program Files\\mosquitto"));

  const std::string once = MosquittoConfigurator::UpsertListenerBlock(kBaseConf, block);
  const std::string twice = MosquittoConfigurator::UpsertListenerBlock(once, block);
  const std::string thrice = MosquittoConfigurator::UpsertListenerBlock(twice, block);

  EXPECT_EQ(once, twice);
  EXPECT_EQ(twice, thrice);
  EXPECT_EQ(Count(thrice, kMarker), 1u);
  EXPECT_EQ(Count(thrice, "listener "), 1u);

  // Re-applying over the script-written block converges as well.
  const std::string fromScript = MosquittoConfigurator::UpsertListenerBlock(kBaseConf + ScriptWrittenBlock(), block);
  EXPECT_EQ(MosquittoConfigurator::UpsertListenerBlock(fromScript, block), fromScript);
}

} // namespace ks::installer
