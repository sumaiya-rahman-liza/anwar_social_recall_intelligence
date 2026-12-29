<?php
declare(strict_types=1);

/*
 * The weekly nudge: Fanpage Karma's free plan cannot be pulled by a
 * machine (stateful session URLs; the API is paid), so once a week
 * this raises an alarm reminding a person to do the two-minute
 * export-import -- dashboard → Export → CSV → portal → FB watchlist
 * → Import. Scheduled Mondays on Dokploy.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

if (!Db::installed()) { fwrite(STDERR, "Schema missing.\n"); exit(1); }

Db::run(
    "INSERT INTO sl_alert (kind, severity, title, body, evidence_n)
     VALUES ('FPK_IMPORT', 'INFO', ?, ?, 0)",
    ['Weekly rival-post import is due',
     'Two minutes: open Fanpage Karma → the dashboard → Export → CSV, unzip, then portal → '
     . 'FB watchlist → "Import rival posts from Fanpage Karma" and upload the post and follower '
     . 'files. Rival Facebook posts and follower trends stay current until Meta grants PPCA '
     . 'and this becomes automatic.']);

echo date('H:i:s') . "  Reminder raised in Alarms.\n";
