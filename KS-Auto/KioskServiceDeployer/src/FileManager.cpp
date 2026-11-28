#include "FileManager.h"

#include <Windows.h>
#include <aclapi.h>
#include <sddl.h>
#include <urlmon.h>

#include <filesystem>
#include <fstream>
#include <vector>

#pragma comment(lib, "urlmon.lib")

namespace ks::installer {

namespace {

std::string LastErrorToString(DWORD code) {
  LPWSTR buffer = nullptr;
  const DWORD flags = FORMAT_MESSAGE_ALLOCATE_BUFFER | FORMAT_MESSAGE_FROM_SYSTEM | FORMAT_MESSAGE_IGNORE_INSERTS;
  const DWORD len = FormatMessageW(flags, nullptr, code, MAKELANGID(LANG_NEUTRAL, SUBLANG_DEFAULT), reinterpret_cast<LPWSTR>(&buffer), 0, nullptr);
  if (len == 0 || buffer == nullptr) {
    return "Windows error " + std::to_string(code);
  }

  std::wstring wide(buffer, len);
  LocalFree(buffer);

  const int required = WideCharToMultiByte(CP_UTF8, 0, wide.c_str(), static_cast<int>(wide.size()), nullptr, 0, nullptr, nullptr);
  if (required <= 0) {
    return "Windows error " + std::to_string(code);
  }

  std::string out(static_cast<std::size_t>(required), '\0');
  const int written = WideCharToMultiByte(CP_UTF8, 0, wide.c_str(), static_cast<int>(wide.size()), out.data(), required, nullptr, nullptr);
  if (written <= 0) {
    return "Windows error " + std::to_string(code);
  }

  return out;
}

bool GetCurrentUserSid(std::vector<BYTE>& sidBuffer, std::string& error) {
  HANDLE token = nullptr;
  if (OpenProcessToken(GetCurrentProcess(), TOKEN_QUERY, &token) == FALSE) {
    error = "OpenProcessToken failed: " + LastErrorToString(GetLastError());
    return false;
  }

  DWORD size = 0;
  GetTokenInformation(token, TokenUser, nullptr, 0, &size);
  if (GetLastError() != ERROR_INSUFFICIENT_BUFFER || size == 0) {
    CloseHandle(token);
    error = "GetTokenInformation size probe failed: " + LastErrorToString(GetLastError());
    return false;
  }

  std::vector<BYTE> tokenBuffer(size);
  if (GetTokenInformation(token, TokenUser, tokenBuffer.data(), size, &size) == FALSE) {
    CloseHandle(token);
    error = "GetTokenInformation failed: " + LastErrorToString(GetLastError());
    return false;
  }

  const auto* tokenUser = reinterpret_cast<const TOKEN_USER*>(tokenBuffer.data());
  const DWORD sidLength = GetLengthSid(tokenUser->User.Sid);
  sidBuffer.resize(sidLength);

  if (CopySid(sidLength, sidBuffer.data(), tokenUser->User.Sid) == FALSE) {
    CloseHandle(token);
    error = "CopySid failed: " + LastErrorToString(GetLastError());
    return false;
  }

  CloseHandle(token);
  return true;
}

EXPLICIT_ACCESSW BuildGrantAccessEntry(PSID sid, DWORD permissions, TRUSTEE_TYPE trusteeType) {
  EXPLICIT_ACCESSW access{};
  access.grfAccessPermissions = permissions;
  access.grfAccessMode = SET_ACCESS;
  access.grfInheritance = SUB_CONTAINERS_AND_OBJECTS_INHERIT;
  access.Trustee.TrusteeForm = TRUSTEE_IS_SID;
  access.Trustee.TrusteeType = trusteeType;
  access.Trustee.ptstrName = static_cast<LPWSTR>(sid);
  return access;
}

// Replaces the DACL with a protected one: Administrators, SYSTEM and the current user get full control;
// with grantUsersRead, BUILTIN\Users additionally get read + execute.
bool ApplyProtectedDacl(const std::wstring& path, bool grantUsersRead, std::string& error) {
  SID_IDENTIFIER_AUTHORITY ntAuthority = SECURITY_NT_AUTHORITY;
  PSID adminSid = nullptr;
  PSID systemSid = nullptr;
  PSID usersSid = nullptr;

  if (!AllocateAndInitializeSid(&ntAuthority, 2, SECURITY_BUILTIN_DOMAIN_RID, DOMAIN_ALIAS_RID_ADMINS,
      0, 0, 0, 0, 0, 0, &adminSid)) {
    error = "AllocateAndInitializeSid(admin) failed: " + LastErrorToString(GetLastError());
    return false;
  }

  if (!AllocateAndInitializeSid(&ntAuthority, 1, SECURITY_LOCAL_SYSTEM_RID,
      0, 0, 0, 0, 0, 0, 0, &systemSid)) {
    FreeSid(adminSid);
    error = "AllocateAndInitializeSid(system) failed: " + LastErrorToString(GetLastError());
    return false;
  }

  if (grantUsersRead) {
    if (!AllocateAndInitializeSid(&ntAuthority, 2, SECURITY_BUILTIN_DOMAIN_RID, DOMAIN_ALIAS_RID_USERS,
        0, 0, 0, 0, 0, 0, &usersSid)) {
      FreeSid(adminSid);
      FreeSid(systemSid);
      error = "AllocateAndInitializeSid(users) failed: " + LastErrorToString(GetLastError());
      return false;
    }
  }

  auto freeSids = [&]() {
    FreeSid(adminSid);
    FreeSid(systemSid);
    if (usersSid != nullptr) {
      FreeSid(usersSid);
    }
  };

  std::vector<BYTE> userSidBuffer;
  if (!GetCurrentUserSid(userSidBuffer, error)) {
    freeSids();
    return false;
  }

  std::vector<EXPLICIT_ACCESSW> entries = {
    BuildGrantAccessEntry(adminSid, FILE_ALL_ACCESS, TRUSTEE_IS_GROUP),
    BuildGrantAccessEntry(systemSid, FILE_ALL_ACCESS, TRUSTEE_IS_USER),
    BuildGrantAccessEntry(userSidBuffer.data(), FILE_ALL_ACCESS, TRUSTEE_IS_USER),
  };
  if (grantUsersRead) {
    entries.push_back(BuildGrantAccessEntry(usersSid, GENERIC_READ | GENERIC_EXECUTE, TRUSTEE_IS_WELL_KNOWN_GROUP));
  }

  PACL dacl = nullptr;
  const DWORD daclResult = SetEntriesInAclW(static_cast<ULONG>(entries.size()), entries.data(), nullptr, &dacl);
  if (daclResult != ERROR_SUCCESS) {
    freeSids();
    error = "SetEntriesInAclW failed: " + std::to_string(daclResult);
    return false;
  }

  const DWORD secResult = SetNamedSecurityInfoW(
      const_cast<LPWSTR>(path.c_str()),
      SE_FILE_OBJECT,
      DACL_SECURITY_INFORMATION | PROTECTED_DACL_SECURITY_INFORMATION,
      nullptr,
      nullptr,
      dacl,
      nullptr);

  if (dacl != nullptr) {
    LocalFree(dacl);
  }
  freeSids();

  if (secResult != ERROR_SUCCESS) {
    error = "SetNamedSecurityInfoW failed: " + std::to_string(secResult);
    return false;
  }

  return true;
}

} // namespace

bool FileManager::CreateDirectoryRecursive(const std::wstring& path, std::string& error) const {
  std::error_code ec;
  std::filesystem::create_directories(path, ec);
  if (ec) {
    error = "create_directories failed: " + ec.message();
    return false;
  }
  return true;
}

bool FileManager::SetSecureACL(const std::wstring& path, std::string& error) const {
  return ApplyProtectedDacl(path, false, error);
}

bool FileManager::SetOwnerToAdministrators(const std::wstring& path, std::string& error) const {
  // An elevated administrator may assign BUILTIN\Administrators as owner without SeTakeOwnershipPrivilege,
  // but enabling it (best effort) also covers objects whose DACL denies WRITE_OWNER.
  HANDLE token = nullptr;
  if (OpenProcessToken(GetCurrentProcess(), TOKEN_ADJUST_PRIVILEGES | TOKEN_QUERY, &token) != FALSE) {
    TOKEN_PRIVILEGES privileges{};
    privileges.PrivilegeCount = 1;
    privileges.Privileges[0].Attributes = SE_PRIVILEGE_ENABLED;
    if (LookupPrivilegeValueW(nullptr, SE_TAKE_OWNERSHIP_NAME, &privileges.Privileges[0].Luid) != FALSE) {
      (void)AdjustTokenPrivileges(token, FALSE, &privileges, 0, nullptr, nullptr);
    }
    CloseHandle(token);
  }

  SID_IDENTIFIER_AUTHORITY ntAuthority = SECURITY_NT_AUTHORITY;
  PSID adminSid = nullptr;
  if (!AllocateAndInitializeSid(&ntAuthority, 2, SECURITY_BUILTIN_DOMAIN_RID, DOMAIN_ALIAS_RID_ADMINS,
      0, 0, 0, 0, 0, 0, &adminSid)) {
    error = "AllocateAndInitializeSid(admin) failed: " + LastErrorToString(GetLastError());
    return false;
  }

  const DWORD result = SetNamedSecurityInfoW(
      const_cast<LPWSTR>(path.c_str()),
      SE_FILE_OBJECT,
      OWNER_SECURITY_INFORMATION,
      adminSid,
      nullptr,
      nullptr,
      nullptr);
  FreeSid(adminSid);

  if (result != ERROR_SUCCESS) {
    error = "SetNamedSecurityInfoW(owner) failed: " + LastErrorToString(result);
    return false;
  }
  return true;
}

bool FileManager::IsOwnedByAdministratorsOrSystem(const std::wstring& path, bool& owned, std::string& error) const {
  owned = false;

  PSID ownerSid = nullptr;
  PSECURITY_DESCRIPTOR descriptor = nullptr;
  const DWORD result = GetNamedSecurityInfoW(
      path.c_str(),
      SE_FILE_OBJECT,
      OWNER_SECURITY_INFORMATION,
      &ownerSid,
      nullptr,
      nullptr,
      nullptr,
      &descriptor);
  if (result != ERROR_SUCCESS || ownerSid == nullptr) {
    if (descriptor != nullptr) {
      LocalFree(descriptor);
    }
    error = "GetNamedSecurityInfoW(owner) failed: " + LastErrorToString(result);
    return false;
  }

  SID_IDENTIFIER_AUTHORITY ntAuthority = SECURITY_NT_AUTHORITY;
  PSID adminSid = nullptr;
  PSID systemSid = nullptr;
  if (AllocateAndInitializeSid(&ntAuthority, 2, SECURITY_BUILTIN_DOMAIN_RID, DOMAIN_ALIAS_RID_ADMINS, 0, 0, 0, 0, 0, 0, &adminSid)
      && AllocateAndInitializeSid(&ntAuthority, 1, SECURITY_LOCAL_SYSTEM_RID, 0, 0, 0, 0, 0, 0, 0, &systemSid)) {
    owned = EqualSid(ownerSid, adminSid) != FALSE || EqualSid(ownerSid, systemSid) != FALSE;
  } else {
    error = "AllocateAndInitializeSid failed: " + LastErrorToString(GetLastError());
  }

  if (adminSid != nullptr) {
    FreeSid(adminSid);
  }
  if (systemSid != nullptr) {
    FreeSid(systemSid);
  }
  LocalFree(descriptor);
  return error.empty();
}

bool FileManager::SetReadableByUsersACL(const std::wstring& path, std::string& error) const {
  return ApplyProtectedDacl(path, true, error);
}

bool FileManager::WriteUTF8File(const std::wstring& path, const std::string& content, bool withBom, std::string& error) const {
  const std::filesystem::path target(path);
  const std::filesystem::path parent = target.parent_path();

  if (!parent.empty()) {
    if (!CreateDirectoryRecursive(parent.wstring(), error)) {
      return false;
    }
  }

  std::ofstream out(path, std::ios::binary | std::ios::out | std::ios::trunc);
  if (!out.is_open()) {
    error = "Unable to open file for writing.";
    return false;
  }

  if (withBom) {
    static constexpr unsigned char bom[] = {0xEF, 0xBB, 0xBF};
    out.write(reinterpret_cast<const char*>(bom), sizeof(bom));
  }

  out.write(content.data(), static_cast<std::streamsize>(content.size()));
  if (!out.good()) {
    error = "Write operation failed.";
    return false;
  }

  out.flush();
  return out.good();
}

bool FileManager::DownloadIfMissing(const std::wstring& url, const std::wstring& targetPath, std::string& error) const {
  if (std::filesystem::exists(targetPath)) {
    return true;
  }

  const std::filesystem::path target(targetPath);
  const std::filesystem::path parent = target.parent_path();
  if (!parent.empty()) {
    if (!CreateDirectoryRecursive(parent.wstring(), error)) {
      return false;
    }
  }

  const HRESULT hr = URLDownloadToFileW(nullptr, url.c_str(), targetPath.c_str(), 0, nullptr);
  if (FAILED(hr)) {
    error = "URLDownloadToFileW failed: HRESULT=" + std::to_string(static_cast<unsigned long>(hr));
    return false;
  }

  return true;
}

} // namespace ks::installer
