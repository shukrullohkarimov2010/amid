@echo off
REM Laravel scheduler tick. Called once a minute by Windows Task Scheduler.
REM Laravel itself decides which commands are due (see routes/console.php);
REM without this tick the nightly 1C -> ClickHouse ETL never runs.
REM
REM Kept ASCII-only on purpose: .cmd files are read in the OEM codepage,
REM and Cyrillic comments here turn into mojibake or parse errors.

cd /d "%~dp0.."
if errorlevel 1 exit /b 1

"C:\OSPanel\modules\PHP-8.3\PHP\php.exe" artisan schedule:run >> "storage\logs\schedule.log" 2>&1
exit /b %errorlevel%
