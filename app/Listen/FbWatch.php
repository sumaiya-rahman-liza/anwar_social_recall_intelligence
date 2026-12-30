<?php
declare(strict_types=1);

/**
 * The Facebook watchlist: Pages and Groups, added by URL.
 *
 * Paste a URL, the system works out what it is, fetches its public
 * face, and keeps re-fetching it on the hourly schedule. The face is
 * what Facebook leaves readable without approval or a login:
 * the og: tags of the public HTML (title, description, picture) and,
 * where the markup carries one, the follower/member figure.
 *
 * Deliberately NOT here: reading group posts (Meta retired the Groups
 * API in 2024 -- no app can) and reading other Pages' posts (needs
 * the PPCA approval FB_PPCA_APPROVED already waits for). The fetch is
 * one anonymous GET of the public page, the same thing any logged-out
 * browser does -- no session, no pretending to be a person.
 */
final class FbWatch
{
    /** Schema 022 applied? */
    public static function ready(): bool
    {
        return (bool)Db::one(
            "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_name = 'sl_watch'", [], 0);
    }

    /* ============================================================
       PARSE · what did they paste?
       ============================================================ */

    /**
     * @return array{kind:string, slug:string, url:string}|null
     */
    public static function parse(string $url): ?array
    {
        $url = trim($url);
        if ($url === '') return null;
        if (!preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
        $p = parse_url($url);
        $host = strtolower((string)($p['host'] ?? ''));
        if (!str_contains($host, 'facebook.com') && !str_contains($host, 'fb.com')) return null;
        $path = trim((string)($p['path'] ?? ''), '/');
        parse_str((string)($p['query'] ?? ''), $q);

        // Groups first: facebook.com/groups/<id or slug>/...
        if (preg_match('~^groups/([^/]+)~i', $path, $m)) {
            $slug = $m[1];
            return ['kind' => 'GROUP', 'slug' => $slug,
                    'url' => 'https://www.facebook.com/groups/' . $slug . '/'];
        }
        // profile.php?id=123 -- a Page (or profile) by numeric id.
        if (stripos($path, 'profile.php') === 0 && !empty($q['id'])) {
            $slug = (string)$q['id'];
            return ['kind' => 'PAGE', 'slug' => $slug,
                    'url' => 'https://www.facebook.com/' . $slug];
        }
        // people/<Name>/<id>/
        if (preg_match('~^people/[^/]+/(\d+)~i', $path, $m)) {
            return ['kind' => 'PAGE', 'slug' => $m[1],
                    'url' => 'https://www.facebook.com/' . $m[1]];
        }
        // Plain page slug: facebook.com/AnwarCement (strip trailing bits).
        if (preg_match('~^([A-Za-z0-9.\-]+)~', $path, $m) && $m[1] !== ''
            && !in_array(strtolower($m[1]), ['watch', 'reel', 'share', 'photo', 'story.php', 'login'], true)) {
            return ['kind' => 'PAGE', 'slug' => $m[1],
                    'url' => 'https://www.facebook.com/' . $m[1]];
        }
        return null;
    }

    /* ============================================================
       FETCH · the public face, anonymously
       ============================================================ */

    /**
     * One anonymous GET of the public URL, read for its og: tags.
     *
     * @return array{ok:bool, name:string, about:string, pic:string, size:string, error:string}
     */
    public static function face(string $url): array
    {
        // One retry on a dead connection: the office host throws an
        // intermittent "self-signed certificate in certificate chain"
        // on cold connections (endpoint security in the TLS path), and
        // a second attempt clears it -- the same lesson AiEngine::post
        // already carries.
        $f = self::faceOnce($url);
        if (!$f['ok'] && (str_contains($f['error'], 'certificate') || str_contains($f['error'], 'empty body'))) {
            sleep(1);
            $f = self::faceOnce($url);
        }
        return $f;
    }

    private static function faceOnce(string $url): array
    {
        $out = ['ok' => false, 'name' => '', 'about' => '', 'pic' => '', 'size' => '', 'error' => ''];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 30,
            // A browser-shaped UA: facebook serves og: tags to crawlers
            // and browsers alike, but an obviously-bot UA gets less.
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) '
                                    . 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            CURLOPT_HTTPHEADER     => ['Accept-Language: en-US,en;q=0.9,bn;q=0.8'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($ca = Env::get('HTTP_CA_BUNDLE', '')) curl_setopt($ch, CURLOPT_CAINFO, $ca);
        $html   = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        if (!is_string($html) || $html === '') {
            $out['error'] = $err !== '' ? $err : "HTTP $status with an empty body.";
            return $out;
        }

        $meta = static function (string $prop) use ($html): string {
            if (preg_match('~<meta[^>]+property=["\']' . preg_quote($prop, '~') . '["\'][^>]+content=["\']([^"\']*)["\']~i', $html, $m)
             || preg_match('~<meta[^>]+content=["\']([^"\']*)["\'][^>]+property=["\']' . preg_quote($prop, '~') . '["\']~i', $html, $m)) {
                return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            return '';
        };

        $title = $meta('og:title');
        if ($title === '' && preg_match('~<title>([^<]+)</title>~i', $html, $m)) {
            $title = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        // Facebook suffixes " | Facebook" and login walls title as
        // "Log into Facebook" -- the second is a non-answer.
        $title = trim((string)preg_replace('~\s*[|\-–]\s*Facebook\s*$~i', '', $title));
        // "Log in", "Error", "Content Not Found": Facebook answered a
        // bot-shaped visitor with a wall, not the page. A non-answer.
        if ($title === '' || stripos($title, 'log in') !== false
            || stripos($title, 'log into') !== false
            || strcasecmp($title, 'Error') === 0
            || stripos($title, 'content not found') !== false
            || stripos($title, 'page not found') !== false) {
            $out['error'] = 'Facebook showed a wall instead of the public face this time. '
                          . 'The link stays on the list; the hourly sweep keeps trying.';
            return $out;
        }

        $about = $meta('og:description');
        // The description usually opens with the size: "Anwar Cement.
        // 1,234,567 likes · ..." or "Group. 45K members".
        $size = '';
        if (preg_match('~([\d.,]+\s*[KM]?)\s*(likes|followers|members)~iu', $about, $m)) {
            $size = trim($m[1]) . ' ' . strtolower($m[2]);
        }

        $out['ok']    = true;
        $out['name']  = mb_substr($title, 0, 300);
        $out['about'] = mb_substr($about, 0, 2000);
        $out['pic']   = mb_substr($meta('og:image'), 0, 600);
        $out['size']  = mb_substr($size, 0, 80);
        return $out;
    }

    /* ============================================================
       ADD · paste a URL, get a tracked row
       ============================================================ */

    /**
     * @return array{ok:bool, id:int, name:string, kind:string, error:string}
     */
    public static function add(string $url, ?int $sbu, string $who, string $givenName = ''): array
    {
        $t = self::parse($url);
        if ($t === null) {
            return ['ok' => false, 'id' => 0, 'name' => '', 'kind' => '',
                    'error' => 'That does not look like a facebook.com Page or Group link.'];
        }

        $dup = Db::row("SELECT id, name FROM sl_watch WHERE kind = ? AND slug = ?",
            [$t['kind'], $t['slug']]);
        if ($dup) {
            return ['ok' => false, 'id' => (int)$dup['id'], 'name' => (string)$dup['name'],
                    'kind' => $t['kind'],
                    'error' => 'Already on the list' . ($dup['name'] !== '' ? ' as "' . $dup['name'] . '"' : '') . '.'];
        }

        $f = self::face($t['url']);

        // Facebook walls most anonymous readers these days, so a name
        // typed by the person who pasted the link beats an empty one.
        // A name Facebook DID supply still wins -- it is the page's own.
        if ($f['name'] === '' && trim($givenName) !== '') {
            $f['name'] = mb_substr(trim($givenName), 0, 300);
        }

        // A Page may additionally answer Graph for its numeric id --
        // free when it works, nothing lost when it does not.
        $extId = ctype_digit($t['slug']) ? $t['slug'] : '';

        Db::run(
            "INSERT INTO sl_watch (kind, url, slug, external_id, name, about, pic_url,
                                   size_label, sbu_id, added_by, last_checked_at, last_error)
             VALUES (?,?,?,?,?,?,?,?,?,?, NOW(), ?)",
            [$t['kind'], $t['url'], $t['slug'], $extId,
             $f['name'], $f['about'] !== '' ? $f['about'] : null, $f['pic'], $f['size'],
             $sbu ?: null, mb_substr($who, 0, 120), $f['ok'] ? '' : mb_substr($f['error'], 0, 300)]);
        $id = (int)Db::one("SELECT LAST_INSERT_ID()");

        if ($f['ok']) self::snapshot($id, $f);

        return ['ok' => true, 'id' => $id,
                'name' => $f['name'] !== '' ? $f['name'] : $t['slug'],
                'kind' => $t['kind'],
                'error' => $f['ok'] ? '' : $f['error']];
    }

    private static function snapshot(int $watchId, array $f): void
    {
        Db::run(
            "INSERT INTO sl_watch_snapshot (watch_id, snap_date, name, size_label, about_hash)
             VALUES (?, CURDATE(), ?, ?, ?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), size_label = VALUES(size_label),
                                     about_hash = VALUES(about_hash)",
            [$watchId, $f['name'], $f['size'], md5((string)$f['about'])]);
    }

    /* ============================================================
       LOG A POST · the human half of group monitoring
       ============================================================ */

    /**
     * A person saw a post in a watched group and types it in: Meta
     * retired the Groups API in 2024, so for group CONTENT a member's
     * eyes are the only collector that exists. Thirty seconds of
     * pasting turns what they saw into a real mention -- it shows on
     * the Mentions screen, counts into brand health, and carries the
     * group's name and who logged it.
     *
     * @param array{url?:string, text:string, author?:string, said?:string,
     *              brand_id?:int, sentiment?:string, tag?:string} $in
     * @return array{ok:bool, error:string}
     */
    public static function logPost(int $watchId, array $in, string $who): array
    {
        $w = Db::row("SELECT * FROM sl_watch WHERE id = ?", [$watchId]);
        if (!$w) return ['ok' => false, 'error' => 'That watch target no longer exists.'];

        $text = trim((string)($in['text'] ?? ''));
        if ($text === '') return ['ok' => false, 'error' => 'Paste at least the text of the post.'];
        $url = trim((string)($in['url'] ?? ''));

        // The group becomes a community row, so the Mentions and
        // Community screens see it like any other gathering place.
        $commName = (string)($w['name'] !== '' ? $w['name'] : $w['slug']);
        Db::run("INSERT INTO sl_community (platform, name, handle, url, kind)
                 VALUES ('FACEBOOK', ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE url = VALUES(url), kind = VALUES(kind)",
            [mb_substr($commName, 0, 160), mb_substr((string)$w['slug'], 0, 160),
             mb_substr((string)$w['url'], 0, 400), (string)$w['kind'] === 'GROUP' ? 'GROUP' : 'PAGE']);
        $commId = (int)Db::one("SELECT id FROM sl_community WHERE platform='FACEBOOK' AND name = ?",
            [mb_substr($commName, 0, 160)], 0);

        // The post URL carries an id when it carries anything; failing
        // that, the content itself is the identity -- the same post
        // logged twice stays one row.
        $ext = 'grp_' . md5($url !== '' ? $url : ($watchId . '|' . $text));

        $said = trim((string)($in['said'] ?? ''));
        $sent = in_array($in['sentiment'] ?? '', ['POS', 'NEU', 'NEG'], true) ? $in['sentiment'] : 'UNKNOWN';
        $tag  = in_array($in['tag'] ?? '', ['QUESTION', 'LEAD', 'COMPLAINT', 'PRAISE', 'OTHER'], true)
              ? (string)$in['tag'] : '';
        $brand = (int)($in['brand_id'] ?? 0);

        Db::run(
            "INSERT INTO sl_mention
               (brand_id, sbu_id, platform, ext_id, found_at, said_at, author, author_handle,
                body, url, sentiment, tag, community_id, lang,
                is_seeded, is_demo, risk, evidence, source_kind)
             VALUES (?,?,'FACEBOOK',?,NOW(),?,?,?,?,?,?,?,?,?, 0, 0,
                     ?, ?, 'MANUAL')
             ON DUPLICATE KEY UPDATE
               body = VALUES(body), sentiment = VALUES(sentiment), tag = VALUES(tag),
               community_id = VALUES(community_id)",
            [$brand > 0 ? $brand : null,
             $w['sbu_id'] !== null ? (int)$w['sbu_id'] : null,
             $ext,
             $said !== '' ? $said . ' 00:00:00' : date('Y-m-d H:i:s'),
             mb_substr(trim((string)($in['author'] ?? '')), 0, 190),
             mb_substr(trim((string)($in['author'] ?? '')), 0, 160),
             mb_substr($text, 0, 4000),
             mb_substr($url, 0, 600),
             $sent, $tag,
             $commId > 0 ? $commId : null,
             preg_match('/\p{Bengali}/u', $text) ? 'bn' : 'en',
             $tag === 'COMPLAINT' ? 'HIGH' : 'LOW',
             $url !== '' ? 'VERIFIED' : 'NO_LINK']);

        return ['ok' => true, 'error' => ''];
    }

    /* ============================================================
       IMPORT · Fanpage Karma's export becomes the portal's record
       ============================================================ */

    /**
     * One CSV from a rival-tracking tool's export. Fanpage Karma's
     * dashboard export is the reference shape (semicolon separated:
     * Date;Profile;Message;Post interaction rate;Profile-ID;Post-ID;
     * Link;Image Link), and Metricool's competitor export is accepted
     * too: the delimiter is sniffed and the headers are matched by
     * meaning, not by exact spelling. Rival posts land in sl_content
     * under the rival brand's FACEBOOK channel, so the Competitor
     * posts screen and the FB watchlist show them next to the same
     * rivals' YouTube videos. The interaction rate rides in the
     * title, since a rate is what the export carries and honesty
     * beats a guessed count. Re-importing the same file converges:
     * Post-ID is the identity.
     *
     * @return array{posts:int, skipped:int, unmatched:string[]}
     */
    public static function importFpkCsv(string $csv): array
    {
        $out = ['posts' => 0, 'skipped' => 0, 'unmatched' => []];
        $csv = (string)preg_replace('/^\xEF\xBB\xBF/', '', $csv);

        // A real CSV parser, not a line splitter: the Message field
        // carries the post's own newlines inside its quotes, and
        // splitting on \n shredded rows into nonsense.
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $csv);
        rewind($fh);

        // FPK speaks in semicolons, Metricool in commas: whichever
        // appears more in the header line is the file's delimiter.
        $headLine = strtok($csv, "\r\n") ?: '';
        $delim = substr_count($headLine, ';') >= substr_count($headLine, ',') ? ';' : ',';

        $head = fgetcsv($fh, 0, $delim, '"', '\\');
        $idx = self::mapHeaders((array)$head);

        // The Overview tab exports per-rival FIGURES rather than
        // posts: "Followers by profile" carries each Page's follower
        // count and -- better -- its REAL Facebook Page id. Those
        // become daily snapshots, so the Competitors screens grow
        // rival Facebook trend lines.
        if (isset($idx['Follower'], $idx['Profile-ID']) && !isset($idx['Post-ID'])) {
            return self::importFpkFollowers($fh, $idx, $delim);
        }

        // A post file needs when, who, what -- and at least one of a
        // post id or a link to serve as the row's identity.
        if (!isset($idx['Date'], $idx['Profile'], $idx['Message'])
            || (!isset($idx['Post-ID']) && !isset($idx['Link']))) {
            fclose($fh);
            $out['unmatched'][] = "Skipped a file that is neither a post export nor a followers chart.";
            return $out;
        }

        $norm = static fn(string $s): string =>
            (string)preg_replace('/[^a-z0-9]+/', '', mb_strtolower($s));
        $brandCache = [];
        $watched = [];
        $unmatched = [];

        while (($c = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
            if ($c === [null] || count($c) < 3) continue;
            $profile = trim((string)($c[$idx['Profile']] ?? ''));
            $postId  = isset($idx['Post-ID']) ? trim((string)($c[$idx['Post-ID']] ?? '')) : '';
            $link    = isset($idx['Link']) ? trim((string)($c[$idx['Link']] ?? '')) : '';
            if ($postId === '' && $link !== '') $postId = 'fb_' . md5($link);
            if ($profile === '' || $postId === '') { $out['skipped']++; continue; }

            if (!array_key_exists($profile, $brandCache)) {
                $b = Db::row("SELECT id, kind FROM sl_brand WHERE name = ?", [$profile]);
                if (!$b) {
                    foreach (Db::rows("SELECT id, name, kind FROM sl_brand") as $r) {
                        if ($norm((string)$r['name']) === $norm($profile)) { $b = $r; break; }
                    }
                }
                $brandCache[$profile] = $b ? ['id' => (int)$b['id'], 'kind' => (string)$b['kind']] : null;
            }
            if ($brandCache[$profile] === null) {
                $unmatched[$profile] = true; $out['skipped']++; continue;
            }
            $brandId = $brandCache[$profile]['id'];
            $isRival = $brandCache[$profile]['kind'] === 'COMPETITOR';

            $chId = (int)Db::one("SELECT id FROM sl_channel WHERE brand_id = ? AND platform = 'FACEBOOK'",
                [$brandId], 0);
            if ($chId === 0) {
                Db::run("INSERT INTO sl_channel (brand_id, platform, access, handle)
                         VALUES (?, 'FACEBOOK', 'PUBLIC_API', ?)",
                    [$brandId, mb_substr($profile, 0, 190)]);
                $chId = (int)Db::one("SELECT LAST_INSERT_ID()");
            }

            // The posts file carries the rival's true Page id too: a
            // channel that never knew its id learns it here, and the
            // Page joins the watchlist so the hourly sweep starts its
            // follower/name history without anyone pasting a URL.
            $pageId = isset($idx['Profile-ID']) ? trim((string)($c[$idx['Profile-ID']] ?? '')) : '';
            if (ctype_digit($pageId)) {
                Db::run("UPDATE sl_channel SET external_id = ?,
                                url = IF(url='', CONCAT('https://www.facebook.com/', ?), url)
                          WHERE id = ? AND external_id = ''", [$pageId, $pageId, $chId]);
                if ($isRival && !isset($watched[$pageId])) {
                    $watched[$pageId] = true;
                    self::watchRival($profile, $pageId, self::brandUnit($brandId));
                }
            }

            // "12/16/26, 7:00 PM", with a narrow no-break space before
            // PM, because exports love invisible characters.
            $raw = str_replace(["\u{202F}", "\u{00A0}", ','], [' ', ' ', ''], (string)($c[$idx['Date']] ?? ''));
            $ts = strtotime($raw) ?: time();

            $msg  = (string)($c[$idx['Message']] ?? '');
            $rate = isset($idx['Post interaction rate'])
                  ? trim((string)($c[$idx['Post interaction rate']] ?? '')) : '';
            // FPK speaks in raw fractions (0.0569 = 5.69%); Metricool
            // in already-percent figures (5.69). Values at or under 1
            // are fractions, anything above already percent.
            if ($rate !== '' && is_numeric($rate)) {
                $v = (float)$rate;
                if ($v <= 1) $v *= 100;
                $rate = rtrim(rtrim(number_format($v, 2), '0'), '.') . '%';
            }
            $title = trim((string)strtok($msg, "\n"));
            if ($rate !== '') $title .= ($title !== '' ? '  ·  ' : '') . 'interaction ' . $rate;

            // A row with no Link still gets a permalink when the
            // Post-ID carries Facebook's native page_post shape --
            // otherwise the demo filter on every competitor screen
            // would hide a real, openable post.
            if ($link === '' && preg_match('/^(\d+)_(\d+)$/', $postId, $pm)) {
                $link = 'https://www.facebook.com/' . $pm[1] . '/posts/' . $pm[2];
            }

            Db::run(
                "INSERT INTO sl_content (channel_id, platform, ext_id, published_at, kind, title, body, permalink, lang)
                 VALUES (?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body),
                                         permalink = VALUES(permalink)",
                [$chId, 'FACEBOOK', mb_substr($postId, 0, 160), date('Y-m-d H:i:s', $ts), 'post',
                 mb_substr($title, 0, 400), $msg,
                 mb_substr($link, 0, 600),
                 preg_match('/\p{Bengali}/u', $msg) ? 'bn' : 'en']);
            $out['posts']++;
        }
        fclose($fh);
        $out['unmatched'] = array_keys($unmatched);
        return $out;
    }

    /**
     * Headers matched by meaning: FPK's exact names stay themselves,
     * Metricool's and other tools' spellings fold into the same
     * canonical keys. Returns canonical name => column index.
     */
    private static function mapHeaders(array $head): array
    {
        $canon = [
            'Date'          => ['date', 'published', 'published at', 'publication date', 'creation date'],
            'Profile'       => ['profile', 'page', 'page name', 'profile name', 'account', 'account name'],
            'Message'       => ['message', 'text', 'content', 'caption', 'post text'],
            'Post-ID'       => ['post-id', 'post id', 'postid'],
            'Link'          => ['link', 'url', 'post link', 'link to post', 'permalink', 'post url'],
            'Post interaction rate' => ['post interaction rate', 'interaction rate', 'engagement rate'],
            'Profile-ID'    => ['profile-id', 'profile id', 'page id', 'page-id'],
            'Follower'      => ['follower', 'followers', 'fans'],
            'Social network' => ['social network', 'network', 'platform'],
        ];
        $idx = [];
        foreach ($head as $i => $h) {
            $h = mb_strtolower(trim((string)$h));
            foreach ($canon as $name => $aliases) {
                if (!isset($idx[$name]) && in_array($h, $aliases, true)) { $idx[$name] = $i; break; }
            }
        }
        return $idx;
    }

    /**
     * A rival Page the import just identified joins the watchlist by
     * itself -- the hourly sweep then keeps its public face and size
     * history exactly as if someone had pasted the URL. A Page already
     * on the list (by id, or added by hand under its username) is
     * left alone.
     */
    private static function watchRival(string $name, string $pageId, ?int $sbuId = null): void
    {
        if (!self::ready()) return;
        $existing = Db::row(
            "SELECT id, sbu_id FROM sl_watch WHERE kind = 'PAGE'
               AND (slug = ? OR external_id = ? OR name = ?) LIMIT 1",
            [$pageId, $pageId, $name]);
        if ($existing) {
            // A rival watched before unit scoping existed was stored with
            // a NULL sbu_id and so showed under every unit. Now that the
            // import knows its unit, teach the old row -- re-importing is
            // the repair, no migration needed.
            if ($sbuId !== null && $existing['sbu_id'] === null) {
                Db::run("UPDATE sl_watch SET sbu_id = ? WHERE id = ?", [$sbuId, (int)$existing['id']]);
            }
            return;
        }
        Db::run(
            "INSERT INTO sl_watch (kind, url, slug, external_id, name, sbu_id, added_by)
             VALUES ('PAGE', ?, ?, ?, ?, ?, 'rival-posts import')",
            ['https://www.facebook.com/' . $pageId, $pageId, $pageId, mb_substr($name, 0, 300), $sbuId]);
    }

    /**
     * Which unit a rival belongs to, so its auto-added watch row and its
     * posts land under the right unit's screens. A competitor carries no
     * sbu_id of its own (it is group-wide), so the unit is read from the
     * market it fights in: Shah Cement competes in a Cement market, RFL in
     * a Polymer one. Null when the brand is in no scoped market yet.
     */
    private static function brandUnit(int $brandId): ?int
    {
        $u = Db::one("SELECT sbu_id FROM sl_brand WHERE id = ? AND sbu_id IS NOT NULL", [$brandId]);
        if ($u) return (int)$u;
        $u = Db::one(
            "SELECT mk.sbu_id FROM sl_brand_market bm
               JOIN sl_market mk ON mk.id = bm.market_id
              WHERE bm.brand_id = ? AND mk.sbu_id IS NOT NULL
              ORDER BY mk.sbu_id LIMIT 1", [$brandId]);
        return $u ? (int)$u : null;
    }

    /**
     * "Followers by profile": one row per tracked Page with its
     * follower count and true Page id. Followers land as today's
     * sl_channel_snapshot (source IMPORT), and a channel that never
     * knew its Page's real id learns it here.
     *
     * @param resource $fh positioned after the header row
     */
    private static function importFpkFollowers($fh, array $idx, string $delim = ';'): array
    {
        $out = ['posts' => 0, 'followers' => 0, 'skipped' => 0, 'unmatched' => []];
        $norm = static fn(string $s): string =>
            (string)preg_replace('/[^a-z0-9]+/', '', mb_strtolower($s));
        $unmatched = [];
        $watched = [];

        while (($c = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
            $profile = trim((string)($c[$idx['Profile']] ?? ''));
            $network = isset($idx['Social network']) ? trim((string)($c[$idx['Social network']] ?? '')) : 'FACEBOOK';
            $value   = (string)($c[$idx['Follower']] ?? '');
            $pageId  = trim((string)($c[$idx['Profile-ID']] ?? ''));
            if ($profile === '' || strtoupper($network) !== 'FACEBOOK' || !is_numeric($value)) {
                $out['skipped']++; continue;
            }

            $b = Db::row("SELECT id, kind FROM sl_brand WHERE name = ?", [$profile]);
            if (!$b) {
                foreach (Db::rows("SELECT id, name, kind FROM sl_brand") as $r) {
                    if ($norm((string)$r['name']) === $norm($profile)) { $b = $r; break; }
                }
            }
            if (!$b) { $unmatched[$profile] = true; $out['skipped']++; continue; }
            $brandId = (int)$b['id'];

            $chId = (int)Db::one("SELECT id FROM sl_channel WHERE brand_id = ? AND platform = 'FACEBOOK'",
                [$brandId], 0);
            if ($chId === 0) {
                Db::run("INSERT INTO sl_channel (brand_id, platform, access, handle)
                         VALUES (?, 'FACEBOOK', 'PUBLIC_API', ?)", [$brandId, mb_substr($profile, 0, 190)]);
                $chId = (int)Db::one("SELECT LAST_INSERT_ID()");
            }
            if (ctype_digit($pageId)) {
                Db::run("UPDATE sl_channel SET external_id = ?,
                                url = IF(url='', CONCAT('https://www.facebook.com/', ?), url)
                          WHERE id = ? AND external_id = ''", [$pageId, $pageId, $chId]);
                if ((string)$b['kind'] === 'COMPETITOR' && !isset($watched[$pageId])) {
                    $watched[$pageId] = true;
                    self::watchRival($profile, $pageId, self::brandUnit($brandId));
                }
            }

            Db::run("INSERT INTO sl_channel_snapshot (channel_id, snap_date, followers, source)
                     VALUES (?, CURDATE(), ?, 'IMPORT')
                     ON DUPLICATE KEY UPDATE followers = VALUES(followers), source = 'IMPORT'",
                [$chId, (int)round((float)$value)]);
            $out['followers']++;
        }
        fclose($fh);
        $out['unmatched'] = array_keys($unmatched);
        return $out;
    }

    /* ============================================================
       SWEEP · the continuous part, on the hourly schedule
       ============================================================ */

    /**
     * Re-read every ACTIVE target, record what changed. Gentle on
     * purpose: stalest first, bounded per run, one plain GET each.
     *
     * @return array{checked:int, changed:int, errors:int}
     */
    public static function sweep(int $limit = 30): array
    {
        $out = ['checked' => 0, 'changed' => 0, 'errors' => 0];
        if (!self::ready()) return $out;

        $rows = Db::rows(
            "SELECT * FROM sl_watch WHERE status = 'ACTIVE'
              ORDER BY (last_checked_at IS NULL) DESC, last_checked_at
              LIMIT " . max(1, $limit));

        foreach ($rows as $w) {
            $f = self::face((string)$w['url']);
            $out['checked']++;

            if (!$f['ok']) {
                $out['errors']++;
                Db::run("UPDATE sl_watch SET last_checked_at = NOW(), last_error = ? WHERE id = ?",
                    [mb_substr($f['error'], 0, 300), (int)$w['id']]);
                continue;
            }

            // What moved since last look? Names and sizes are the two
            // things worth a sentence; the description is hashed into
            // the snapshot so a repitch shows in history.
            $changes = [];
            if ($f['name'] !== '' && $f['name'] !== (string)$w['name']) {
                $changes[] = 'renamed from "' . $w['name'] . '" to "' . $f['name'] . '"';
            }
            if ($f['size'] !== '' && $f['size'] !== (string)$w['size_label']) {
                $changes[] = 'size ' . ($w['size_label'] !== '' ? $w['size_label'] . ' → ' : 'now ') . $f['size'];
            }

            Db::run(
                "UPDATE sl_watch
                    SET name = ?, about = ?, pic_url = ?, size_label = ?,
                        last_checked_at = NOW(), last_error = '',
                        last_change = IF(? <> '', CONCAT(DATE_FORMAT(NOW(), '%b %e'), ': ', ?), last_change)
                  WHERE id = ?",
                [$f['name'] !== '' ? $f['name'] : $w['name'],
                 $f['about'] !== '' ? $f['about'] : $w['about'],
                 $f['pic'] !== '' ? $f['pic'] : $w['pic_url'],
                 $f['size'] !== '' ? $f['size'] : $w['size_label'],
                 implode('; ', $changes), mb_substr(implode('; ', $changes), 0, 460),
                 (int)$w['id']]);

            self::snapshot((int)$w['id'], $f);
            if ($changes) $out['changed']++;
        }
        return $out;
    }
}
