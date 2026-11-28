#pragma once

#include <cstdint>
#include <string>
#include <vector>

namespace ks::installer {

class SystemDetector {
public:
  [[nodiscard]] bool isAdmin() const;
  [[nodiscard]] bool is64Bit() const;
  [[nodiscard]] std::wstring GetWindowsVersion() const;
  [[nodiscard]] std::uint64_t GetFreeDiskSpace(const std::wstring& path) const;

  // Native machine architecture: "x64", "x86" or "arm64" (IsWow64Process2, then
  // GetNativeSystemInfo, then is64Bit()).
  [[nodiscard]] std::string ProcessorArchitecture() const;

  // True when any local TCP socket (IPv4 or IPv6) is in the LISTEN state on `port`.
  [[nodiscard]] bool IsTcpPortListening(std::uint16_t port) const;

  // Dotted IPv4 unicast addresses of the network adapters that are up (loopback excluded).
  [[nodiscard]] std::vector<std::string> LocalIpv4Addresses() const;
};

} // namespace ks::installer
