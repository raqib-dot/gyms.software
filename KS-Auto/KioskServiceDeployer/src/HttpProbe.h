#pragma once

#include <Windows.h>

#include <string>
#include <utility>
#include <vector>

namespace ks::installer {

struct HttpResponse {
  int status{0};
  std::string body;
};

// Minimal WinHTTP GET used for the component health probes. Direct connections only
// (WINHTTP_ACCESS_TYPE_NO_PROXY): every probe targets a loopback or LAN listener.
// A non-2xx status is still a successful probe (reported through `out.status`); only
// transport failures (connection refused, timeout, bad URL) return false.
class HttpProbe {
public:
  [[nodiscard]] bool Get(
      const std::wstring& url,
      const std::vector<std::pair<std::wstring, std::wstring>>& headers,
      DWORD timeoutMs,
      HttpResponse& out,
      std::string& error) const;
};

} // namespace ks::installer
