@echo off
setlocal
title ProStock Python Intelligence Service (Port 5000)
cd /d "%~dp0python_service"

set "PY_EXE=python"
where python >nul 2>nul
if errorlevel 1 (
    if exist "C:\Users\admin\AppData\Local\Programs\Python\Python312\python.exe" (
        set "PY_EXE=C:\Users\admin\AppData\Local\Programs\Python\Python312\python.exe"
    )
)

"%PY_EXE%" -c "import urllib.request, sys; r = urllib.request.urlopen('http://127.0.0.1:5000/health', timeout=1); sys.exit(0 if r.status == 200 else 1)" >nul 2>nul
if not errorlevel 1 (
    echo ProStock Python Microservice is ALREADY running on http://127.0.0.1:5000
    pause
    exit /b 0
)

echo Starting ProStock Python Microservice on http://127.0.0.1:5000 ...
"%PY_EXE%" -m uvicorn app:app --host 127.0.0.1 --port 5000
pause
