@echo off
REM Start visitor-front production server, auto-restart when the process exits.
REM Output is appended to logs\service.log
REM Runs the bundled dist\server.mjs (npm run build); falls back to server\index.js when not built.
REM The entry is checked on every restart, so after replacing dist\ just restart the service.
REM Usage: start.bat [full path of node.exe]
REM   default: %ProgramFiles%\nodejs\node.exe, then node in PATH.
REM   The service runs as SYSTEM, so node installed per-user (nvm) is usually NOT found.
setlocal

cd /d "%~dp0..\.."
if not exist logs mkdir logs

set "NODE_EXE=%~1"
if not "%NODE_EXE%"=="" if not exist "%NODE_EXE%" (
  echo [%date% %time%] node not found: %NODE_EXE% , trying system node >> logs\service.log
  set "NODE_EXE="
)
if "%NODE_EXE%"=="" if exist "%ProgramFiles%\nodejs\node.exe" set "NODE_EXE=%ProgramFiles%\nodejs\node.exe"
if "%NODE_EXE%"=="" (
  where node > nul 2>&1 && set "NODE_EXE=node"
)
if "%NODE_EXE%"=="" (
  echo [%date% %time%] ERROR: node.exe not found. Install Node.js LTS system-wide to "%ProgramFiles%\nodejs" ^(not nvm^), then run scripts\windows\install-task.ps1 again. >> logs\service.log
  timeout /t 60 /nobreak > nul
  exit /b 9009
)
echo [%date% %time%] using node: %NODE_EXE% >> logs\service.log

:loop
set "ENTRY=server\index.js"
if exist dist\server.mjs set "ENTRY=dist\server.mjs"
echo [%date% %time%] starting visitor-front (%ENTRY%) >> logs\service.log
"%NODE_EXE%" %ENTRY% >> logs\service.log 2>&1
echo [%date% %time%] visitor-front exited with code %errorlevel%, restart in 5s >> logs\service.log
timeout /t 5 /nobreak > nul
goto loop
