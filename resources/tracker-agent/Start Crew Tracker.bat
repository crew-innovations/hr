@echo off
title Crew Tracker
cd /d "%~dp0"

REM --- Find Python (py launcher or python on PATH) ---
call :findpy
if defined PY goto haspy

REM --- Not found: try to install Python automatically (Windows 10/11 winget) ---
echo.
echo Crew Tracker needs Python. Trying to install it automatically...
echo (You may see a Windows approval box - click Yes.)
echo.
winget install -e --id Python.Python.3.12 --accept-source-agreements --accept-package-agreements
set "PATH=%PATH%;%LOCALAPPDATA%\Programs\Python\Python312;%LOCALAPPDATA%\Programs\Python\Python312\Scripts"
call :findpy
if defined PY goto haspy

echo.
echo ============================================================
echo  Could not set up Python automatically.
echo  Please install it once from:
echo      https://www.python.org/downloads/
echo  IMPORTANT: on the first screen tick "Add python.exe to PATH".
echo  Then double-click this file again.
echo ============================================================
echo.
pause
exit /b 1

:haspy
echo Setting up Crew Tracker (first run only, please wait)...
%PY% -m pip install --user --quiet --disable-pip-version-check -r requirements.txt
echo Starting Crew Tracker...
start "" %PYW% crew_tracker.py
exit /b 0

:findpy
set "PY="
set "PYW="
where py >nul 2>nul && ( set "PY=py" & set "PYW=pyw" )
if not defined PY ( where python >nul 2>nul && ( set "PY=python" & set "PYW=pythonw" ) )
exit /b 0
