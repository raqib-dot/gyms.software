#include "RestartBackoff.h"

#include <gtest/gtest.h>

#include <cstddef>
#include <vector>

namespace ks::installer {

TEST(RestartBackoffTests, DoublesOnFastCrash) {
  RestartBackoff backoff;
  EXPECT_EQ(backoff.InitialMs(), 1500u);
  EXPECT_EQ(backoff.MaxMs(), 30000u);
  EXPECT_EQ(backoff.HealthyRunMs(), 60000u);

  // Each crash after a short run returns the current delay and doubles it for the next one.
  EXPECT_EQ(backoff.NextDelay(100, 1), 1500u);
  EXPECT_EQ(backoff.NextDelay(250, 1), 3000u);
  EXPECT_EQ(backoff.NextDelay(0, 2), 6000u);
  EXPECT_EQ(backoff.NextDelay(59999, 1), 12000u) << "just under healthyRunMs still counts as a crash";
  EXPECT_EQ(backoff.NextDelay(100, 0xC0000005u), 24000u);
}

TEST(RestartBackoffTests, CapsAt30s) {
  RestartBackoff backoff;
  std::vector<DWORD> delays;
  for (int i = 0; i < 12; ++i) {
    delays.push_back(backoff.NextDelay(100, 1));
  }

  const std::vector<DWORD> expectedPrefix{1500, 3000, 6000, 12000, 24000, 30000, 30000};
  ASSERT_GE(delays.size(), expectedPrefix.size());
  for (std::size_t i = 0; i < expectedPrefix.size(); ++i) {
    EXPECT_EQ(delays[i], expectedPrefix[i]) << "crash #" << (i + 1);
  }
  for (const DWORD delay : delays) {
    EXPECT_LE(delay, 30000u);
  }
  EXPECT_EQ(delays.back(), 30000u);

  // Custom bounds: 100 -> 200 -> 250 (cap) -> 250.
  RestartBackoff custom(100, 250, 1000);
  EXPECT_EQ(custom.NextDelay(10, 1), 100u);
  EXPECT_EQ(custom.NextDelay(10, 1), 200u);
  EXPECT_EQ(custom.NextDelay(10, 1), 250u);
  EXPECT_EQ(custom.NextDelay(10, 1), 250u);

  // A cap below the initial delay is raised to the initial delay.
  RestartBackoff clamped(5000, 1000, 60000);
  EXPECT_EQ(clamped.MaxMs(), 5000u);
  EXPECT_EQ(clamped.NextDelay(10, 1), 5000u);
  EXPECT_EQ(clamped.NextDelay(10, 1), 5000u);
}

TEST(RestartBackoffTests, ResetsAfterHealthyRun) {
  RestartBackoff backoff;
  EXPECT_EQ(backoff.NextDelay(100, 1), 1500u);
  EXPECT_EQ(backoff.NextDelay(100, 1), 3000u);
  EXPECT_EQ(backoff.NextDelay(100, 1), 6000u);

  EXPECT_EQ(backoff.NextDelay(60000, 1), 1500u) << "a run of exactly healthyRunMs resets";
  EXPECT_EQ(backoff.NextDelay(100, 1), 1500u) << "the sequence restarts from the initial delay";
  EXPECT_EQ(backoff.NextDelay(100, 1), 3000u);
  EXPECT_EQ(backoff.NextDelay(3600000, 7), 1500u) << "a long run resets regardless of the exit code";
  EXPECT_EQ(backoff.NextDelay(100, 1), 1500u);

  // The healthy threshold is the constructor argument.
  RestartBackoff custom(1500, 30000, 1000);
  EXPECT_EQ(custom.NextDelay(100, 1), 1500u);
  EXPECT_EQ(custom.NextDelay(100, 1), 3000u);
  EXPECT_EQ(custom.NextDelay(999, 1), 6000u) << "just under the custom threshold is still a crash";
  EXPECT_EQ(custom.NextDelay(1000, 1), 1500u);
}

TEST(RestartBackoffTests, ResetsOnExitZero) {
  RestartBackoff backoff;
  EXPECT_EQ(backoff.NextDelay(100, 1), 1500u);
  EXPECT_EQ(backoff.NextDelay(100, 1), 3000u);
  EXPECT_EQ(backoff.NextDelay(100, 1), 6000u);

  EXPECT_EQ(backoff.NextDelay(100, 0), 1500u) << "a clean exit after a short run resets";
  EXPECT_EQ(backoff.NextDelay(100, 1), 1500u);
  EXPECT_EQ(backoff.NextDelay(100, 1), 3000u);
  EXPECT_EQ(backoff.NextDelay(0, 0), 1500u);
  EXPECT_EQ(backoff.NextDelay(0, 0), 1500u) << "repeated clean exits stay at the initial delay";
  EXPECT_EQ(backoff.NextDelay(0, 1), 1500u);
  EXPECT_EQ(backoff.NextDelay(0, 1), 3000u);
}

} // namespace ks::installer
