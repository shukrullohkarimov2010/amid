@echo off
REM Bring the ClickHouse data mart up inside WSL.
REM
REM WSL shuts the distribution down when idle, so after every reboot the
REM mart is gone and every analytical answer becomes "source unavailable" --
REM which reads like a broken agent, not a stopped service.
REM
REM The setup script is idempotent: it installs nothing twice and only
REM starts what is not running.
REM
REM Kept ASCII-only on purpose: .cmd files are read in the OEM codepage,
REM and Cyrillic here turns into mojibake or parse errors.
REM
REM Must run through cmd/PowerShell, never Git Bash: Git Bash rewrites
REM /mnt/c/... into a Windows path and wsl then fails with
REM "No such file or directory".

wsl -d Ubuntu-24.04 -u root -e bash /mnt/c/OSPanel/home/Amid-AI/scripts/clickhouse-wsl-setup.sh >> "%~dp0..\storage\logs\clickhouse-start.log" 2>&1
exit /b %errorlevel%
