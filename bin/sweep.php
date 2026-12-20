<?php
declare(strict_types=1);

/*
 * The listening sweep: go and find what the market is saying.
 *
 *   php bin/sweep.php                     everything, every unit
 *   php bin/sweep.php --unit=2            one business unit
 *   php bin/sweep.php --only=youtube      one source
 *   php bin/sweep.php --only=comments
 *   php bin/sweep.php --only=news
 *   php bin/sweep.php --terms=5           cap the expensive searches
 *   php bin/sweep.php --days=14
 *   php bin/sweep.php --no-alerts         collect, do not evaluate alarms
 *
 * Different from bin/sync.php, which reads accounts we have listed.
 * This one searches the whole of YouTube and the press for anybody
 * talking about our brands or our competitors, and writes each hit
 * with a permalink to the real item.
 *
 * QUOTA
 * -----
 * A YouTube search costs 100 units of a 10,000/day budget; comments
 * and video reads cost 1. So searches are rationed by keyword priority
 * and `last_swept_at`, and --terms caps them. News costs nothing: it
 * is a public RSS feed.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
$say = static fn(string $s) => print(date('H:i:s') . '  ' . $s . "\n");

if (!Db::installed()) {
    fwrite(STDERR, "Schema missing. Run database/001..004 first.\n");
    exit(1);
}
if (!Db::one("SELECT COUNT(*) FROM information_schema.tables
               WHERE table_schema = DATABASE() AND table_name = 'sl_alert'", [], 0)) {
    fwrite(STDERR, "Run database/004_evidence_and_alerts.sql first.\n");
    exit(1);
}

$only  = strtolower((string)($opt['only'] ?? 'all'));
$days  = (int)($opt['days'] ?? 30);
$terms = (int)($opt['terms'] ?? 10);

$units = isset($opt['unit'])
    ? [(int)$opt['unit']]
    : array_map('intval', array_column(
        Db::rows("SELECT DISTINCT sbu_id FROM sl_market WHERE sbu_id IS NOT NULL ORDER BY sbu_id"), 'sbu_id'));

$lockFile = SL_ROOT . '/storage/.sweep.lock';
if (!is_dir(dirname($lockFile))) @mkdir(dirname($lockFile), 0770, true);
$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    $say('another sweep is already running');
    exit(0);
}

$runId = bin2hex(random_bytes(16));
$totals = ['videos' => 0, 'comments' => 0, 'stories' => 0, 'quota' => 0];
$errors = [];

/*
 * ONE STEP FAILING MUST NOT TAKE THE RUN WITH IT.
 *
 * Everything below used to sit inside a single try, so a throw while
 * sweeping unit 1's press lost units 2, 3 and 4 as well -- the three
 * units that were about to work. A sweep is a list of independent jobs
 * against half a dozen third-party endpoints, every one of which will
 * eventually time out or rate-limit, and a run that abandons the rest
 * of the list on the first of those collects less the more sources it
 * has.
 *
 * So each job is isolated: it records why it failed and the next one
 * starts. The exit code at the end still reports that something went
 * wrong, which is the part that matters for cron.
 */
$step = static function (string $label, callable $fn) use (&$errors, $say) {
    try {
        return $fn();
    } catch (Throwable $e) {
        $errors[] = $label . ': ' . $e->getMessage();
        $say('  ! ' . $label . ' failed: ' . $e->getMessage() . ' — carrying on');
        return null;
    }
};

try {
    $yt   = new YouTubeListenCollector($runId);
    $news = new NewsCollector($runId);

    if ($only === 'all' || $only === 'youtube' || $only === 'comments') {
        if (!$yt->ready()) {
            $say('YouTube OFF');
            foreach (explode("\n", wordwrap($yt->blockedReason(), 92)) as $l) echo "    $l\n";
        }
    }

    foreach ($units as $u) {
        $name = (string)Db::one("SELECT name FROM sl_market WHERE sbu_id = ? LIMIT 1", [$u], "unit $u");
        $say("---- business unit $u ----");

        if (($only === 'all' || $only === 'youtube') && $yt->ready()) {
            $r = $step("unit $u youtube", static fn() => $yt->sweep($u, $terms, $days));
            if ($r) {
                $totals['videos'] += $r['mentions'];
                $say(sprintf('  YouTube search: %d term(s), %d mention(s), %d quota units',
                    $r['terms'], $r['mentions'], $r['quota']));
                foreach ($r['errors'] as $e) $errors[] = "unit $u youtube: $e";
            }
        }

        if (($only === 'all' || $only === 'comments') && $yt->ready()) {
            $r = $step("unit $u comments", static fn() => $yt->commentsForTrackedVideos($u, 20, max($days, 45)));
            if ($r) {
                $totals['comments'] += $r['comments'];
                $say(sprintf('  YouTube comments: %d video(s), %d comment(s)', $r['videos'], $r['comments']));
                foreach ($r['errors'] as $e) $errors[] = "unit $u comments: $e";
            }
        }

        if ($only === 'all' || $only === 'news') {
            $r = $step("unit $u news", static fn() => $news->sweep($u, 20, $days));
            if ($r) {
                $totals['stories'] += $r['stories'];
                $say(sprintf('  Press: %d brand(s) searched, %d story(ies)', $r['terms'], $r['stories']));
                foreach ($r['errors'] as $e) $errors[] = "unit $u news: $e";
            }
        }
    }

    $totals['quota'] = $yt->quotaUsed();

    // Fill in est_reach on anything new, so the alarms and the
    // dashboards agree about reach the moment the sweep ends.
    try {
        $n = ReachModel::backfill();
        if ($n) $say("estimated reach written to $n item(s)");
    } catch (Throwable $e) {
        $errors[] = 'backfill: ' . $e->getMessage();
    }

    if (!isset($opt['no-alerts'])) {
        foreach ($units as $u) {
            // Per unit, so a rule that throws on one unit's data still
            // leaves the other three evaluated.
            $a = $step("unit $u alarms", static fn() => AlertEngine::run($u));
            if ($a && $a['fired'] > 0) {
                $say(sprintf('  unit %d: %d alarm(s) fired', $u, $a['fired']));
                foreach ($a['alerts'] as $t) echo "      ! $t\n";
            }
        }
    }

    echo "\n";
    $say(sprintf('DONE  %d video mention(s), %d comment(s), %d press story(ies); YouTube quota %d',
        $totals['videos'], $totals['comments'], $totals['stories'], $totals['quota']));

    $verified = (int)Db::one("SELECT COUNT(*) FROM sl_mention WHERE evidence='VERIFIED'", [], 0);
    $all      = (int)Db::one("SELECT COUNT(*) FROM sl_mention", [], 0);
    $say(sprintf('%d of %d mentions on file can be opened and checked', $verified, $all));

    foreach (array_slice($errors, 0, 15) as $e) echo "  ! $e\n";
    exit($errors ? 2 : 0);

} catch (Throwable $e) {
    fwrite(STDERR, date('c') . ' ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    error_log('bin/sweep.php: ' . $e->getMessage());
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
