#pragma once

// Product-wide literals for the Gym Kiosk Service zero-touch deployer.
// Every other translation unit takes its names, paths and marker strings from here.

namespace ks::installer::product {

inline constexpr wchar_t kServiceNameDefault[]        = L"GymKioskService";
inline constexpr char    kServiceNameDefaultUtf8[]    = "GymKioskService";
inline constexpr wchar_t kInstallPathDefault[]        = L"C:\\GymKioskService";
inline constexpr wchar_t kProgramDataDir[]            = L"C:\\ProgramData\\KioskServiceInstaller";
inline constexpr wchar_t kMetadataFileName[]          = L"last_install.json";
inline constexpr wchar_t kSdkMarkerFileName[]         = L"sdk_installed.marker";
inline constexpr wchar_t kInstallLogFileName[]        = L"install.log";
inline constexpr wchar_t kLegacyMetadataPath[]        = L"C:\\ProgramData\\FingerprintInstaller\\last_install.json";
inline constexpr wchar_t kInstallerExecutable[]       = L"KioskServiceInstaller.exe";
inline constexpr wchar_t kServiceHostExecutable[]     = L"GymKioskServiceHost.exe";
inline constexpr char    kServiceHostOwnershipMarker[]= "gymkioskservicehost.exe";
inline constexpr wchar_t kServiceHostConfigName[]     = L"service-host.json";
inline constexpr wchar_t kTrayConfigName[]            = L"tray-config.json";
inline constexpr wchar_t kServiceEntryScript[]        = L"src\\index.mjs";
inline constexpr char    kServiceEntryScriptLogical[] = "src/index.mjs";
inline constexpr wchar_t kTrayScriptRelative[]        = L"scripts\\tray-kiosk-service.ps1";
inline constexpr wchar_t kTrayLauncherRelative[]      = L"scripts\\start-kiosk-tray.bat";
inline constexpr wchar_t kHostStdoutLogRelative[]     = L"logs\\service-stdout.log";
inline constexpr wchar_t kServiceDescription[]        = L"Gyms Software kiosk service: fingerprint scanner engine, turnstile relay gateway and offline database sync.";
inline constexpr wchar_t kPackageKeyEnvVar[]          = L"KS_DEPLOYER_KEY_B64";
inline constexpr wchar_t kEventSourceName[]           = L"KioskServiceInstaller";
inline constexpr wchar_t kCloudflaredServiceName[]    = L"cloudflared";
inline constexpr wchar_t kMosquittoServiceName[]      = L"mosquitto";
inline constexpr char    kChocoPackageNode[]          = "nodejs-lts";
inline constexpr char    kChocoPackageCloudflared[]   = "cloudflared";
inline constexpr char    kChocoPackageMosquitto[]     = "mosquitto";
// Offline database (components.database): MySQL, PHP and Caddy from Chocolatey, the Gyms Software app
// from offline-app.zip beside the installer, and a second service that serves the app to the tablets.
inline constexpr char    kChocoPackageMysql[]         = "mysql";
inline constexpr char    kChocoPackagePhp[]           = "php";
inline constexpr char    kChocoPackageCaddy[]         = "caddy";
inline constexpr wchar_t kMysqlServiceName[]          = L"MySQL";
inline constexpr wchar_t kHubAppArchiveName[]         = L"offline-app.zip";
inline constexpr char    kHubAppArchiveNameUtf8[]     = "offline-app.zip";
inline constexpr wchar_t kHubAppDirDefault[]          = L"C:\\GymSoftware\\app";
inline constexpr wchar_t kHubWebServiceSuffix[]       = L"-Web";
inline constexpr wchar_t kHubWebHostDirRelative[]     = L"hub";
inline constexpr wchar_t kHubCaddyfileName[]          = L"Caddyfile";
inline constexpr wchar_t kHubWebStdoutLogRelative[]   = L"logs\\hub-web-stdout.log";
inline constexpr wchar_t kHubAppArchiveMarkerName[]   = L".offline-app.sha256";
inline constexpr wchar_t kHubActivateScriptName[]     = L"Activate-OfflineHub.ps1";
inline constexpr wchar_t kHubActivateLauncherName[]   = L"Activate-OfflineHub.bat";
inline constexpr wchar_t kHubWebServiceDescription[]  = L"Gyms Software offline hub: serves the gym's app to the kiosk tablets on the LAN (Caddy + PHP).";
inline constexpr const wchar_t* kLegacyFingerprintServiceNames[] = { L"FingerprintService", L"GymFingerprintService", L"GymFingerprintSvc" };
inline constexpr char    kLegacyServiceHostMarker[]   = "gymfingerprintservicehost.exe";
inline constexpr wchar_t kLegacyTrayScriptName[]      = L"tray-fingerprint-service.ps1";
inline constexpr wchar_t kSuccessMarkerName[]         = L".install_success";
inline constexpr const wchar_t* kUninstallScriptNames[] = { L"Uninstall-GymKioskService.ps1", L"Uninstall-GymKioskService.bat" };
inline constexpr wchar_t kDesktopShortcutName[]       = L"Gym Kiosk Service.lnk";

} // namespace ks::installer::product
