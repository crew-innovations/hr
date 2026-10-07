@echo off
REM One-time setup: installs the three small Python packages Crew Tracker needs.
cd /d "%~dp0"
echo Installing Crew Tracker dependencies...
python -m pip install --user -r requirements.txt
echo.
echo Done. Double-click run.bat to start Crew Tracker.
pause
