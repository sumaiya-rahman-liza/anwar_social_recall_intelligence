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

/* ---------------- --find ---------------- */
//
// Discover channels for every blind brand, with no API key.
//
//   php bin/yt-feed.php --find             link what passes the gates
//   php bin/yt-feed.php --find --dry-run   show what would link, change nothing
//   php bin/yt-feed.php --find --brand=aramit
//
// Discovery was the one step that still needed the Data API: search
// costs 100 quota units, so 34 blind channels was a third of a day's
// allowance and in practice nobody ever spent it. searchChannels()
// reads the public results page instead, so this can simply be run.
//
// Every candidate passes the SAME two gates as a hand-typed handle:
// nameMatches() on the title, then confirm() against the channel's own
// feed. What links is saved verified=0 -- a name match is a good guess,
// and the Channels screen shows guesses differently until a person
// opens the channel and says it is really the company.
if (isset($opt['find'])) {
    $dry = isset($opt['dry-run']);
    $sql = "SELECT c.id channel_id, b.id brand_id, b.name, b.slug, b.company,
                   (SELECT GROUP_CONCAT(DISTINCT m.name SEPARATOR '|')
                      FROM sl_brand_market bm JOIN sl_market m ON m.id = bm.market_id
                     WHERE bm.brand_id = b.id) AS markets
              FROM sl_channel c JOIN sl_brand b ON b.id = c.brand_id
             WHERE c.platform='YOUTUBE' AND c.status='ACTIVE' AND b.status='ACTIVE'
               AND c.access='UNRESOLVED'";
    $args = [];
    if (isset($opt['brand']) && is_string($opt['brand'])) { $sql .= " AND b.slug = ?"; $args[] = $opt['brand']; }
    $rows = Db::rows($sql . " ORDER BY b.kind, b.name", $args);
    $say(count($rows) . ' blind YouTube channel(s)' . ($dry ? ' (dry run)' : ''));

    // The first dry run of the loose version of this would have linked
    // "PHP Türkiye" as PHP Family, "AKS Dusra" as Abul Khair Steel and
    // "Morium's Deen Diary" as the roofing brand -- 14 strangers out of
    // 34. nameMatches() alone cannot carry discovery, because search
    // candidates are adversarial in a way a hand-typed handle is not:
    // somewhere on YouTube there is an exact-name channel for almost
    // any short word. So a candidate links through one of two lanes,
    // and anything else is printed as a suggestion for a person:
    //
    //   phrase    the whole brand phrase is in the title (two or more
    //             distinctive words) -- "Seven Rings Cement" in "Seven
    //             Rings Cement". Safe on its own.
    //   context   weaker name evidence, so the channel's own blurb
    //             must ALSO say what industry it is in AND show a
    //             Bangladesh signal. "Shah Cement" passes; a namesake
    //             vlogger in Lahore does not.
    $norm = static fn(string $s): string =>
        trim(preg_replace('/\s+/u', ' ',
            mb_strtolower(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? '')) ?? '');
    $weak = ['group','ltd','limited','plc','bd','bangladesh','industries','company','co',
             'cement','steel','official','the','and','ispat','polymer','plastic','plastics'];
    // The context lane demands the brand's OWN industry, read off its
    // market rows -- not industry in general. With a generic word list,
    // "AFTAB FEED PRODUCTS LTD" (a poultry feed company) linked as the
    // uPVC pipe brand Aftab, and ACI -- registered under Pumps -- linked
    // to ACI Premio Plastics. Both are real Bangladeshi manufacturers;
    // neither is the company the register is tracking. Generic words
    // only when a brand has no market rows at all.
    $marketWords = static function (?string $markets): array {
        $generic = ['cement','concrete','steel','ispat','rod','rebar','pipe','upvc','pvc',
                    'polymer','plastic','tank','roof','sheet','galvani','sanitary'];
        $m = mb_strtolower((string)$markets);
        if (trim($m) === '') return $generic;
        $out = [];
        foreach ([
            'cement'  => ['cement', 'concrete'],
            'sheet'   => ['sheet', 'roof', 'galvani'],
            'roof'    => ['sheet', 'roof', 'galvani'],
            'pipe'    => ['pipe', 'upvc', 'pvc'],
            'fitting' => ['pipe', 'upvc', 'pvc', 'gi fitting'],
            'rebar'   => ['steel', 'rod', 'rebar', 'tmt', 'ispat'],
            'rod'     => ['steel', 'rod', 'rebar', 'tmt', 'ispat'],
            'steel'   => ['steel', 'rod', 'rebar', 'tmt', 'ispat'],
            'pump'    => ['pump'],
            'tank'    => ['tank', 'water'],
            'polymer' => ['polymer', 'plastic', 'pvc', 'pipe'],
            'plastic' => ['polymer', 'plastic', 'pvc'],
            'door'    => ['door', 'upvc'],
            'sanitary'=> ['sanitary', 'bathroom'],
        ] as $needle => $words) {
            if (str_contains($m, $needle)) $out = array_merge($out, $words);
        }
        return $out ? array_values(array_unique($out)) : $generic;
    };
    $hasIndustry = static function (string $t, array $words): bool {
        foreach ($words as $w) if (str_contains($t, $w)) return true;
        return false;
    };
    $hasBangladesh = static fn(string $t): bool =>
        str_contains($t, 'bangladesh') || str_contains($t, 'dhaka')
        || str_contains($t, 'chattogram') || str_contains($t, 'chittagong')
        || preg_match('/\bbd\b/', $t) === 1 || preg_match('/\p{Bengali}/u', $t) === 1;

    // The search page's blurb comes and goes between requests, so the
    // context lane reads the channel's own page instead: it publishes
    // a country field the owner set, and its description in full. One
    // extra free page per candidate that gets this far, cached so a
    // channel surfacing for several brands is fetched once.
    $pageCtx = [];
    $channelPage = static function (string $id) use (&$pageCtx): string {
        if (isset($pageCtx[$id])) return $pageCtx[$id];
        $r = Http::get('https://www.youtube.com/channel/' . rawurlencode($id) . '/about',
            ['Accept: text/html', 'Accept-Language: en']);
        $t = '';
        if ($r['status'] === 200) {
            if (preg_match('/"country":"([^"]{2,40})"/', $r['body'], $m)) $t .= ' country ' . $m[1];
            if (preg_match('/og:description" content="([^"]{0,400})/', $r['body'], $m)) {
                $t .= ' ' . html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $pageCtx[$id] = mb_strtolower($t);
    };

    $linked = 0; $skipped = 0;
    foreach ($rows as $row) {
        $brand = (string)$row['name'];
        $nb = $norm($brand);
        $nbTokens = array_values(array_diff(explode(' ', $nb), $weak));
        $industryWords = $marketWords($row['markets'] ?? null);

        // The company's legal name is a second brand phrase. "RSRM" is
        // the brand, "Ratanpur Steel Re-Rolling Mills" is the channel
        // YouTube actually has -- and the register already knows both.
        $nc = $norm((string)$row['company']);
        $ncTokens = array_values(array_diff(explode(' ', $nc), $weak));

        // The brand name first; the company and a country-qualified
        // form only as fallbacks. Each query is one free page.
        $queries = [$brand, $brand . ' Bangladesh'];
        if (trim((string)$row['company']) !== '' && (string)$row['company'] !== $brand) {
            $queries[] = (string)$row['company'];
        }

        // Collect every candidate first, then give the phrase lane
        // first refusal across ALL of them. First-hit-wins let "BENGAL
        // PLASTIC TRADERS" -- a dealer with a chatty description --
        // claim the brand while the manufacturer's own channel, two
        // results later with an empty blurb, never got looked at.
        $cands = [];
        $seenIds = [];
        foreach ($queries as $q) {
            foreach ($yt->searchChannels($q, 6) as $cand) {
                if (isset($seenIds[$cand['channel_id']])) continue;
                $seenIds[$cand['channel_id']] = true;
                $cands[] = $cand;
            }
            usleep(1200000); // be a polite guest between searches
        }

        $picked = null; $lane = ''; $why = '';
        foreach (['phrase', 'context'] as $want) {
            foreach ($cands as $cand) {
                // Never attach a channel that already carries another
                // brand: the same videos counted twice is exactly the
                // double-counting the unique keys elsewhere forbid.
                $owner = Db::one("SELECT b.name FROM sl_channel c JOIN sl_brand b ON b.id=c.brand_id
                                   WHERE c.external_id = ? AND c.brand_id <> ?",
                    [$cand['channel_id'], (int)$row['brand_id']]);
                if ($owner) { $why = $why ?: ('that channel already carries ' . $owner); continue; }

                $m = YouTubeFeedCollector::nameMatches($brand, $cand['title']);
                if (!$m['ok']) { $why = $why ?: $m['reason']; continue; }

                $nt = $norm($cand['title']);
                $blurb = $nt . ' ' . $norm($cand['desc'] ?? '');
                // Two or more words in the brand phrase, at least one
                // of them distinctive, and the whole phrase inside the
                // title. "Bengal Plastic" ⊂ "Bengal Plastics" and
                // "Shaktiman Cement" = "Shaktiman Cement" pass; "Crown
                // Cement" -- two ordinary words -- stays in the context
                // lane, because an exact-name channel with no blurb
                // could as easily be the Pakistani Crown Cement.
                // Reverse containment -- the phrase swallowing the
                // title -- only counts when the title itself has two or
                // more words. "Hatim Group" contains "Hatim", but the
                // one-word channel "Hatim" is a TV serial; a single
                // word proves nothing in either direction.
                $ntMulti = count(explode(' ', $nt)) >= 2;
                $phrase = (count(explode(' ', $nb)) >= 2 && count($nbTokens) >= 1
                            && (str_contains($nt, $nb) || ($ntMulti && str_contains($nb, $nt))))
                       || ($nc !== '' && count(explode(' ', $nc)) >= 2 && count($ncTokens) >= 1
                            && (str_contains($nt, $nc) || ($ntMulti && str_contains($nc, $nt))));
                // The context lane still needs the TITLE to carry a
                // distinctive brand word that is not itself the industry
                // word. "A1 Pump" and "LEO Pump BD" share only "pump",
                // which is the product, not the brand -- and LEO is a
                // different manufacturer. Industry + Bangladesh proves
                // the right market, never the right company.
                $distinct = false;
                foreach (array_merge($nbTokens, $ncTokens) as $tok) {
                    if (mb_strlen($tok) >= 2 && !in_array($tok, $industryWords, true)
                        && preg_match('/' . preg_quote($tok, '/') . '/u', $nt)) {
                        $distinct = true; break;
                    }
                }
                if ($want === 'context' && $distinct) {
                    $blurb .= ' ' . $channelPage($cand['channel_id']);
                }
                $ctx    = $distinct && $hasIndustry($blurb, $industryWords) && $hasBangladesh($blurb);
                $ok = $want === 'phrase' ? $phrase : $ctx;
                if (!$ok) {
                    if ($want === 'context' && !$phrase) {
                        $why = sprintf('"%s" matches the name but its page says nothing about '
                            . 'this industry in Bangladesh', $cand['title']);
                    }
                    continue;
                }

                $c = $yt->confirm($cand['channel_id']);
                if (!$c['ok']) { $why = $c['error']; continue; }
                // The feed's own title is authoritative; re-check it.
                $m2 = YouTubeFeedCollector::nameMatches($brand, $c['title'] ?: $cand['title']);
                if (!$m2['ok']) { $why = $m2['reason']; continue; }
                $picked = $c;
                $lane = $want;
                break 2;
            }
        }

        if ($picked === null) {
            $skipped++;
            $say(sprintf('  -    %-28s not linked%s', $brand,
                $why !== '' ? ' -- ' . mb_substr($why, 0, 90) : ' -- nothing matched'));
            continue;
        }

        $say(sprintf('  %s %-28s -> %s  (%s) [%s]', $dry ? 'DRY ' : 'LINK', $brand,
            $picked['channel_id'], $picked['title'], $lane));
        if ($dry) { $linked++; continue; }

        BrandRegistry::setHandle((int)$row['channel_id'], $picked['title'] ?: (string)$row['slug'],
            $picked['channel_id'], 'https://www.youtube.com/channel/' . $picked['channel_id'],
            'PUBLIC_API', false, null);
        try {
            $n = $yt->readFeed($picked['channel_id'], (int)$row['channel_id'], (int)$row['brand_id'], 365);
            $say("       pulled $n video(s)");
        } catch (Throwable $e) {
            $say('       pull deferred: ' . $e->getMessage());
        }
        $linked++;
    }
    $say(sprintf('%d linked, %d left blind', $linked, $skipped));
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
