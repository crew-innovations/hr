@echo off
REM Optional: build a single CrewTracker.exe so workers don't need Python installed.
REM Run this once on a Windows machine with Python; share the .exe from dist\.
cd /d "%~dp0"
python -m pip install --user pyinstaller -r requirements.txt
pyinstaller --noconfirm --onefile --windowed --name CrewTracker crew_tracker.py
echo.
echo Built dist\CrewTracker.exe
pause
