@echo off
REM Hourly YouTube collection relay. Run by the AnwarSocialRelay
REM scheduled task on this machine: pulls every linked channel's public
REM feed (YouTube allows office IPs, blocks the cloud) and mirrors the
REM rows to the Dokploy portal.
docker exec anwar-social-listening-app-1 php /var/www/html/bin/yt-feed.php --pull
docker exec anwar-social-listening-app-1 php /var/www/html/tools/relay_push.php --endpoint=https://174.138.29.159.nip.io/import.php --token=17a3eb970971931bbea92714858e80e78687170f39c0b8f3
