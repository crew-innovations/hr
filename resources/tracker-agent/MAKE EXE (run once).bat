@echo off
setlocal enabledelayedexpansion
title Build CrewTracker.exe  (run once on ONE Windows PC)
cd /d "%~dp0"

echo ============================================================
echo   BUILD CrewTracker.exe
echo   Do this ONCE, on ONE Windows computer (yours).
echo   Then give the finished CrewTracker.exe to your staff -
echo   they just double-click it, no Python, no setup.
echo ============================================================
echo.

REM --- 1. Find Python; install automatically if missing -------
call :findpy
if defined PY goto build

echo Python is needed to build. Installing it automatically...
echo (If Windows shows an approval box, click Yes.)
echo.
winget install -e --id Python.Python.3.12 --accept-source-agreements --accept-package-agreements
set "PATH=%PATH%;%LOCALAPPDATA%\Programs\Python\Python312;%LOCALAPPDATA%\Programs\Python\Python312\Scripts"
call :findpy
if defined PY goto build

echo.
echo ------------------------------------------------------------
echo  Could not install Python automatically.
echo  1. Go to  https://www.python.org/downloads/
echo  2. Install it, and on the FIRST screen tick
echo     "Add python.exe to PATH".
echo  3. Double-click this file again.
echo ------------------------------------------------------------
echo.
pause
exit /b 1

:build
echo Using Python: %PY%
echo.
echo Installing build tools (first time can take a few minutes)...
%PY% -m pip install --upgrade pip >nul 2>nul
%PY% -m pip install pyinstaller -r requirements.txt
if errorlevel 1 (
  echo.
  echo Could not download the build tools. Check the internet and run again.
  echo.
  pause
  exit /b 1
)

echo.
echo Building CrewTracker.exe ... please wait.
%PY% -m PyInstaller --noconfirm --onefile --windowed --name CrewTracker crew_tracker.py

if not exist "dist\CrewTracker.exe" (
  echo.
  echo The build did not finish. Please send the messages above to support.
  echo.
  pause
  exit /b 1
)

copy /y "dist\CrewTracker.exe" "%USERPROFILE%\Desktop\CrewTracker.exe" >nul
echo.
echo ============================================================
echo   DONE!
echo   CrewTracker.exe has been placed on your DESKTOP.
echo   (also in the "dist" folder here.)
echo   Send that single file to your employees.
echo ============================================================
echo.
pause
exit /b 0

:findpy
set "PY="
where py >nul 2>nul && set "PY=py"
if not defined PY ( where python >nul 2>nul && set "PY=python" )
exit /b 0
