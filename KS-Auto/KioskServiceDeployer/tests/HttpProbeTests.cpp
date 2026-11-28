// Winsock must precede <Windows.h> (pulled in by HttpProbe.h); WIN32_LEAN_AND_MEAN is a global define.
#include <winsock2.h>
#include <ws2tcpip.h>

#include "HttpProbe.h"

#include <gtest/gtest.h>

#include <cstddef>
#include <cstdint>
#include <mutex>
#include <string>
#include <thread>
#include <utility>
#include <vector>

namespace ks::installer {

namespace {

constexpr DWORD kProbeTimeoutMs = 2000;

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

// Binds 127.0.0.1:0 and reports the port the stack picked.
bool BindLoopback(SOCKET socketHandle, std::uint16_t& portOut, std::string& error) {
  sockaddr_in address{};
  address.sin_family = AF_INET;
  address.sin_port = 0;
  address.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
  if (::bind(socketHandle, reinterpret_cast<const sockaddr*>(&address), sizeof(address)) == SOCKET_ERROR) {
    error = "bind() failed: " + std::to_string(WSAGetLastError());
    return false;
  }

  sockaddr_in bound{};
  int length = sizeof(bound);
  if (::getsockname(socketHandle, reinterpret_cast<sockaddr*>(&bound), &length) == SOCKET_ERROR) {
    error = "getsockname() failed: " + std::to_string(WSAGetLastError());
    return false;
  }
  portOut = ntohs(bound.sin_port);
  return true;
}

// Serves exactly one HTTP/1.1 exchange on an ephemeral loopback port from a background thread and
// keeps the request text for assertions.
class OneShotHttpServer {
public:
  explicit OneShotHttpServer(std::string response) : response_(std::move(response)) {}
  ~OneShotHttpServer() { Stop(); }
  OneShotHttpServer(const OneShotHttpServer&) = delete;
  OneShotHttpServer& operator=(const OneShotHttpServer&) = delete;

  bool Start(std::string& error) {
    listener_ = ::socket(AF_INET, SOCK_STREAM, IPPROTO_TCP);
    if (listener_ == INVALID_SOCKET) {
      error = "socket() failed: " + std::to_string(WSAGetLastError());
      return false;
    }
    if (!BindLoopback(listener_, port_, error)) {
      return false;
    }
    if (::listen(listener_, 1) == SOCKET_ERROR) {
      error = "listen() failed: " + std::to_string(WSAGetLastError());
      return false;
    }

    const SOCKET listener = listener_;
    thread_ = std::thread([this, listener]() { Serve(listener); });
    return true;
  }

  // Closing the listener unblocks accept() in the thread, so Stop never hangs.
  void Stop() {
    if (listener_ != INVALID_SOCKET) {
      ::closesocket(listener_);
      listener_ = INVALID_SOCKET;
    }
    if (thread_.joinable()) {
      thread_.join();
    }
  }

  [[nodiscard]] std::uint16_t port() const { return port_; }

  [[nodiscard]] std::string request() const {
    std::lock_guard<std::mutex> lock(mutex_);
    return request_;
  }

private:
  void Serve(SOCKET listener) {
    const SOCKET client = ::accept(listener, nullptr, nullptr);
    if (client == INVALID_SOCKET) {
      return;
    }

    DWORD receiveTimeoutMs = kProbeTimeoutMs;
    ::setsockopt(client, SOL_SOCKET, SO_RCVTIMEO, reinterpret_cast<const char*>(&receiveTimeoutMs), sizeof(receiveTimeoutMs));

    std::string request;
    char buffer[4096];
    while (request.find("\r\n\r\n") == std::string::npos) {
      const int received = ::recv(client, buffer, static_cast<int>(sizeof(buffer)), 0);
      if (received <= 0) {
        break;
      }
      request.append(buffer, static_cast<std::size_t>(received));
    }
    {
      std::lock_guard<std::mutex> lock(mutex_);
      request_ = request;
    }

    std::size_t sent = 0;
    while (sent < response_.size()) {
      const int written = ::send(client, response_.data() + sent, static_cast<int>(response_.size() - sent), 0);
      if (written <= 0) {
        break;
      }
      sent += static_cast<std::size_t>(written);
    }
    ::shutdown(client, SD_SEND);
    ::closesocket(client);
  }

  std::string response_;
  SOCKET listener_{INVALID_SOCKET};
  std::uint16_t port_{0};
  std::thread thread_;
  mutable std::mutex mutex_;
  std::string request_;
};

std::string HttpResponseText(int status, const char* reason, const std::string& body) {
  return "HTTP/1.1 " + std::to_string(status) + " " + reason + "\r\n"
      + "Content-Type: application/json\r\n"
      + "Content-Length: " + std::to_string(body.size()) + "\r\n"
      + "Connection: close\r\n"
      + "\r\n"
      + body;
}

std::wstring LoopbackUrl(std::uint16_t port, const wchar_t* path) {
  return L"http://127.0.0.1:" + std::to_wstring(static_cast<unsigned>(port)) + path;
}

} // namespace

TEST(HttpProbeTests, Get_Returns200AndBody) {
  WinsockSession winsock;
  ASSERT_TRUE(winsock.started());

  const std::string body = R"({"status":"ok","mqtt_connected":true})";
  OneShotHttpServer server(HttpResponseText(200, "OK", body));
  std::string error;
  ASSERT_TRUE(server.Start(error)) << error;

  HttpProbe probe;
  HttpResponse response;
  const std::vector<std::pair<std::wstring, std::wstring>> headers{{L"Authorization", L"Bearer test-engine-key"}};
  ASSERT_TRUE(probe.Get(LoopbackUrl(server.port(), L"/health"), headers, kProbeTimeoutMs, response, error)) << error;

  EXPECT_EQ(response.status, 200);
  EXPECT_EQ(response.body, body);

  server.Stop();
  const std::string request = server.request();
  EXPECT_NE(request.find("GET /health HTTP/1.1\r\n"), std::string::npos) << request;
  EXPECT_NE(request.find("Authorization: Bearer test-engine-key\r\n"), std::string::npos) << request;
  EXPECT_NE(request.find("Host: 127.0.0.1"), std::string::npos) << request;
}

TEST(HttpProbeTests, Get_Returns401) {
  WinsockSession winsock;
  ASSERT_TRUE(winsock.started());

  const std::string body = R"({"error":"unauthorized"})";
  OneShotHttpServer server(HttpResponseText(401, "Unauthorized", body));
  std::string error;
  ASSERT_TRUE(server.Start(error)) << error;

  HttpProbe probe;
  HttpResponse response;
  ASSERT_TRUE(probe.Get(LoopbackUrl(server.port(), L"/health"), {}, kProbeTimeoutMs, response, error))
      << error << " (a 401 is a successful probe; only transport failures return false)";

  EXPECT_EQ(response.status, 401);
  EXPECT_EQ(response.body, body);

  server.Stop();
  const std::string request = server.request();
  EXPECT_NE(request.find("GET /health HTTP/1.1\r\n"), std::string::npos) << request;
  EXPECT_EQ(request.find("Authorization:"), std::string::npos) << "no header was requested: " << request;
}

TEST(HttpProbeTests, Get_ConnectionRefusedIsError) {
  WinsockSession winsock;
  ASSERT_TRUE(winsock.started());

  // Bind and immediately close a loopback socket: the stack just handed out this port, so nothing listens on it.
  std::uint16_t port = 0;
  {
    const SOCKET probeSocket = ::socket(AF_INET, SOCK_STREAM, IPPROTO_TCP);
    ASSERT_NE(probeSocket, INVALID_SOCKET);
    std::string bindError;
    const bool bound = BindLoopback(probeSocket, port, bindError);
    ::closesocket(probeSocket);
    ASSERT_TRUE(bound) << bindError;
  }
  ASSERT_NE(port, 0);

  HttpProbe probe;
  HttpResponse response;
  std::string error;
  EXPECT_FALSE(probe.Get(LoopbackUrl(port, L"/health"), {}, kProbeTimeoutMs, response, error));
  EXPECT_FALSE(error.empty());
  EXPECT_NE(error.find("WinHTTP error"), std::string::npos) << error;
  EXPECT_EQ(response.status, 0);
  EXPECT_TRUE(response.body.empty());

  // A scheme WinHTTP cannot probe is an error too, without touching the network.
  EXPECT_FALSE(probe.Get(L"ftp://127.0.0.1/health", {}, kProbeTimeoutMs, response, error));
  EXPECT_FALSE(error.empty());
}

} // namespace ks::installer
