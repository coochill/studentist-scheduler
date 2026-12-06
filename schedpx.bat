```bat
@echo off
setlocal
title Studentist Scheduler Launcher

cd /d "%~dp0"

echo.
echo ==========================================
echo    Studentist Scheduler Launcher
echo ==========================================
echo.

:: Check whether Docker is installed
where docker >nul 2>&1
if errorlevel 1 (
    echo [ERROR] Docker was not found.
    echo Please install Docker Desktop first.
    pause
    exit /b 1
)

:: Check whether Docker Engine is running
echo [1/3] Checking Docker Engine...
docker info >nul 2>&1

if errorlevel 1 (
    echo Docker is not running. Starting Docker Desktop...

    if exist "%ProgramFiles%\Docker\Docker\Docker Desktop.exe" (
        start "" "%ProgramFiles%\Docker\Docker\Docker Desktop.exe"
    ) else (
        echo [ERROR] Docker Desktop executable was not found.
        echo Please open Docker Desktop manually.
        pause
        exit /b 1
    )

    echo Waiting for Docker Engine...

    set "DOCKER_READY="
    for /L %%i in (1,1,60) do (
        docker info >nul 2>&1
        if not errorlevel 1 (
            set "DOCKER_READY=1"
            goto :docker_ready
        )
        timeout /t 2 /nobreak >nul
    )

    echo [ERROR] Docker did not start within 120 seconds.
    echo Please check Docker Desktop for errors.
    pause
    exit /b 1
)

:docker_ready
echo [OK] Docker Engine is running.
echo.

:: Check whether the application responds on localhost
echo [2/3] Checking Studentist Scheduler...

powershell -NoProfile -Command "try { $r = Invoke-WebRequest -Uri 'http://localhost' -TimeoutSec 5 -UseBasicParsing; if ($r.StatusCode -ge 200 -and $r.StatusCode -lt 400) { exit 0 } else { exit 1 } } catch { exit 1 }" >nul 2>&1

if errorlevel 1 (
    echo [WARNING] The application is not responding at localhost.
    echo.
    echo Checking Docker Compose configuration...

    if exist "docker-compose.prod.yml" (
        echo Attempting to start application services...
        docker compose -f docker-compose.prod.yml up -d

        if errorlevel 1 (
            echo [ERROR] Could not start the application.
            echo Check the Docker Compose logs.
            pause
            exit /b 1
        )
    ) else (
        echo [ERROR] docker-compose.prod.yml was not found.
        echo Start your application services manually.
        pause
        exit /b 1
    )

    echo Waiting for the website...
    set "SITE_READY="
    for /L %%i in (1,1,30) do (
        powershell -NoProfile -Command "try { $r = Invoke-WebRequest -Uri 'http://localhost' -TimeoutSec 3 -UseBasicParsing; if ($r.StatusCode -ge 200 -and $r.StatusCode -lt 400) { exit 0 } else { exit 1 } } catch { exit 1 }" >nul 2>&1
        if not errorlevel 1 (
            set "SITE_READY=1"
            goto :site_ready
        )
        timeout /t 2 /nobreak >nul
    )

    echo [ERROR] The website did not respond in time.
    echo Run: docker compose -f docker-compose.prod.yml logs
    pause
    exit /b 1
)

:site_ready
echo [OK] Studentist Scheduler is responding.
echo.

:: Open the application
echo [3/3] Opening Studentist Scheduler...
start "" "http://localhost"

echo.
echo Studentist Scheduler is ready!
echo.
pause
exit /b 0
```
