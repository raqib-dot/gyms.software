#include "HttpProbe.h"

#include <winhttp.h>

#include <climits>
#include <string>

namespace ks::installer {

namespace {

constexpr std::size_t kMaxBodyBytes = 1024 * 1024;

std::string DescribeWinHttpError(const char* stage, DWORD code) {
  std::string message = std::string(stage) + " failed (WinHTTP error " + std::to_string(code);
  switch (code) {
    case ERROR_WINHTTP_CANNOT_CONNECT:
      message += ": connection refused";
      break;
    case ERROR_WINHTTP_TIMEOUT:
      message += ": timed out";
      break;
    case ERROR_WINHTTP_CONNECTION_ERROR:
      message += ": connection reset";
      break;
    case ERROR_WINHTTP_NAME_NOT_RESOLVED:
      message += ": host name not resolved";
      break;
    case ERROR_WINHTTP_INVALID_URL:
    case ERROR_WINHTTP_UNRECOGNIZED_SCHEME:
      message += ": invalid URL";
      break;
    case ERROR_WINHTTP_INVALID_SERVER_RESPONSE:
      message += ": invalid server response";
      break;
    default:
      break;
  }
  message += ").";
  return message;
}

class InternetHandle {
public:
  InternetHandle() = default;
  explicit InternetHandle(HINTERNET handle) : handle_(handle) {}
  ~InternetHandle() {
    if (handle_ != nullptr) {
      WinHttpCloseHandle(handle_);
    }
  }

  InternetHandle(const InternetHandle&) = delete;
  InternetHandle& operator=(const InternetHandle&) = delete;

  [[nodiscard]] HINTERNET get() const { return handle_; }
  [[nodiscard]] bool valid() const { return handle_ != nullptr; }

private:
  HINTERNET handle_{nullptr};
};

} // namespace

bool HttpProbe::Get(
    const std::wstring& url,
    const std::vector<std::pair<std::wstring, std::wstring>>& headers,
    DWORD timeoutMs,
    HttpResponse& out,
    std::string& error) const {
  out = HttpResponse{};
  error.clear();

  wchar_t hostBuffer[256]{};
  wchar_t pathBuffer[2048]{};
  wchar_t extraBuffer[2048]{};

  URL_COMPONENTS components{};
  components.dwStructSize = sizeof(components);
  components.lpszHostName = hostBuffer;
  components.dwHostNameLength = static_cast<DWORD>(sizeof(hostBuffer) / sizeof(hostBuffer[0]));
  components.lpszUrlPath = pathBuffer;
  components.dwUrlPathLength = static_cast<DWORD>(sizeof(pathBuffer) / sizeof(pathBuffer[0]));
  components.lpszExtraInfo = extraBuffer;
  components.dwExtraInfoLength = static_cast<DWORD>(sizeof(extraBuffer) / sizeof(extraBuffer[0]));

  if (WinHttpCrackUrl(url.c_str(), static_cast<DWORD>(url.size()), 0, &components) == FALSE) {
    error = DescribeWinHttpError("URL parse", GetLastError());
    return false;
  }

  const bool secure = components.nScheme == INTERNET_SCHEME_HTTPS;
  if (!secure && components.nScheme != INTERNET_SCHEME_HTTP) {
    error = "Unsupported URL scheme; only http and https can be probed.";
    return false;
  }

  std::wstring requestPath(pathBuffer, components.dwUrlPathLength);
  requestPath.append(extraBuffer, components.dwExtraInfoLength);
  if (requestPath.empty()) {
    requestPath = L"/";
  }

  InternetHandle session(WinHttpOpen(
      L"KioskServiceInstaller/3.0",
      WINHTTP_ACCESS_TYPE_NO_PROXY,
      WINHTTP_NO_PROXY_NAME,
      WINHTTP_NO_PROXY_BYPASS,
      0));
  if (!session.valid()) {
    error = DescribeWinHttpError("WinHttpOpen", GetLastError());
    return false;
  }

  const int timeout = timeoutMs > static_cast<DWORD>(INT_MAX) ? INT_MAX : static_cast<int>(timeoutMs);
  if (WinHttpSetTimeouts(session.get(), timeout, timeout, timeout, timeout) == FALSE) {
    error = DescribeWinHttpError("WinHttpSetTimeouts", GetLastError());
    return false;
  }

  const std::wstring hostName(hostBuffer, components.dwHostNameLength);
  InternetHandle connection(WinHttpConnect(session.get(), hostName.c_str(), components.nPort, 0));
  if (!connection.valid()) {
    error = DescribeWinHttpError("WinHttpConnect", GetLastError());
    return false;
  }

  InternetHandle request(WinHttpOpenRequest(
      connection.get(),
      L"GET",
      requestPath.c_str(),
      nullptr,
      WINHTTP_NO_REFERER,
      WINHTTP_DEFAULT_ACCEPT_TYPES,
      secure ? WINHTTP_FLAG_SECURE : 0));
  if (!request.valid()) {
    error = DescribeWinHttpError("WinHttpOpenRequest", GetLastError());
    return false;
  }

  for (const auto& [name, value] : headers) {
    if (name.empty()) {
      continue;
    }
    const std::wstring line = name + L": " + value;
    if (WinHttpAddRequestHeaders(
            request.get(),
            line.c_str(),
            static_cast<DWORD>(line.size()),
            WINHTTP_ADDREQ_FLAG_ADD | WINHTTP_ADDREQ_FLAG_REPLACE) == FALSE) {
      error = DescribeWinHttpError("WinHttpAddRequestHeaders", GetLastError());
      return false;
    }
  }

  if (WinHttpSendRequest(
          request.get(),
          WINHTTP_NO_ADDITIONAL_HEADERS,
          0,
          WINHTTP_NO_REQUEST_DATA,
          0,
          0,
          0) == FALSE) {
    error = DescribeWinHttpError("HTTP request", GetLastError());
    return false;
  }

  if (WinHttpReceiveResponse(request.get(), nullptr) == FALSE) {
    error = DescribeWinHttpError("HTTP response", GetLastError());
    return false;
  }

  DWORD statusCode = 0;
  DWORD statusSize = sizeof(statusCode);
  if (WinHttpQueryHeaders(
          request.get(),
          WINHTTP_QUERY_STATUS_CODE | WINHTTP_QUERY_FLAG_NUMBER,
          WINHTTP_HEADER_NAME_BY_INDEX,
          &statusCode,
          &statusSize,
          WINHTTP_NO_HEADER_INDEX) == FALSE) {
    error = DescribeWinHttpError("HTTP status query", GetLastError());
    return false;
  }
  out.status = static_cast<int>(statusCode);

  for (;;) {
    DWORD available = 0;
    if (WinHttpQueryDataAvailable(request.get(), &available) == FALSE) {
      error = DescribeWinHttpError("HTTP body read", GetLastError());
      return false;
    }
    if (available == 0) {
      break;
    }

    std::string chunk(static_cast<std::size_t>(available), '\0');
    DWORD read = 0;
    if (WinHttpReadData(request.get(), chunk.data(), available, &read) == FALSE) {
      error = DescribeWinHttpError("HTTP body read", GetLastError());
      return false;
    }
    if (read == 0) {
      break;
    }
    chunk.resize(static_cast<std::size_t>(read));
    out.body += chunk;

    if (out.body.size() >= kMaxBodyBytes) {
      break;
    }
  }

  return true;
}

} // namespace ks::installer
