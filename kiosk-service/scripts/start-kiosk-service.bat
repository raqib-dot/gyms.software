@echo off
setlocal

REM Runs the kiosk service once and exits with node's exit code.
REM Task Scheduler should restart it on failure (see README.md, "Auto-start on Windows").

REM Work from the kiosk-service folder (one level above this scripts folder)
cd /d "%~dp0.."

REM Pick node executable (Task Scheduler often has a minimal PATH)
set "NODE_EXE=node"
if exist "%ProgramFiles%\nodejs\node.exe" set "NODE_EXE=%ProgramFiles%\nodejs\node.exe"

echo [kiosk-service] starting at %DATE% %TIME%
"%NODE_EXE%" "%~dp0..\src\index.mjs"

set "EXITCODE=%ERRORLEVEL%"
echo [kiosk-service] exited with code %EXITCODE% at %DATE% %TIME%

exit /b %EXITCODE%
