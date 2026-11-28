#include "SystemDetector.h"

// Winsock and IP Helper must come before <Windows.h>.
#include <winsock2.h>
#include <ws2tcpip.h>
#include <iphlpapi.h>

#include <Windows.h>

#include <VersionHelpers.h>

#include <vector>

namespace ks::installer {

namespace {

using RtlGetVersionFn = LONG(WINAPI*)(PRTL_OSVERSIONINFOW);
using IsWow64Process2Fn = BOOL(WINAPI*)(HANDLE, USHORT*, USHORT*);

constexpr int kTcpTableAttempts = 3;

bool TableHasListener(ULONG family, std::uint16_t port) {
  ULONG size = 0;
  std::vector<unsigned char> buffer;

  DWORD rc = GetExtendedTcpTable(nullptr, &size, FALSE, family, TCP_TABLE_OWNER_PID_LISTENER, 0);
  if (rc != ERROR_INSUFFICIENT_BUFFER && rc != NO_ERROR) {
    return false;
  }

  for (int attempt = 0; attempt < kTcpTableAttempts; ++attempt) {
    buffer.assign(size == 0 ? 1 : static_cast<std::size_t>(size), 0);
    rc = GetExtendedTcpTable(buffer.data(), &size, FALSE, family, TCP_TABLE_OWNER_PID_LISTENER, 0);
    if (rc == NO_ERROR) {
      break;
    }
    if (rc != ERROR_INSUFFICIENT_BUFFER) {
      return false;
    }
  }
  if (rc != NO_ERROR) {
    return false;
  }

  if (family == AF_INET) {
    const auto* table = reinterpret_cast<const MIB_TCPTABLE_OWNER_PID*>(buffer.data());
    for (DWORD i = 0; i < table->dwNumEntries; ++i) {
      const MIB_TCPROW_OWNER_PID& row = table->table[i];
      if (row.dwState != MIB_TCP_STATE_LISTEN) {
        continue;
      }
      if (ntohs(static_cast<u_short>(row.dwLocalPort)) == port) {
        return true;
      }
    }
    return false;
  }

  const auto* table = reinterpret_cast<const MIB_TCP6TABLE_OWNER_PID*>(buffer.data());
  for (DWORD i = 0; i < table->dwNumEntries; ++i) {
    const MIB_TCP6ROW_OWNER_PID& row = table->table[i];
    if (row.dwState != MIB_TCP_STATE_LISTEN) {
      continue;
    }
    if (ntohs(static_cast<u_short>(row.dwLocalPort)) == port) {
      return true;
    }
  }
  return false;
}

} // namespace

bool SystemDetector::isAdmin() const {
  SID_IDENTIFIER_AUTHORITY authority = SECURITY_NT_AUTHORITY;
  PSID adminGroup = nullptr;

  if (!AllocateAndInitializeSid(&authority, 2, SECURITY_BUILTIN_DOMAIN_RID, DOMAIN_ALIAS_RID_ADMINS,
      0, 0, 0, 0, 0, 0, &adminGroup)) {
    return false;
  }

  BOOL isMember = FALSE;
  const BOOL check = CheckTokenMembership(nullptr, adminGroup, &isMember);
  FreeSid(adminGroup);

  if (check == FALSE) {
    return false;
  }

  return isMember == TRUE;
}

bool SystemDetector::is64Bit() const {
#if defined(_WIN64)
  return true;
#else
  USHORT processMachine = 0;
  USHORT nativeMachine = 0;

  const HMODULE kernel = GetModuleHandleW(L"kernel32.dll");
  const auto fn = reinterpret_cast<IsWow64Process2Fn>(GetProcAddress(kernel, "IsWow64Process2"));

  if (fn != nullptr) {
    if (fn(GetCurrentProcess(), &processMachine, &nativeMachine) == TRUE) {
      return nativeMachine == IMAGE_FILE_MACHINE_AMD64 || nativeMachine == IMAGE_FILE_MACHINE_ARM64;
    }
  }

  BOOL wow64 = FALSE;
  if (IsWow64Process(GetCurrentProcess(), &wow64) == FALSE) {
    return false;
  }
  return wow64 == TRUE;
#endif
}

std::wstring SystemDetector::GetWindowsVersion() const {
  OSVERSIONINFOW info{};
  info.dwOSVersionInfoSize = sizeof(info);

  const HMODULE ntdll = GetModuleHandleW(L"ntdll.dll");
  if (ntdll == nullptr) {
    return L"Unknown Windows version";
  }

  const auto rtlGetVersion = reinterpret_cast<RtlGetVersionFn>(GetProcAddress(ntdll, "RtlGetVersion"));
  if (rtlGetVersion == nullptr || rtlGetVersion(&info) != 0) {
    return L"Unknown Windows version";
  }

  std::wstring version = L"Windows " + std::to_wstring(info.dwMajorVersion)
      + L"." + std::to_wstring(info.dwMinorVersion)
      + L" (Build " + std::to_wstring(info.dwBuildNumber) + L")";
  return version;
}

std::uint64_t SystemDetector::GetFreeDiskSpace(const std::wstring& path) const {
  ULARGE_INTEGER freeBytesAvailable{};
  ULARGE_INTEGER totalBytes{};
  ULARGE_INTEGER totalFreeBytes{};

  if (GetDiskFreeSpaceExW(path.c_str(), &freeBytesAvailable, &totalBytes, &totalFreeBytes) == FALSE) {
    return 0;
  }

  return static_cast<std::uint64_t>(freeBytesAvailable.QuadPart);
}

std::string SystemDetector::ProcessorArchitecture() const {
  const HMODULE kernel = GetModuleHandleW(L"kernel32.dll");
  if (kernel != nullptr) {
    const auto fn = reinterpret_cast<IsWow64Process2Fn>(GetProcAddress(kernel, "IsWow64Process2"));
    if (fn != nullptr) {
      USHORT processMachine = 0;
      USHORT nativeMachine = 0;
      if (fn(GetCurrentProcess(), &processMachine, &nativeMachine) == TRUE) {
        switch (nativeMachine) {
          case IMAGE_FILE_MACHINE_AMD64:
            return "x64";
          case IMAGE_FILE_MACHINE_I386:
            return "x86";
          case IMAGE_FILE_MACHINE_ARM64:
            return "arm64";
          default:
            break;
        }
      }
    }
  }

  SYSTEM_INFO info{};
  GetNativeSystemInfo(&info);
  switch (info.wProcessorArchitecture) {
    case PROCESSOR_ARCHITECTURE_AMD64:
      return "x64";
    case PROCESSOR_ARCHITECTURE_INTEL:
      return "x86";
    case PROCESSOR_ARCHITECTURE_ARM64:
      return "arm64";
    default:
      break;
  }

  return is64Bit() ? "x64" : "x86";
}

bool SystemDetector::IsTcpPortListening(std::uint16_t port) const {
  if (port == 0) {
    return false;
  }
  return TableHasListener(AF_INET, port) || TableHasListener(AF_INET6, port);
}

} // namespace ks::installer

namespace ks::installer {

std::vector<std::string> SystemDetector::LocalIpv4Addresses() const {
  std::vector<std::string> addresses;
  ULONG size = 16 * 1024;
  std::vector<unsigned char> buffer;
  ULONG result = ERROR_BUFFER_OVERFLOW;
  for (int attempt = 0; attempt < 3 && result == ERROR_BUFFER_OVERFLOW; ++attempt) {
    buffer.resize(size);
    result = GetAdaptersAddresses(AF_INET, GAA_FLAG_SKIP_ANYCAST | GAA_FLAG_SKIP_MULTICAST | GAA_FLAG_SKIP_DNS_SERVER,
                                  nullptr, reinterpret_cast<IP_ADAPTER_ADDRESSES*>(buffer.data()), &size);
  }
  if (result != NO_ERROR) {
    return addresses;
  }

  for (auto* adapter = reinterpret_cast<IP_ADAPTER_ADDRESSES*>(buffer.data()); adapter != nullptr; adapter = adapter->Next) {
    if (adapter->OperStatus != IfOperStatusUp || adapter->IfType == IF_TYPE_SOFTWARE_LOOPBACK) {
      continue;
    }
    for (auto* unicast = adapter->FirstUnicastAddress; unicast != nullptr; unicast = unicast->Next) {
      if (unicast->Address.lpSockaddr == nullptr || unicast->Address.lpSockaddr->sa_family != AF_INET) {
        continue;
      }
      const auto* ipv4 = reinterpret_cast<const sockaddr_in*>(unicast->Address.lpSockaddr);
      char text[INET_ADDRSTRLEN]{};
      if (InetNtopA(AF_INET, &ipv4->sin_addr, text, sizeof(text)) != nullptr) {
        addresses.emplace_back(text);
      }
    }
  }
  return addresses;
}

} // namespace ks::installer
