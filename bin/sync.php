<?php
declare(strict_types=1);

/*
 * The sync, from the command line.
 *
 *   php bin/sync.php                     everything due
 *   php bin/sync.php --platform=YOUTUBE  one platform
 *   php bin/sync.php --force             ignore the "due" clock
 *   php bin/sync.php --days=180          how far back to read posts
 *   php bin/sync.php --limit=5           first N channels only (a smoke test)
 *   php bin/sync.php --calibrate         refit the reach model and stop
 *   php bin/sync.php --sov=6             rebuild 6 months of share of voice and stop
 *   php bin/sync.php --health            what is switched on, and why not
 *   php bin/sync.php --dry-run           list what WOULD be read
 *
 * On the marketing box there is no shell, so the honest options are a
 * Windows Scheduled Task (see README) or the dashboard's own catch-up.
 * This script is what either of those would call, and it is also how to
 * find out what is wrong when the portal shows nothing: run it with
 * --health first, then --dry-run.
 *
 * Two runs never overlap -- it takes the same lock the dashboard does.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Command line only.\n");
}

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) {
        $opt[$m[1]] = $m[2] ?? true;
    }
}
$say = static fn(string $s) => print(date('H:i:s') . '  ' . $s . "\n");

if (!Db::installed()) {
    fwrite(STDERR, "The schema is not in place. Run database/001_schema.sql then 002_seed_brands.sql.\n");
    exit(1);
}

/* ---------------- --health ---------------- */
if (isset($opt['health'])) {
    $say('Collectors:');
    foreach (SyncRunner::health() as $label => $h) {
        printf("  %-20s %s\n", $label, $h['ready'] ? 'READY' : 'OFF');
        if (!$h['ready']) {
            foreach (explode("\n", wordwrap($h['reason'], 92)) as $l) echo "      $l\n";
        }
    }
    echo "\n";
    $say('Channels by access:');
    foreach (Db::rows("SELECT platform, access, COUNT(*) n FROM sl_channel
                        WHERE status='ACTIVE' GROUP BY platform, access
                        ORDER BY platform, access") as $r) {
        printf("  %-10s %-11s %3d\n", $r['platform'], $r['access'], $r['n']);
    }
    echo "\n";
    $say('Reach model:');
    foreach (Db::rows("SELECT * FROM sl_reach_model WHERE is_current=1 ORDER BY platform") as $m) {
        printf("  %-10s k_eng %6.2f  floor %8.6f  n=%-5d R2=%-7s %s\n",
            $m['platform'], $m['k_engagement'], $m['k_follower'], $m['sample_n'],
            $m['r2'] === null ? 'n/a' : number_format((float)$m['r2'], 3),
            ReachModel::confidence((string)$m['platform']));
    }
    echo "\n";
    $say('Last runs:');
    foreach (SyncRunner::recentRuns(5) as $r) {
        printf("  %s  calls %-4s ok %-4s items %-6s quota %-5s failures %s\n",
            $r['started_at'], $r['calls'], $r['ok'], $r['items'], $r['quota'], $r['failures']);
    }
    exit(0);
}

/* ---------------- --calibrate ---------------- */
if (isset($opt['calibrate'])) {
    foreach (['FACEBOOK', 'INSTAGRAM', 'LINKEDIN'] as $p) {
        $r = ReachModel::calibrate($p, (int)($opt['days'] ?? 180));
        printf("%-10s %s  %s\n", $p, $r['ok'] ? 'fitted' : 'not fitted', $r['note']);
    }
    $n = ReachModel::backfill();
    $say("estimated reach written to $n competitor post(s)");
    exit(0);
}

/* ---------------- --sov ---------------- */
if (isset($opt['sov'])) {
    $months = is_string($opt['sov']) ? max(1, (int)$opt['sov']) : 6;
    foreach (ShareOfVoice::rebuildRecent($months) as $month => $r) {
        $say(sprintf('%s  markets %d  rows %d', $month, $r['markets'], $r['rows']));
    }
    exit(0);
}

/* ---------------- --dry-run ---------------- */
$runner = new SyncRunner();
if (isset($opt['dry-run'])) {
    $due = $runner->due(
        (int)($opt['every'] ?? 180),
        isset($opt['platform']) ? strtoupper((string)$opt['platform']) : null,
        isset($opt['force']));
    $say(count($due) . ' channel(s) would be read:');
    foreach ($due as $c) {
        printf("  %-28s %-10s %-11s %s\n",
            mb_substr((string)$c['brand_name'], 0, 28), $c['platform'], $c['access'],
            $c['handle'] ?: $c['external_id'] ?: '(no handle)');
    }
    $blind = (int)Db::one("SELECT COUNT(*) FROM sl_channel WHERE access='UNRESOLVED' AND status='ACTIVE'", [], 0);
    if ($blind) $say("$blind channel(s) are UNRESOLVED and will be skipped -- see bin/resolve-channels.php");
    exit(0);
}

/* ---------------- the real run ---------------- */
$lockFile = SL_ROOT . '/storage/.sync.lock';
$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    $say('another sync is already running');
    exit(0);
}

try {
    $res = $runner->run([
        'days'     => (int)($opt['days'] ?? 90),
        'every'    => (int)($opt['every'] ?? 180),
        'platform' => isset($opt['platform']) ? strtoupper((string)$opt['platform']) : null,
        'force'    => isset($opt['force']),
        'limit'    => (int)($opt['limit'] ?? 0),
    ]);

    $say(sprintf('read %d channel(s): %d ok, %d failed, %d skipped; %d item(s); YouTube quota %d; %.1fs',
        $res['channels'], $res['ok'], $res['failed'], $res['skipped'],
        $res['items'], $res['quota'], $res['seconds']));

    foreach ($res['blocked'] as $what => $why) {
        echo "\n  SKIPPED $what\n";
        foreach (explode("\n", wordwrap($why, 92)) as $l) echo "    $l\n";
    }
    foreach ($res['errors'] as $e) {
        echo "  ! $e\n";
    }

    if (!isset($opt['no-finish'])) {
        $say('recomputing');
        $f = $runner->finish((int)($opt['months'] ?? 3));
        foreach ($f['calibrated'] as $p => $c) {
            if (!empty($c['ok'])) $say("  $p model: {$c['note']}");
        }
        $say(sprintf('  estimated reach written to %d post(s)', $f['backfilled']));
        $rows = array_sum(array_column($f['sov'], 'rows'));
        $say("  share of voice: $rows row(s) across " . count($f['sov']) . ' month(s)');
    }

    exit($res['failed'] > 0 ? 2 : 0);

} catch (Throwable $e) {
    fwrite(STDERR, date('c') . ' ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    error_log('bin/sync.php: ' . $e->getMessage());
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
