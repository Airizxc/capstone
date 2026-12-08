@echo off
setlocal
echo ========================================================
echo   SMS 2 - InfinityFree Production Deployment
echo   Target Account: if0_43012814
echo   Application Name: sms2cocurricular
echo ========================================================
echo.
echo Please retrieve these values from your InfinityFree Dashboard:
echo https://dash.infinityfree.com/accounts/if0_43012814
echo.

set /p MYSQL_HOST=1. Enter MySQL Hostname [press Enter for default: sql303.infinityfree.com]: 
if "%MYSQL_HOST%"=="" set MYSQL_HOST=sql303.infinityfree.com

set /p DB_NAME=2. Enter Database Name [press Enter for default: if0_43012814_sms2cocurricular]: 
if "%DB_NAME%"=="" set DB_NAME=if0_43012814_sms2cocurricular

set /p SUBDOMAIN=3. Enter Full Domain Name [press Enter for default: cocurricular.infinityfree.me]: 
if "%SUBDOMAIN%"=="" set SUBDOMAIN=cocurricular.infinityfree.me

echo.
echo NOTE: Enter your hosting account password below. It will stay strictly local on your PC.
set /p SMS2_FTP_PASS=4. Enter InfinityFree hosting password for if0_43012814: 
if "%SMS2_FTP_PASS%"=="" (
    echo [ERROR] Password cannot be empty.
    pause
    exit /b 1
)

echo.
echo Step 1: Building production-safe deployment package...
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0build-infinityfree-zip.ps1" -Password "%SMS2_FTP_PASS%" -MySqlHost "%MYSQL_HOST%" -DbName "%DB_NAME%"
if errorlevel 1 (
    echo [ERROR] Failed to build deployment package.
    pause
    exit /b 1
)

echo.
echo Step 2: Uploading production files via FTPS to InfinityFree /htdocs...
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0deploy-infinityfree.ps1" -FtpUser "if0_43012814" -FtpPass "%SMS2_FTP_PASS%"
if errorlevel 1 (
    echo [ERROR] Upload failed. Please check your password and ensure the account is active.
    pause
    exit /b 1
)

echo.
echo ========================================================
echo  Deployment Upload Finished Successfully!
echo ========================================================
echo.
echo NEXT STEPS:
echo 1. In your browser, open the migration runner:
echo    https://%SUBDOMAIN%/setup/deploy-db.php?token=bcp-sms2-deploy-2026
echo 2. Click "Run database migration" to initialize all tables safely.
echo 3. Open https://%SUBDOMAIN%/ to access SMS2 and test all modules!
echo.
pause
