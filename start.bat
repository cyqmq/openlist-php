@echo off
rem Start the OpenList PHP port with PHP's built-in web server.
rem Usage: start.bat [port] [host]
setlocal
set PORT=%~1
if "%PORT%"=="" set PORT=5244
set HOST=%~2
if "%HOST%"=="" set HOST=0.0.0.0
cd /d "%~dp0"
php -S %HOST%:%PORT% -t public public\index.php
