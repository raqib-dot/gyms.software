// Winsock must precede <Windows.h>; WIN32_LEAN_AND_MEAN is a global define.
#include <winsock2.h>
#include <ws2tcpip.h>

#include "SystemDetector.h"

#include <gtest/gtest.h>

#include <cstdint>
#include <string>

namespace ks::installer {

namespace {

class WinsockSession {
public:
  WinsockSession() {
    WSADATA data{};
    started_ = WSAStartup(MAKEWORD(2, 2), &data) == 0;
  }
  ~WinsockSession() {
    if (started_) {
      WSACleanup();
    }
  }
  WinsockSession(const WinsockSession&) = delete;
  WinsockSession& operator=(const WinsockSession&) = delete;

  [[nodiscard]] bool started() const { return started_; }

private:
  bool started_{false};
};

// A loopback TCP socket bound to an ephemeral port, optionally listening.
class LoopbackSocket {
public:
  LoopbackSocket() = default;
  ~LoopbackSocket() { Close(); }
  LoopbackSocket(const LoopbackSocket&) = delete;
  LoopbackSocket& operator=(const LoopbackSocket&) = delete;

  bool Open(bool startListening, std::string& error) {
    socket_ = ::socket(AF_INET, SOCK_STREAM, IPPROTO_TCP);
    if (socket_ == INVALID_SOCKET) {
      error = "socket() failed: " + std::to_string(WSAGetLastError());
      return false;
    }

    sockaddr_in address{};
    address.sin_family = AF_INET;
    address.sin_port = 0;
    address.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    if (::bind(socket_, reinterpret_cast<const sockaddr*>(&address), sizeof(address)) == SOCKET_ERROR) {
      error = "bind() failed: " + std::to_string(WSAGetLastError());
      return false;
    }

    if (startListening && ::listen(socket_, 1) == SOCKET_ERROR) {
      error = "listen() failed: " + std::to_string(WSAGetLastError());
      return false;
    }

    sockaddr_in bound{};
    int length = sizeof(bound);
    if (::getsockname(socket_, reinterpret_cast<sockaddr*>(&bound), &length) == SOCKET_ERROR) {
      error = "getsockname() failed: " + std::to_string(WSAGetLastError());
      return false;
    }
    port_ = ntohs(bound.sin_port);
    return true;
  }

  void Close() {
    if (socket_ != INVALID_SOCKET) {
      ::closesocket(socket_);
      socket_ = INVALID_SOCKET;
    }
  }

  [[nodiscard]] std::uint16_t port() const { return port_; }

private:
  SOCKET socket_{INVALID_SOCKET};
  std::uint16_t port_{0};
};

} // namespace

TEST(SystemDetectorTests, IsTcpPortListening_DetectsLoopbackListener) {
  WinsockSession winsock;
  ASSERT_TRUE(winsock.started());

  LoopbackSocket listener;
  std::string error;
  ASSERT_TRUE(listener.Open(true, error)) << error;
  ASSERT_NE(listener.port(), 0);

  SystemDetector detector;
  EXPECT_TRUE(detector.IsTcpPortListening(listener.port()));
  EXPECT_TRUE(detector.IsTcpPortListening(listener.port())) << "stable across calls";

  // Closing a listening socket removes its LISTEN row from the TCP table.
  const std::uint16_t port = listener.port();
  listener.Close();
  EXPECT_FALSE(detector.IsTcpPortListening(port));
}

TEST(SystemDetectorTests, IsTcpPortListening_FalseForClosedPort) {
  WinsockSession winsock;
  ASSERT_TRUE(winsock.started());

  // Bound but not listening: the port is taken, yet nothing accepts connections on it.
  LoopbackSocket bound;
  std::string error;
  ASSERT_TRUE(bound.Open(false, error)) << error;
  ASSERT_NE(bound.port(), 0);

  SystemDetector detector;
  EXPECT_FALSE(detector.IsTcpPortListening(bound.port())) << "a bound socket without listen() is not a listener";

  const std::uint16_t port = bound.port();
  bound.Close();
  EXPECT_FALSE(detector.IsTcpPortListening(port)) << "a closed port has no listener";

  EXPECT_FALSE(detector.IsTcpPortListening(0)) << "port 0 is never reported as listening";
}

TEST(SystemDetectorTests, ProcessorArchitecture_IsKnownValue) {
  SystemDetector detector;
  const std::string architecture = detector.ProcessorArchitecture();

  EXPECT_TRUE(architecture == "x64" || architecture == "x86" || architecture == "arm64") << "unexpected value: " << architecture;
  EXPECT_EQ(detector.ProcessorArchitecture(), architecture) << "stable across calls";

#if defined(_WIN64)
  EXPECT_NE(architecture, "x86") << "a 64-bit test binary cannot be running on 32-bit Windows";
#endif

  if (architecture == "x64" || architecture == "arm64") {
    EXPECT_TRUE(detector.is64Bit());
  }
}

} // namespace ks::installer
