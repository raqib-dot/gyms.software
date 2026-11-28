@echo off
setlocal

cd /d "%~dp0"

set "TRAY_SCRIPT=%~dp0tray-kiosk-service.ps1"
if not exist "%TRAY_SCRIPT%" (
  echo [kiosk-service] tray script not found: "%TRAY_SCRIPT%"
  exit /b 1
)

start "" /b powershell.exe -NoProfile -ExecutionPolicy Bypass -STA -WindowStyle Hidden -File "%TRAY_SCRIPT%"
exit /b 0
