#pragma once

// Restart delay policy for the kiosk service child process run by GymKioskServiceHost.exe.
// Header-only on purpose: the service host links nothing but nlohmann and advapi32, and the
// installer tests exercise the same class.

#include <windows.h>

namespace ks::installer {

class RestartBackoff {
public:
  explicit RestartBackoff(DWORD initialMs = 1500, DWORD maxMs = 30000, DWORD healthyRunMs = 60000)
      : initialMs_(initialMs),
        maxMs_(maxMs < initialMs ? initialMs : maxMs),
        healthyRunMs_(healthyRunMs),
        nextDelayMs_(initialMs) {}

  // Delay to wait before the next start, given how long the child ran and how it exited.
  // A run of at least healthyRunMs, or a clean exit (code 0), resets the sequence and returns
  // initialMs. Anything else returns the current delay and doubles it for the next call,
  // capped at maxMs: 1500, 3000, 6000, 12000, 24000, 30000, 30000, ...
  DWORD NextDelay(DWORD childRunMs, DWORD exitCode) {
    if (exitCode == 0 || childRunMs >= healthyRunMs_) {
      nextDelayMs_ = initialMs_;
      return nextDelayMs_;
    }

    const DWORD delay = nextDelayMs_;
    nextDelayMs_ = (delay >= maxMs_ / 2) ? maxMs_ : delay * 2;
    return delay;
  }

  [[nodiscard]] DWORD InitialMs() const { return initialMs_; }
  [[nodiscard]] DWORD MaxMs() const { return maxMs_; }
  [[nodiscard]] DWORD HealthyRunMs() const { return healthyRunMs_; }

private:
  DWORD initialMs_;
  DWORD maxMs_;
  DWORD healthyRunMs_;
  DWORD nextDelayMs_;
};

} // namespace ks::installer
