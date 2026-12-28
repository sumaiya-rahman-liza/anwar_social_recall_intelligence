@echo off
REM Hourly YouTube collection relay. Run by the AnwarSocialRelay
REM scheduled task on this machine: pulls every linked channel's public
REM feed (YouTube allows office IPs, blocks the cloud) and mirrors the
REM rows to the Dokploy portal.
REM
REM The import token is NOT in this file any more -- a committed token
REM is a published token, and the old one has been rotated. Set it once
REM on this machine (as the user that runs the task) and restart the
REM scheduled task:
REM
REM     setx ANWAR_RELAY_TOKEN the-current-API_TOKEN-value
REM
REM The value lives in the Dokploy Environment tab as API_TOKEN.
if "%ANWAR_RELAY_TOKEN%"=="" (
  echo ANWAR_RELAY_TOKEN is not set on this machine. See the comments in this file.
  exit /b 1
)
docker exec anwar-social-listening-app-1 php /var/www/html/bin/yt-feed.php --pull
docker exec anwar-social-listening-app-1 php /var/www/html/tools/relay_push.php --endpoint=https://174.138.29.159.nip.io/import.php --token=%ANWAR_RELAY_TOKEN%

REM The Facebook reply agent lives on the CLOUD portal and schedules
REM itself there (Dokploy Schedule "Facebook reply agent -- hourly",
REM cron 7 * * * *). Nothing to do from this machine; the doorbell
REM endpoint (public/agent-run.php) remains for a manual nudge:
REM   curl -s -X POST "https://174.138.29.159.nip.io/agent-run.php?token=%ANWAR_RELAY_TOKEN%"
