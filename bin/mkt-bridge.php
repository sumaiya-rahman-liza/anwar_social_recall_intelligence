<?php
declare(strict_types=1);

/*
 * Copy our Facebook Pages' posts out of the marketing app.
 *
 *   php bin/mkt-bridge.php --pull            last 90 days (the app's ceiling)
 *   php bin/mkt-bridge.php --pull --days=30
 *   php bin/mkt-bridge.php --status          is the bridge configured and reachable
 *
 * Needs MKT_BRIDGE_ID / MKT_BRIDGE_PASS in the environment -- a staff
 * login on mkt.a1polymer.net. The marketing app holds the Facebook Page
 * tokens and re-reads every Anwar Page hourly; this copies its numbers,
 * including the measured reach that calibrates every competitor
 * estimate, so the two systems tell one story.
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

$bridge = new MktBridgeCollector();

if (isset($opt['status'])) {
    $say($bridge->ready()
        ? 'configured: ' . Env::get('MKT_BRIDGE_URL', 'https://mkt.a1polymer.net')
          . ' as staff ' . Env::get('MKT_BRIDGE_ID', '')
        : $bridge->blockedReason());
    exit(0);
}

if (!$bridge->ready()) { fwrite(STDERR, $bridge->blockedReason() . "\n"); exit(1); }

// Same lock family as the other collectors: two sweeps interleaving
// would upsert the same posts twice in the same second for no gain.
$lockFile = SL_ROOT . '/storage/.mktbridge.lock';
if (!is_dir(dirname($lockFile))) @mkdir(dirname($lockFile), 0770, true);
$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) { $say('already running'); exit(0); }

try {
    $days = (int)($opt['days'] ?? 90);
    $r = $bridge->sweep($days);
    $say(sprintf('%d unit(s) read, %d post(s) saved', $r['units'], $r['posts']));
    foreach ($r['errors'] as $e) $say('  ! ' . $e);

    $n = (int)Db::one("SELECT COUNT(*) FROM sl_content
                        WHERE platform='FACEBOOK' AND permalink <> ''", [], 0);
    $say("$n Facebook post(s) on file with a working permalink");
    exit($r['errors'] ? 2 : 0);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
