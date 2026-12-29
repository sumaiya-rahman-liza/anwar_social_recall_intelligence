@echo off
REM Morning Fanpage Karma courier. Run by the AnwarFpkMorning scheduled
REM task on this machine: a headless Claude session exports the FPK
REM dashboard with the user's own browser login and POSTs the CSVs to
REM the portal's fpk-import.php with the same ANWAR_RELAY_TOKEN the
REM YouTube relay uses (a machine env var; see hourly_relay.bat).
REM
REM Needs: this user logged on (the export runs in a real browser),
REM claude CLI on PATH, and the Fanpage Karma login alive in the
REM project's .playwright-mcp browser profile.
if "%ANWAR_RELAY_TOKEN%"=="" (
  echo ANWAR_RELAY_TOKEN is not set on this machine. See tools\hourly_relay.bat.
  exit /b 1
)
cd /d D:\Documents\Desktop\anwar-social-listening
claude -p "Read tools/morning_fpk_prompt.md and do exactly what it says." ^
  --dangerously-skip-permissions ^
  >> storage\logs\morning_fpk.log 2>&1
