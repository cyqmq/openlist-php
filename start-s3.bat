@echo off
rem Start the standalone S3 server port (config.json s3.enable must be true).
rem Usage: start-s3.bat [port] [host]
setlocal
set PORT=%~1
if "%PORT%"=="" set PORT=5246
set HOST=%~2
if "%HOST%"=="" set HOST=0.0.0.0
cd /d "%~dp0"
php -S %HOST%:%PORT% -t public public\s3.php
