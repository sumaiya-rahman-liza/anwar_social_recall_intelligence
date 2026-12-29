<?php
declare(strict_types=1);

/*
 * Sweep the Facebook watchlist from the command line.
 *
 *   php bin/fb-watch.php               re-read every ACTIVE target
 *   php bin/fb-watch.php --limit=10    at most 10 this pass
 *
 * Scheduled hourly on Dokploy next to the reply agent. Each target
 * costs one anonymous GET of its public URL -- no token, no session,
 * no quota.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
$say = static fn(string $s) => print(date('H:i:s') . '  ' . $s . "\n");

if (!Db::installed()) { fwrite(STDERR, "Schema missing.\n"); exit(1); }
if (!FbWatch::ready()) {
    fwrite(STDERR, "Run database/022_fb_watch.sql first (a redeploy applies it too).\n");
    exit(1);
}

$r = FbWatch::sweep(max(1, (int)($opt['limit'] ?? 30)));
$say(sprintf('%d target(s) read, %d changed, %d behind the login wall this pass.',
    $r['checked'], $r['changed'], $r['errors']));
exit(0);
