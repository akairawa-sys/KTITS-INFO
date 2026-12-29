@echo off
echo === KTITS-INFO kiosk setup ===
echo.
set HOSTS=C:\Windows\System32\drivers\etc\hosts

findstr /C:"172.30.27.113 ktits-info" %HOSTS% >nul
if %errorlevel%==0 (
  echo Hosts entry already present.
) else (
  echo 172.30.27.113 ktits-info >> %HOSTS%
  if errorlevel 1 (
    echo [ERROR] Please run as administrator.
    pause
    exit /b 1
  )
  echo Hosts entry added.
)

findstr /C:"10.0.1.190 ktits-info" %HOSTS% >nul
if %errorlevel%==0 (
  findstr /V /C:"10.0.1.190 ktits-info" %HOSTS% > "%HOSTS%.tmp"
  move /y "%HOSTS%.tmp" %HOSTS% >nul
  echo Removed outdated entry: 10.0.1.190 ktits-info
)

ipconfig /flushdns >nul
echo.
echo Open in browser:  http://ktits-info/
echo Kiosk mode:       chrome.exe --kiosk http://ktits-info/
pause
