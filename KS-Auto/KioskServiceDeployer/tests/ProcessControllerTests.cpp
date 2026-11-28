#include "ProcessController.h"

#include <gtest/gtest.h>

#include <iterator>
#include <string>

namespace ks::installer {

namespace {

// runWithAutoHeal retries a failing command elevated, which raises a UAC prompt on an interactive
// desktop; that test only runs when the operator opts in with KS_TESTS_ALLOW_UAC=1.
bool UacTestsAllowed() {
  wchar_t buffer[8]{};
  const DWORD length = GetEnvironmentVariableW(L"KS_TESTS_ALLOW_UAC", buffer, static_cast<DWORD>(std::size(buffer)));
  return length == 1 && buffer[0] == L'1';
}

} // namespace

TEST(ProcessControllerTests, RunHiddenSuccessCommand) {
  ProcessController controller;
  ProcessResult result;
  std::string error;

  const bool ok = controller.runHidden(L"cmd.exe", L"/c exit 0", 5000, result, error);

  EXPECT_TRUE(ok);
  EXPECT_EQ(result.exitCode, 0u);
}

TEST(ProcessControllerTests, RunHiddenFailCommand) {
  ProcessController controller;
  ProcessResult result;
  std::string error;

  const bool ok = controller.runHidden(L"cmd.exe", L"/c exit 7", 5000, result, error);

  EXPECT_TRUE(ok);
  EXPECT_EQ(result.exitCode, 7u);
}

TEST(ProcessControllerTests, RunWithAutoHealFailsWhenCommandAlwaysFails) {
  if (!UacTestsAllowed()) {
    GTEST_SKIP() << "Set KS_TESTS_ALLOW_UAC=1 to run this test; runWithAutoHeal falls back to an elevated retry, which prompts UAC.";
  }

  ProcessController controller;
  ProcessResult result;
  std::string error;

  const bool ok = controller.runWithAutoHeal(L"cmd.exe", L"/c exit 1", 5000, result, error);

  EXPECT_FALSE(ok);
  EXPECT_FALSE(error.empty());
}

TEST(ProcessControllerTests, RedactForLog_HidesRegisteredValue) {
  const std::wstring secret = L"test-secret-value-0123456789";
  ProcessController::AddRedactedValue(secret);

  const std::wstring commandLine = L"cloudflared.exe service install " + secret + L" --extra " + secret;
  const std::wstring redacted = ProcessController::RedactForLog(commandLine);
  EXPECT_EQ(redacted.find(secret), std::wstring::npos) << "a registered value must never appear";
  EXPECT_EQ(redacted, L"cloudflared.exe service install *** --extra ***");

  // Longest registered value first, so a value that contains another is masked as one token.
  ProcessController::AddRedactedValue(L"abc");
  ProcessController::AddRedactedValue(L"abcdef");
  EXPECT_EQ(ProcessController::RedactForLog(L"x abcdef y abc z"), L"x *** y *** z");

  // Marker pass: case-insensitive, every occurrence, a quoted value is one token.
  EXPECT_EQ(ProcessController::RedactForLog(L"--token=tok123 --port=8787 TOKEN=second"), L"--token=*** --port=8787 TOKEN=***");
  EXPECT_EQ(ProcessController::RedactForLog(L"Authorization: Bearer eyJhbGciOiJIUzI1NiJ9"), L"Authorization: Bearer ***");
  EXPECT_EQ(ProcessController::RedactForLog(L"mosquitto_passwd -b file gym_relay MQTT_PASSWORD=\"pa ss\" done"),
            L"mosquitto_passwd -b file gym_relay MQTT_PASSWORD=*** done");

  // Unrelated text is untouched; empty registrations are ignored.
  EXPECT_EQ(ProcessController::RedactForLog(L"plain text without secrets"), L"plain text without secrets");
  ProcessController::AddRedactedValue(L"");
  EXPECT_EQ(ProcessController::RedactForLog(L"still plain"), L"still plain");
}

} // namespace ks::installer
