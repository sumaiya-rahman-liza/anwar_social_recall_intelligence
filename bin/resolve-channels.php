<?php
declare(strict_types=1);

/*
 * Find the competitors' YouTube channels.
 *
 *   php bin/resolve-channels.php                 suggest, change nothing
 *   php bin/resolve-channels.php --apply         save matches at/above the threshold
 *   php bin/resolve-channels.php --min=0.85      how close the name must be
 *   php bin/resolve-channels.php --brand=bsrm    one brand
 *   php bin/resolve-channels.php --max=20        stop after N searches (quota)
 *
 * WHY THIS IS A SEPARATE SCRIPT AND NOT PART OF THE SYNC
 * -----------------------------------------------------
 * YouTube's search costs 100 quota units; every other call costs 1. The
 * daily allowance is 10,000. Searching 41 competitors is 4,100 units --
 * nearly half a day's budget -- so it is run deliberately, once, and
 * then never again for a brand that has been resolved. Putting it in
 * the sync would spend the whole allowance by Tuesday.
 *
 * WHY IT DOES NOT MARK ANYTHING VERIFIED
 * --------------------------------------
 * "Crown Cement", "Crown Cement Bangladesh" and a fan channel called
 * "Crown Cement Official" are three different answers and only a person
 * can say which is the company. --apply saves the best match so the
 * data starts flowing, but leaves `verified` at 0, and the Channels
 * screen shows unverified handles differently. A wrong handle is worse
 * than a missing one: it produces confident numbers about somebody
 * else's channel.
 *
 * Facebook, Instagram and TikTok have no equivalent. Instagram's
 * business_discovery needs the exact username with no search at all;
 * Facebook Page search needs the same approval that reading a Page
 * does; TikTok has no commercial API. Those handles are found by a
 * person looking once, and typed in on the Channels screen.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Command line only.\n");
}

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
$apply = isset($opt['apply']);
$min   = (float)($opt['min'] ?? 0.80);
$max   = (int)($opt['max'] ?? 50);

if (!Db::installed()) {
    fwrite(STDERR, "Run database/001_schema.sql first.\n");
    exit(1);
}

$yt = new YouTubeCollector();
if (!$yt->ready()) {
    fwrite(STDERR, $yt->blockedReason() . "\n");
    exit(1);
}

$sql = "SELECT c.id, c.handle, c.external_id, b.name AS brand_name, b.company, b.slug, b.kind
          FROM sl_channel c
          JOIN sl_brand b ON b.id = c.brand_id
         WHERE c.platform = 'YOUTUBE' AND c.status = 'ACTIVE'
           AND c.access = 'UNRESOLVED' AND b.status = 'ACTIVE'";
$args = [];
if (isset($opt['brand']) && is_string($opt['brand'])) {
    $sql .= ' AND b.slug = ?';
    $args[] = $opt['brand'];
}
$todo = Db::rows($sql . ' ORDER BY b.kind, b.name', $args);

if (!$todo) {
    echo "Nothing left to resolve on YouTube.\n";
    exit(0);
}

printf("%d brand(s) to look for. Each search costs 100 quota units; budget allows about %d.\n\n",
    count($todo), intdiv(Env::int('YOUTUBE_QUOTA_BUDGET', 8000), 100));

$done = 0;
$saved = 0;
foreach ($todo as $ch) {
    if ($done >= $max) {
        echo "\nStopped at --max=$max. Re-run to continue.\n";
        break;
    }

    // Search the brand as the market says it, and the legal entity when
    // we have one -- "BSRM" and "BSRM Group of Companies" rank
    // differently and the second is often the official channel.
    $terms = array_values(array_unique(array_filter([
        (string)$ch['brand_name'],
        (string)$ch['company'],
    ])));

    $best = null;
    foreach ($terms as $term) {
        if ($done >= $max) break;
        $r = $yt->findChannel($term);
        $done++;
        if (!$r['ok']) {
            printf("  %-28s SEARCH FAILED: %s\n", mb_substr((string)$ch['brand_name'], 0, 28), $r['error']);
            if (str_contains($r['error'], 'uota')) break 2;   // out of quota: stop entirely
            continue;
        }
        foreach ($r['candidates'] as $c) {
            if ($best === null || $c['score'] > $best['score']) $best = $c;
        }
    }

    if ($best === null) {
        printf("  %-28s no candidates\n", mb_substr((string)$ch['brand_name'], 0, 28));
        continue;
    }

    $ok = $best['score'] >= $min;
    printf("  %-28s %-38s %.2f %s\n",
        mb_substr((string)$ch['brand_name'], 0, 28),
        mb_substr((string)$best['title'], 0, 38),
        $best['score'],
        $ok ? ($apply ? 'SAVED (unverified)' : 'would save') : 'below threshold, left alone');

    if ($ok && $apply) {
        BrandRegistry::setHandle(
            (int)$ch['id'],
            (string)$best['title'],
            (string)$best['external_id'],
            (string)$best['url'],
            'PUBLIC_API',
            false,              // never verified by a machine
            null);
        $saved++;
    }
}

printf("\n%d search(es), %d quota units, %d channel(s) saved.\n", $done, $yt->quotaUsed(), $saved);
if ($saved) {
    echo "Every one is UNVERIFIED. Open the Channels screen and confirm each against the real\n"
       . "channel before anybody quotes a number from it -- a wrong handle produces confident\n"
       . "figures about somebody else's channel.\n";
}
if (!$apply) {
    echo "\nNothing was written. Re-run with --apply to save the matches above.\n";
}
