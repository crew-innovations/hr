@echo off
REM Starts Crew Tracker. Needs Python 3.9+ from https://python.org (tick "Add to PATH").
cd /d "%~dp0"
where pythonw >nul 2>nul && (start "" pythonw crew_tracker.py) || (python crew_tracker.py)
