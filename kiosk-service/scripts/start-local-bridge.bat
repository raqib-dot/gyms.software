@echo off
REM Kiosk service - local bridge mode
REM Use this when the USB scanner is on this PC and the gym software runs on a remote server.
REM It shows this PC's IP addresses so you can point the server's KIOSK_FINGERPRINT_WS_URL at it.

cd /d "%~dp0.."

echo ========================================
echo Gyms Software - Kiosk Service
echo Local Bridge Mode
echo ========================================
echo.

REM Check if .env exists
if not exist ".env" (
    echo [ERROR] .env file not found in %CD%
    echo.
    echo Create it from the example:
    echo   copy .env.example .env
    echo.
    echo Then edit .env and set:
    echo   FINGERPRINT_SERVICE_HOST=0.0.0.0
    echo   FINGERPRINT_SERVICE_PORT=8765
    echo   FINGERPRINT_ENGINE_API_KEY=^<a shared secret^>
    echo.
    pause
    exit /b 1
)

REM Display current configuration
echo Configuration:
echo ---------------
findstr /c:"FINGERPRINT_SERVICE_ENABLED" .env
findstr /c:"FINGERPRINT_SERVICE_HOST" .env
findstr /c:"FINGERPRINT_SERVICE_PORT" .env
findstr /c:"RELAY_GATEWAY_ENABLED" .env
echo.

REM Get local IP address
echo Your Local IP Addresses:
echo ------------------------
ipconfig | findstr /c:"IPv4"
echo.
echo Copy one of these IPs and configure your remote server with:
echo   KIOSK_FINGERPRINT_WS_URL=ws://YOUR_IP:8765
echo.

echo Starting kiosk service...
echo Press Ctrl+C to stop the service
echo.

node src\index.mjs

REM If service exits with error
if errorlevel 1 (
    echo.
    echo [ERROR] Service failed to start!
    echo.
    echo Common issues:
    echo   - Port 8765, 8766 or 8787 already in use
    echo   - FINGERPRINT_ENGINE_API_KEY not set in .env
    echo   - Scanner not connected or drivers not installed
    echo.
    echo Check the error message above and logs\kiosk-service-*.log for details.
    echo.
    pause
)
