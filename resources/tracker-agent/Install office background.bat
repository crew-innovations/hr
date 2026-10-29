@echo off
title Crew Tracker - office background setup
cd /d "%~dp0"
echo.
echo This makes Crew Tracker start automatically and silently when this
echo computer is switched on (for office spot-check screenshots).
echo.
echo First make sure you have already opened Crew Tracker once and pressed
echo Start with the site address and token, so it is saved.
echo.
pause

REM --- find Python ---
set "PY="
set "PYW="
where py >nul 2>nul && ( set "PY=py" & set "PYW=pyw" )
if not defined PY ( where python >nul 2>nul && ( set "PY=python" & set "PYW=pythonw" ) )
if not defined PY (
  echo Could not find Python. Open "Start Crew Tracker.bat" once first, then run this again.
  pause
  exit /b 1
)

echo Installing the small parts it needs...
%PY% -m pip install --user --quiet --disable-pip-version-check -r requirements.txt

REM --- create a hidden launcher in the Windows Startup folder ---
set "STARTUP=%APPDATA%\Microsoft\Windows\Start Menu\Programs\Startup"
set "LAUNCH=%STARTUP%\CrewTrackerBackground.bat"
> "%LAUNCH%" echo @echo off
>> "%LAUNCH%" echo cd /d "%~dp0"
>> "%LAUNCH%" echo start "" %PYW% "%~dp0crew_tracker.py" --silent

echo Starting it now (hidden)...
start "" %PYW% "%~dp0crew_tracker.py" --silent

echo.
echo Done. Crew Tracker will now run quietly in the background every time
echo this computer starts. It shows nothing on screen. HR can take a
echo silent spot-check screenshot any time from the Remote Workers page.
echo.
echo To remove it later: delete this file -
echo    %LAUNCH%
echo.
pause
