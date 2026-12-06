```bat
@echo off
setlocal
title Stop Studentist Scheduler

cd /d "%~dp0"

echo.
echo ==========================================
echo    Stop Studentist Scheduler
echo ==========================================
echo.

where docker >nul 2>&1
if errorlevel 1 (
    echo [ERROR] Docker was not found.
    pause
    exit /b 1
)

docker info >nul 2>&1
if errorlevel 1 (
    echo Studentist Scheduler is already stopped,
    echo or Docker Desktop is not running.
    pause
    exit /b 0
)

if not exist "docker-compose.prod.yml" (
    echo [ERROR] docker-compose.prod.yml was not found.
    pause
    exit /b 1
)

echo Stopping Studentist Scheduler...
docker compose -f docker-compose.prod.yml stop

if errorlevel 1 (
    echo.
    echo [ERROR] Some services could not be stopped.
    echo Please contact your technical support.
    pause
    exit /b 1
)

echo.
echo Studentist Scheduler has been stopped.
echo Your database files are preserved in Docker volumes.
echo You can close this window now.
echo.
pause
exit /b 0
```
