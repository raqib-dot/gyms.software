#pragma once

#include <string>

namespace ks::installer {

class FileManager {
public:
  [[nodiscard]] bool CreateDirectoryRecursive(const std::wstring& path, std::string& error) const;
  // Protected DACL: Administrators, SYSTEM and the current user get full control; nobody else has access.
  [[nodiscard]] bool SetSecureACL(const std::wstring& path, std::string& error) const;
  // SetSecureACL plus BUILTIN\Users read + execute (inherited), so the tray running as the kiosk user can read the install folder.
  [[nodiscard]] bool SetReadableByUsersACL(const std::wstring& path, std::string& error) const;
  // Makes BUILTIN\Administrators the owner, so a folder pre-created by a standard user (C:\ProgramData lets
  // any user create sub-folders) cannot be re-opened by that user after the DACL is tightened.
  [[nodiscard]] bool SetOwnerToAdministrators(const std::wstring& path, std::string& error) const;
  // True when the owner SID is BUILTIN\Administrators or NT AUTHORITY\SYSTEM.
  [[nodiscard]] bool IsOwnedByAdministratorsOrSystem(const std::wstring& path, bool& owned, std::string& error) const;
  [[nodiscard]] bool WriteUTF8File(const std::wstring& path, const std::string& content, bool withBom, std::string& error) const;
  [[nodiscard]] bool DownloadIfMissing(const std::wstring& url, const std::wstring& targetPath, std::string& error) const;
};

} // namespace ks::installer
