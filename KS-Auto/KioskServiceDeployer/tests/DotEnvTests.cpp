#include "DotEnv.h"

#include "EnvWriter.h"
#include "ManifestLoader.h"

#include <gtest/gtest.h>

#include <chrono>
#include <filesystem>
#include <fstream>
#include <iterator>
#include <string>
#include <vector>

namespace ks::installer {

namespace {

// Throw-away file under the user's temp directory; removed when the object dies.
class TempFile {
public:
  explicit TempFile(const wchar_t* stem) {
    const auto stamp = std::chrono::steady_clock::now().time_since_epoch().count();
    path_ = std::filesystem::temp_directory_path() / (std::wstring(L"ks-dotenv-") + stem + L"-" + std::to_wstring(stamp) + L".env");
  }

  ~TempFile() {
    std::error_code ec;
    std::filesystem::remove(path_, ec);
  }

  TempFile(const TempFile&) = delete;
  TempFile& operator=(const TempFile&) = delete;

  [[nodiscard]] std::wstring wide() const { return path_.wstring(); }

  [[nodiscard]] bool ReadAll(std::string& out) const {
    std::ifstream in(path_, std::ios::binary);
    if (!in.is_open()) {
      return false;
    }
    out.assign((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
    return true;
  }

private:
  std::filesystem::path path_;
};

std::string FormatOrFail(const std::string& key, const std::string& value) {
  std::string line;
  std::string error;
  if (!dotenv::FormatLine(key, value, line, error)) {
    ADD_FAILURE() << "FormatLine(" << key << ") failed: " << error;
    return {};
  }
  return line;
}

std::string FormatError(const std::string& key, const std::string& value) {
  std::string line;
  std::string error;
  if (dotenv::FormatLine(key, value, line, error)) {
    ADD_FAILURE() << "FormatLine(" << key << ") unexpectedly succeeded with: " << line;
    return {};
  }
  return error;
}

} // namespace

TEST(DotEnvTests, Parse_MatchesEnvMjsRules) {
  const std::string text =
      "\xEF\xBB\xBF# leading comment\n"
      "\n"
      "A=1\r\n"
      "  B = two words  \n"
      "C=\"quoted value\"\n"
      "D='single quoted'\n"
      "E=\"mismatched'\n"
      "A=duplicate-loses\n"
      "9BAD=skipped\n"
      "NOEQUALS\n"
      "=novalue\n"
      "F=C:\\Program Files\\x # not a comment\n"
      "G=\n"
      "H=\"\"\n"
      "   # indented comment\n"
      "I=a=b=c\n";

  const EnvMap env = dotenv::Parse(text);

  EXPECT_EQ(env.size(), 9u);
  EXPECT_EQ(env.at("A"), "1") << "first duplicate wins";
  EXPECT_EQ(env.at("B"), "two words");
  EXPECT_EQ(env.at("C"), "quoted value");
  EXPECT_EQ(env.at("D"), "single quoted");
  EXPECT_EQ(env.at("E"), "\"mismatched'") << "only a matching pair is stripped";
  EXPECT_EQ(env.at("F"), "C:\\Program Files\\x # not a comment") << "backslash and # are literal";
  EXPECT_EQ(env.at("G"), "");
  EXPECT_EQ(env.at("H"), "");
  EXPECT_EQ(env.at("I"), "a=b=c") << "split on the first '=' only";
  EXPECT_EQ(env.count("9BAD"), 0u);
  EXPECT_EQ(env.count("NOEQUALS"), 0u);
  EXPECT_EQ(env.count(""), 0u);

  EXPECT_TRUE(dotenv::Parse("").empty());
  EXPECT_TRUE(dotenv::Parse("# only a comment").empty());

  EXPECT_TRUE(dotenv::IsValidKey("_A1"));
  EXPECT_TRUE(dotenv::IsValidKey("FINGERPRINT_ENGINE_API_KEY"));
  EXPECT_FALSE(dotenv::IsValidKey("1A"));
  EXPECT_FALSE(dotenv::IsValidKey("A-B"));
  EXPECT_FALSE(dotenv::IsValidKey("A B"));
  EXPECT_FALSE(dotenv::IsValidKey(""));
}

TEST(DotEnvTests, FormatLine_RawWhenSafe) {
  EXPECT_EQ(FormatOrFail("RELAY_GATEWAY_PORT", "8787"), "RELAY_GATEWAY_PORT=8787");
  EXPECT_EQ(FormatOrFail("MQTT_URL", "mqtt://127.0.0.1:1883"), "MQTT_URL=mqtt://127.0.0.1:1883");
  EXPECT_EQ(FormatOrFail("EMPTY", ""), "EMPTY=");
  EXPECT_EQ(FormatOrFail("TOKEN", "a=b=c"), "TOKEN=a=b=c");
  EXPECT_EQ(FormatOrFail("TRAILING_QUOTE", "x'"), "TRAILING_QUOTE=x'") << "only a leading quote forces quoting";
  EXPECT_EQ(FormatOrFail("INNER_QUOTES", "say \"hi\""), "INNER_QUOTES=say \"hi\"");

  EXPECT_EQ(FormatError("9BAD", "x"), "Env key '9BAD' is not a valid variable name.");
  EXPECT_EQ(FormatError("", "x"), "Env key '' is not a valid variable name.");

  // Every raw line reads back unchanged.
  for (const char* value : {"8787", "mqtt://127.0.0.1:1883", "a=b=c", "x'", "say \"hi\"", "/dingtian/relay100"}) {
    const EnvMap parsed = dotenv::Parse(FormatOrFail("K", value));
    EXPECT_EQ(parsed.at("K"), value);
  }
}

TEST(DotEnvTests, FormatLine_QuotesLeadingTrailingWhitespace) {
  EXPECT_EQ(FormatOrFail("PAD", " padded "), "PAD=\" padded \"");
  EXPECT_EQ(FormatOrFail("LEAD", "\tlead"), "LEAD=\"\tlead\"");
  EXPECT_EQ(FormatOrFail("TRAIL", "trail "), "TRAIL=\"trail \"");
  EXPECT_EQ(FormatOrFail("SQ", "'single"), "SQ=\"'single\"");
  EXPECT_EQ(FormatOrFail("SQPAIR", "'both'"), "SQPAIR=\"'both'\"");

  EXPECT_EQ(FormatError("PADQ", " has \"quote\" "),
            "Env value for 'PADQ' cannot be quoted because it contains a double quote.");
  // Starts with '"' -> must be wrapped, but the wrapper cannot hold another double quote.
  EXPECT_EQ(FormatError("DQ", "\"starts with a quote"),
            "Env value for 'DQ' cannot be quoted because it contains a double quote.");

  // Round trip through the env.mjs rules.
  for (const char* value : {" padded ", "\tlead", "trail ", "'single", "'both'"}) {
    const EnvMap parsed = dotenv::Parse(FormatOrFail("K", value));
    EXPECT_EQ(parsed.at("K"), value) << "value [" << value << "]";
  }
}

TEST(DotEnvTests, FormatLine_RejectsLineBreaks) {
  EXPECT_EQ(FormatError("MULTI", "line1\nline2"), "Env value for 'MULTI' contains a line break; .env cannot store it.");
  EXPECT_EQ(FormatError("CR", "line1\rline2"), "Env value for 'CR' contains a line break; .env cannot store it.");
  EXPECT_EQ(FormatError("CRLF", "x\r\n"), "Env value for 'CRLF' contains a line break; .env cannot store it.");

  // The key check comes first.
  EXPECT_EQ(FormatError("BAD KEY", "a\nb"), "Env key 'BAD KEY' is not a valid variable name.");
}

TEST(DotEnvTests, FormatLine_BackslashesAndHashLiteral) {
  const std::string dpudd = "C:\\Program Files\\DigitalPersona\\Bin";
  EXPECT_EQ(FormatOrFail("DPUDD_PATH", dpudd), "DPUDD_PATH=" + dpudd) << "no escaping of backslashes";
  EXPECT_EQ(dotenv::Parse(FormatOrFail("DPUDD_PATH", dpudd)).at("DPUDD_PATH"), dpudd);

  const std::string hash = "value#not-a-comment";
  EXPECT_EQ(FormatOrFail("HASH", hash), "HASH=" + hash);
  EXPECT_EQ(dotenv::Parse(FormatOrFail("HASH", hash)).at("HASH"), hash);

  const std::string both = "C:\\logs\\#1\\kiosk";
  EXPECT_EQ(dotenv::Parse(FormatOrFail("LOG", both)).at("LOG"), both);

  const std::string escapedLooking = "a\\nb\\\"c";
  EXPECT_EQ(FormatOrFail("ESC", escapedLooking), "ESC=" + escapedLooking) << "backslash sequences stay literal";
  EXPECT_EQ(dotenv::Parse(FormatOrFail("ESC", escapedLooking)).at("ESC"), escapedLooking);
}

TEST(DotEnvTests, EnvWriter_RoundTripAllTemplateValues) {
  ManifestParseResult parsed;
  std::string error;
  ASSERT_TRUE(ParseManifest(BuildDefaultManifest(), parsed, error)) << error;

  EnvMap env = parsed.config.env;
  ASSERT_FALSE(env.empty());
  // Edge values the installer must carry unchanged.
  env["DPUDD_PATH"] = "C:\\Program Files\\DigitalPersona\\Bin";
  env["KIOSK_SERVICE_LOG_DIR"] = "D:\\kiosk logs\\#1";
  env["PADDED_VALUE"] = "  spaced out  ";
  env["QUOTED_START"] = "'quoted";
  env["HASH_VALUE"] = "abc#def";
  env["EQUALS_VALUE"] = "a=b=c";

  TempFile file(L"roundtrip");
  EnvWriter writer;
  ASSERT_TRUE(writer.Write(file.wide(), env, error)) << error;

  std::string content;
  ASSERT_TRUE(file.ReadAll(content));
  const EnvMap readBack = dotenv::Parse(content);

  EXPECT_EQ(readBack.size(), env.size());
  for (const auto& [key, value] : env) {
    ASSERT_EQ(readBack.count(key), 1u) << "missing key " << key;
    EXPECT_EQ(readBack.at(key), value) << "key " << key;
  }
  EXPECT_EQ(readBack, env);

  // A value that cannot be represented fails the whole write.
  EnvMap broken = env;
  broken["MULTI"] = "a\nb";
  EXPECT_FALSE(writer.Write(file.wide(), broken, error));
  EXPECT_EQ(error, "Env value for 'MULTI' contains a line break; .env cannot store it.");
}

TEST(DotEnvTests, EnvWriter_NoBomAndKeysSorted) {
  const EnvMap env{{"ZEBRA", "1"}, {"ALPHA", "2"}, {"MIDDLE", "3"}, {"alpha_lower", "4"}};

  TempFile file(L"sorted");
  EnvWriter writer;
  std::string error;
  ASSERT_TRUE(writer.Write(file.wide(), env, error)) << error;

  std::string content;
  ASSERT_TRUE(file.ReadAll(content));

  ASSERT_GE(content.size(), 3u);
  EXPECT_FALSE(static_cast<unsigned char>(content[0]) == 0xEF
               && static_cast<unsigned char>(content[1]) == 0xBB
               && static_cast<unsigned char>(content[2]) == 0xBF) << "no UTF-8 BOM";
  EXPECT_EQ(content.find('\r'), std::string::npos) << "LF line endings only";

  const std::string expected =
      "# Written by KioskServiceInstaller. Re-running the installer rewrites this file.\n"
      "ALPHA=2\n"
      "MIDDLE=3\n"
      "ZEBRA=1\n"
      "alpha_lower=4\n";
  EXPECT_EQ(content, expected);
}

} // namespace ks::installer
