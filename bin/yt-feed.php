<?php
declare(strict_types=1);

/*
 * Attach real YouTube channels, and pull their videos. No API key.
 *
 *   php bin/yt-feed.php --link=anwar-cement-sheet=UClFktTqhS5-YlvRwUfkpudw
 *   php bin/yt-feed.php --link=anwar-ispat=@AnwarIspatLtd
 *   php bin/yt-feed.php --link=bsrm=https://www.youtube.com/@BSRMGroup
 *   php bin/yt-feed.php --pull              read every linked channel
 *   php bin/yt-feed.php --pull --unit=3
 *   php bin/yt-feed.php --list              what is linked and what is not
 *
 * Why this is separate from bin/sweep.php: the feed route needs no
 * credential and no quota, so it can be run freely and often, where
 * the Data API sweep has 10,000 units a day to spend carefully.
 *
 * Everything written here carries a working youtube.com/watch?v= link,
 * so it is evidence: the Content performance table and the Mentions
 * list both become clickable the moment this runs.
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

$yt = new YouTubeFeedCollector();

/* ---------------- --list ---------------- */
if (isset($opt['list'])) {
    printf("%-28s %-26s %-10s %s\n", 'BRAND', 'CHANNEL ID', 'VIDEOS', 'LAST READ');
    foreach (Db::rows(
        "SELECT b.slug, b.name, b.kind, c.external_id, c.last_ok_at,
                (SELECT COUNT(*) FROM sl_content ct WHERE ct.channel_id = c.id) AS n
           FROM sl_channel c JOIN sl_brand b ON b.id = c.brand_id
          WHERE c.platform='YOUTUBE' AND b.status='ACTIVE'
          ORDER BY c.external_id = '' , FIELD(b.kind,'OWN','COMPETITOR'), b.name") as $r) {
        printf("%-28s %-26s %-10s %s\n",
            mb_substr((string)$r['name'], 0, 28),
            $r['external_id'] ?: '— not linked —',
            (int)$r['n'] ?: '-',
            $r['last_ok_at'] ?: 'never');
    }
    echo "\nLink one with:  php bin/yt-feed.php --link=<brand-slug>=<channel URL, @handle or UC id>\n";
    exit(0);
}

/* ---------------- --link ---------------- */
if (isset($opt['link']) && is_string($opt['link'])) {
    [$slug, $ref] = array_pad(explode('=', (string)$opt['link'], 2), 2, '');
    $slug = trim($slug); $ref = trim($ref);
    if ($slug === '' || $ref === '') {
        fwrite(STDERR, "Use --link=<brand-slug>=<channel URL, @handle or UC id>\n");
        exit(1);
    }

    $brand = BrandRegistry::brandBySlug($slug);
    if (!$brand) { fwrite(STDERR, "No brand with slug '$slug'. Try bin/yt-feed.php --list\n"); exit(1); }

    $say("resolving $ref");
    $r = $yt->resolve($ref);
    if (!$r['ok']) {
        // A rate-limited feed (503) still leaves us with a channel id
        // the page itself published -- that is proof enough to link,
        // and the videos arrive on the next --pull.
        if (!empty($r['channel_id']) && str_contains((string)($r['error'] ?? ''), '503')) {
            $say('  feed is rate-limited (503); linking on the page-verified id and pulling later');
        } else {
            fwrite(STDERR, '  ' . $r['error'] . "\n");
            exit(1);
        }
    }

    $chId = (int)Db::one("SELECT id FROM sl_channel WHERE brand_id = ? AND platform = 'YOUTUBE'",
        [(int)$brand['id']], 0);
    if (!$chId) {
        Db::run("INSERT INTO sl_channel (brand_id, platform, access) VALUES (?, 'YOUTUBE', 'PUBLIC_API')",
            [(int)$brand['id']]);
        $chId = (int)Db::pdo()->lastInsertId();
    }

    // verified = 1: a person pasted this and YouTube confirmed the
    // channel name back, which is a stronger claim than a name match.
    BrandRegistry::setHandle($chId, $r['title'] ?: $slug, $r['channel_id'],
        'https://www.youtube.com/channel/' . $r['channel_id'], 'PUBLIC_API', true, null);

    $say(sprintf('  linked %s -> %s (%s)', $brand['name'], $r['channel_id'], $r['title'] ?: '?'));
    if ($r['error'] !== '') $say('  note: ' . $r['error']);

    if (!empty($r['stats'])) {
        $yt->recordSnapshot($chId, $r['stats']);
        $s = $r['stats'];
        $say(sprintf('  subs %s, lifetime views %s, videos %s',
            $s['subs'] === null ? '?' : number_format($s['subs']),
            $s['views'] === null ? '?' : number_format($s['views']),
            $s['videos'] === null ? '?' : number_format($s['videos'])));
    }

    $n = 0;
    try {
        $n = $yt->readFeed($r['channel_id'], $chId, (int)$brand['id'], 365);
        $say("  pulled $n video(s), each with a working link");
    } catch (Throwable $e) {
        $say('  pull deferred: ' . $e->getMessage());
    }
    exit(0);
}

/* ---------------- --subs ---------------- */
if (isset($opt['subs'])) {
    foreach (Db::rows(
        "SELECT id, external_id, brand_id FROM sl_channel
          WHERE platform='YOUTUBE' AND status='ACTIVE' AND external_id REGEXP '^UC'") as $ch) {
        $st = $yt->pageStatsById((string)$ch['external_id']);
        if ($st['subs'] === null && $st['views'] === null && $st['videos'] === null) {
            $say('no stats for channel ' . $ch['external_id']);
            continue;
        }
        $yt->recordSnapshot((int)$ch['id'], $st);
        $say(sprintf('%d subs=%s views=%s videos=%s', (int)$ch['id'],
            $st['subs'] === null ? '-' : number_format($st['subs']),
            $st['views'] === null ? '-' : number_format($st['views']),
            $st['videos'] === null ? '-' : number_format($st['videos'])));
        usleep(400000);
    }
    exit(0);
}

/* ---------------- --pull ---------------- */
$lockFile = SL_ROOT . '/storage/.ytfeed.lock';
if (!is_dir(dirname($lockFile))) @mkdir(dirname($lockFile), 0770, true);
$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) { $say('already running'); exit(0); }

try {
    $unit = isset($opt['unit']) ? (int)$opt['unit'] : null;
    $days = (int)($opt['days'] ?? 365);

    $r = $yt->sweep($unit, $days);
    $say(sprintf('read %d channel(s), %d video(s)', $r['channels'], $r['videos']));
    foreach (array_slice($r['errors'], 0, 10) as $e) echo "  ! $e\n";

    if ($r['channels'] === 0) {
        $say('No YouTube channel is linked yet. Link one:');
        echo "  php bin/yt-feed.php --link=anwar-cement-sheet=UClFktTqhS5-YlvRwUfkpudw\n";
    }

    $v = (int)Db::one("SELECT COUNT(*) FROM sl_content WHERE platform='YOUTUBE' AND permalink <> ''", [], 0);
    $say("$v YouTube post(s) on file with a working link");
    exit($r['errors'] ? 2 : 0);

} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
