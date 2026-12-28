<?php
declare(strict_types=1);

/**
 * Our own Facebook Pages, over the marketing app's HTTP API.
 *
 * WHY THIS EXISTS WHEN FacebookOwnCollector ALREADY DOES
 * ------------------------------------------------------
 * FacebookOwnCollector reads aop_mkt's dm_* tables over a database
 * connection -- which was right when both apps shared one MySQL on the
 * office LAN, and is impossible now that this portal runs on a cloud
 * host that cannot reach that database. But the marketing app itself is
 * public at mkt.a1polymer.net, holds the Page tokens, re-reads every
 * Anwar Page hourly, and serves the result to its own screens through
 * api.php?path=dm/monitor: permalink, measured reach, views, reactions,
 * comments, shares and clicks per post.
 *
 * Asking Facebook directly was tried and refused: the Graph API answers
 * every page read -- including our own Pages -- with "requires the
 * pages_read_engagement permission or the Page Public Content Access
 * feature". A Page admin token would fix that; until one is issued, the
 * marketing app IS our Facebook access, and copying its numbers keeps
 * the two systems telling one story, which is also why the LAN
 * collector read dm_* instead of Facebook.
 *
 * WHAT IT MEANS FOR THE REST OF THE PORTAL
 * ----------------------------------------
 * These posts carry a MEASURED reach -- the only measured reach in the
 * system -- so this is what ReachModel calibrates the competitor
 * estimates on. Every post links to the live facebook.com permalink, so
 * the rows count as evidence.
 *
 * THE LOGIN IS PER UNIT, DELIBERATELY
 * -----------------------------------
 * The marketing app scopes its session by the sbu chosen at login, and
 * dm/monitor answers only for that unit's Page. So the sweep signs in
 * once per unit rather than once in total. The credential comes from
 * MKT_BRIDGE_ID / MKT_BRIDGE_PASS in the environment -- a real staff
 * login on the marketing app, stored next to the other keys and never
 * in code.
 */
final class MktBridgeCollector extends Collector
{
    private const MAX_DAYS = 90;   // dm/monitor's own ceiling; asking for more returns 90

    /**
     * Which staff id signs in for which marketing-app sbu.
     *
     * The marketing app binds each staff login to ONE sbu -- unit 1's id can
     * open A1 Polymer's section and nothing else -- so a single credential swept
     * one unit and silently skipped the rest. MKT_BRIDGE_IDS carries
     * the map ("1:ID1,2:ID2,3:ID3,4:ID4"), one password for
     * all, which is how those accounts are actually set up.
     */
    private function idMap(): array
    {
        $out = [];
        foreach (explode(',', Env::get('MKT_BRIDGE_IDS', '')) as $pair) {
            [$sbu, $id] = array_pad(explode(':', trim($pair), 2), 2, '');
            if ($sbu !== '' && $id !== '') $out[(int)$sbu] = trim($id);
        }
        // A single MKT_BRIDGE_ID still works: it sweeps its own unit.
        if (!$out && Env::get('MKT_BRIDGE_ID', '') !== '') {
            foreach ([1, 2, 3, 4, 5] as $sbu) $out[$sbu] = Env::get('MKT_BRIDGE_ID', '');
        }
        return $out;
    }

    private string $base;
    private string $cookieJar = '';

    public function __construct(?string $runId = null)
    {
        // The parent seeds $runId, a typed property: skipping it leaves
        // the property uninitialized and the first logStart() dies.
        parent::__construct($runId);
        $this->base = rtrim(Env::get('MKT_BRIDGE_URL', 'https://mkt.a1polymer.net'), '/');
    }

    public function platform(): string { return 'FACEBOOK'; }

    public function ready(): bool
    {
        return $this->idMap() !== [] && Env::get('MKT_BRIDGE_PASS', '') !== '';
    }

    public function blockedReason(): string
    {
        if ($this->ready()) return '';
        return 'Set MKT_BRIDGE_ID and MKT_BRIDGE_PASS (a staff login on mkt.a1polymer.net) in the '
             . 'environment. The marketing app already holds the Facebook Page tokens and re-reads '
             . 'every Anwar Page hourly; this collector copies its numbers so both systems agree.';
    }

    /** The sweep is per unit, not per channel -- see collect(). */
    private bool $swept = false;

    /**
     * @param array $channel unused -- the sweep is per unit, not per channel.
     *
     * SyncRunner dispatches one collector instance per (platform,
     * access) and calls collect() once per due channel -- five OWNED
     * Facebook channels would mean five identical full sweeps against
     * the marketing app. The first call does the work; the rest
     * acknowledge it, and noteSync() below is what stops the same
     * channels coming up due again this run.
     */
    public function collect(array $channel, int $days = 90): array
    {
        if ($this->swept) {
            if (!empty($channel['id'])) BrandRegistry::noteSync((int)$channel['id'], true);
            return ['ok' => true, 'items' => 0, 'error' => ''];
        }
        $this->swept = true;
        $r = $this->sweep($days);
        if (!empty($channel['id'])) BrandRegistry::noteSync((int)$channel['id'], $r['errors'] === [],
            implode('; ', $r['errors']));
        return ['ok' => $r['errors'] === [], 'items' => $r['posts'], 'error' => implode('; ', $r['errors'])];
    }

    /**
     * @return array{units:int, posts:int, mentions:int, errors:string[]}
     */
    public function sweep(int $days = 90): array
    {
        $out = ['units' => 0, 'posts' => 0, 'mentions' => 0, 'errors' => []];
        if (!$this->ready()) { $out['errors'][] = $this->blockedReason(); return $out; }

        $days = min(max(1, $days), self::MAX_DAYS);

        foreach ($this->idMap() as $sbu => $staffId) {
            $logId = $this->logStart(null);
            try {
                if (!$this->login($sbu, $staffId)) {
                    // Unit 5 exists on the marketing app and not here;
                    // a refused login is a finding, not a failure.
                    $this->logEnd($logId, true, 0, "login refused for mkt sbu $sbu");
                    continue;
                }
                $j = $this->api('dm/monitor&days=' . $days);
                $posts = $j['posts'] ?? [];
                $n = 0;
                foreach ($posts as $p) $n += $this->savePost($p) ? 1 : 0;

                // The comments are the half that matters for sentiment.
                // Our own posts are our voice -- seeded, neutral by
                // definition -- so a portal that only holds posts shows
                // an NPS of exactly zero for ever. The audience lives in
                // the comments, and the marketing app has already had
                // them classified (sentiment, complaint/lead/praise
                // tags, urgency) by its own AI pass. Copying the result
                // is better than re-judging: one classification, one
                // story, same as the post numbers.
                $m = $this->saveComments();
                $out['mentions'] += $m;

                $out['units']++;
                $out['posts'] += $n;
                $this->logEnd($logId, true, $n + $m);
            } catch (Throwable $e) {
                $out['errors'][] = "mkt sbu $sbu: " . $e->getMessage();
                $this->logEnd($logId, false, 0, $e->getMessage());
            }
        }
        return $out;
    }

    /**
     * The unit's audience comments, paged out of dm/monitor/comments.
     *
     * by_page rows are our own replies and are skipped: a brand
     * answering itself is not the market speaking. Everything else is
     * an UNSEEDED mention -- a real person, with the marketing app's
     * sentiment and tag, and a permalink to the exact comment.
     */
    private function saveComments(int $cap = 400): int
    {
        $n = 0;
        for ($offset = 0; $offset < $cap; ) {
            $j = $this->api('dm/monitor/comments&filter=ALL&offset=' . $offset);
            $items = $j['items'] ?? [];
            if ($items === []) break;
            foreach ($items as $c) {
                $offset++;
                if (!empty($c['by_page'])) continue;
                if ($this->saveComment($c)) $n++;
            }
            if (count($items) < 40) break;   // the route pages by 40
        }
        return $n;
    }

    private function saveComment(array $c): bool
    {
        $page = trim((string)($c['post']['page'] ?? ''));
        $text = trim((string)($c['text'] ?? ''));
        $id   = (string)($c['id'] ?? '');
        if ($page === '' || $text === '' || $id === '') return false;

        $brand = $this->brandForPage($page);
        if ($brand === null) return false;

        $sent = match ((string)($c['sentiment'] ?? '')) {
            'POSITIVE' => 'POS',
            'NEGATIVE' => 'NEG',
            'NEUTRAL'  => 'NEU',
            default    => 'NEU',
        };
        $sbu = Db::one("SELECT COALESCE(b.sbu_id, MIN(mk.sbu_id)) FROM sl_brand b
                          LEFT JOIN sl_brand_market bm ON bm.brand_id = b.id
                          LEFT JOIN sl_market mk ON mk.id = bm.market_id
                         WHERE b.id = ? GROUP BY b.id, b.sbu_id", [(int)$brand['id']]);

        Db::run(
            "INSERT INTO sl_mention
               (brand_id, sbu_id, platform, ext_id, found_at, said_at, author, author_handle,
                body, url, parent_url, parent_title, sentiment, tag, lang, likes, engagement,
                is_seeded, is_demo, risk, evidence, source_kind, collected_run)
             VALUES (?,?, 'FACEBOOK', ?, NOW(), ?,?,?,?,?,?,?,?,?,?,?,?, 0, 0, ?, 'VERIFIED',
                     'MKT_BRIDGE', ?)
             ON DUPLICATE KEY UPDATE
               sentiment = VALUES(sentiment), tag = VALUES(tag), likes = VALUES(likes),
               risk = VALUES(risk), evidence = 'VERIFIED'",
            [
                (int)$brand['id'], $sbu === false ? null : $sbu,
                'mktc_' . $id, (string)($c['at'] ?? date('Y-m-d H:i:s')),
                mb_substr((string)($c['from'] ?? ''), 0, 190),
                mb_substr((string)($c['from'] ?? ''), 0, 160),
                mb_substr($text, 0, 4000),
                (string)($c['link'] ?? ''),
                (string)($c['post']['link'] ?? ''),
                mb_substr((string)($c['post']['title'] ?? ''), 0, 400),
                $sent,
                mb_substr((string)($c['tag'] ?? ''), 0, 30),
                preg_match('/\p{Bengali}/u', $text) ? 'bn' : 'en',
                (int)($c['likes'] ?? 0), (int)($c['likes'] ?? 0),
                !empty($c['urgent']) ? 'HIGH' : 'LOW',
                $this->runId,
            ]);
        return true;
    }

    /** One post from dm/monitor into content + metric + mention. */
    private function savePost(array $p): bool
    {
        $page = trim((string)($p['page'] ?? ''));
        $permalink = trim((string)($p['permalink'] ?? ''));
        $ref = (string)($p['post_ref'] ?? '');
        if ($page === '' || $permalink === '' || $ref === '') return false;

        $brand = $this->brandForPage($page);
        if ($brand === null) return false;
        $channelId = $this->ownedChannel((int)$brand['id'], $page);

        $reactions = isset($p['reactions']) ? (int)$p['reactions'] : null;
        $comments  = isset($p['comments'])  ? (int)$p['comments']  : null;
        $shares    = isset($p['shares'])    ? (int)$p['shares']    : null;
        $eng = ($reactions === null && $comments === null && $shares === null)
             ? null : (int)$reactions + (int)$comments + (int)$shares;

        $contentId = $this->saveContent($channelId, 'FACEBOOK', [
            'ext_id'       => 'mkt_' . $ref,
            'published_at' => (string)$p['created'],
            'kind'         => (string)($p['media_type'] ?? ''),
            'title'        => mb_substr(trim((string)($p['title'] ?? '')), 0, 400),
            'body'         => (string)($p['title'] ?? ''),
            'permalink'    => $permalink,
            'thumb_url'    => (string)($p['picture'] ?? ''),
            'lang'         => preg_match('/\p{Bengali}/u', (string)($p['title'] ?? '')) ? 'bn' : 'en',
        ]);
        if (!$contentId) return false;

        $this->saveMetric($contentId, date('Y-m-d'), [
            'views'      => $p['views'] ?? null,
            'reach'      => $p['reach'] ?? null,   // MEASURED -- the whole point
            'likes'      => $reactions,
            'comments'   => $comments,
            'shares'     => $shares,
            'clicks'     => $p['clicks'] ?? null,
            'engagement' => $eng,
        // 'OWN_INSIGHTS', not a new enum value: these numbers ARE our
        // Pages' own insights, the marketing app is merely the courier.
        ], 'OWN_INSIGHTS', $p);

        // The post is also a mention of the brand with a live permalink,
        // so Mentions, Share of voice and Brand health all see it.
        // is_seeded = 1: our own publishing, not the market talking.
        $sbu = Db::one("SELECT COALESCE(b.sbu_id, MIN(mk.sbu_id)) FROM sl_brand b
                          LEFT JOIN sl_brand_market bm ON bm.brand_id = b.id
                          LEFT JOIN sl_market mk ON mk.id = bm.market_id
                         WHERE b.id = ? GROUP BY b.id, b.sbu_id", [(int)$brand['id']]);
        $body = mb_substr((string)($p['title'] ?? ''), 0, 4000);
        Db::run(
            "INSERT INTO sl_mention
               (brand_id, sbu_id, platform, ext_id, found_at, said_at, author, author_handle,
                body, url, sentiment, lang, likes, engagement, est_reach,
                is_seeded, is_demo, risk, evidence, source_kind, collected_run)
             VALUES (?,?, 'FACEBOOK', ?, NOW(), ?,?,?,?,?, 'NEU', ?, ?, ?, ?, 1, 0, 'LOW',
                     'VERIFIED', 'MKT_BRIDGE', ?)
             ON DUPLICATE KEY UPDATE
               body = VALUES(body), likes = VALUES(likes), engagement = VALUES(engagement),
               est_reach = VALUES(est_reach), evidence = 'VERIFIED'",
            [
                (int)$brand['id'], $sbu === false ? null : $sbu,
                'mkt_' . $ref, (string)$p['created'],
                mb_substr($page, 0, 190), mb_substr($page, 0, 160),
                $body, $permalink,
                preg_match('/\p{Bengali}/u', $body) ? 'bn' : 'en',
                $reactions, $eng, isset($p['reach']) ? (int)$p['reach'] : null,
                $this->runId,
            ]);
        return true;
    }

    /**
     * The marketing app's Page name is the brand's name, with two
     * tolerances: match ignoring case and punctuation ("A1 Polymer"
     * in any spelling), and ignoring a trailing corporate suffix --
     * the Page is "Anwar Cement Ltd." and the brand is "Anwar
     * Cement", and that one word silently dropped every comment the
     * unit's Page received. Suffix-stripping is EXACT equality after
     * the strip, never containment: containment would hand "Anwar
     * Cement Sheet" to the Anwar Cement brand. A page with no
     * matching brand is skipped and said so, never guessed.
     */
    private function brandForPage(string $page): ?array
    {
        $b = Db::row("SELECT id, name, sbu_id FROM sl_brand
                       WHERE kind='OWN' AND status='ACTIVE' AND name = ?", [$page]);
        if ($b) return $b;
        $norm = static fn(string $s): string =>
            preg_replace('/[^a-z0-9]+/', '', mb_strtolower($s)) ?? '';
        $bare = static fn(string $s): string =>
            preg_replace('/(ltd|limited|plc|pvt|inc|co)$/', '', $s) ?? $s;
        $own = Db::rows("SELECT id, name, sbu_id FROM sl_brand
                          WHERE kind='OWN' AND status='ACTIVE'");
        foreach ($own as $row) {
            if ($norm((string)$row['name']) === $norm($page)) return $row;
        }
        foreach ($own as $row) {
            if ($bare($norm((string)$row['name'])) === $bare($norm($page))) return $row;
        }
        error_log("MktBridge: no OWN brand matches Facebook page '$page' -- post skipped");
        return null;
    }

    private function ownedChannel(int $brandId, string $page): int
    {
        $id = (int)Db::one("SELECT id FROM sl_channel
                             WHERE brand_id = ? AND platform = 'FACEBOOK'", [$brandId], 0);
        if ($id > 0) {
            Db::run("UPDATE sl_channel SET access='OWNED', verified=1,
                            handle = IF(handle='', ?, handle)
                      WHERE id = ?", [$page, $id]);
            return $id;
        }
        Db::run("INSERT INTO sl_channel (brand_id, platform, access, handle, verified)
                 VALUES (?, 'FACEBOOK', 'OWNED', ?, 1)", [$brandId, $page]);
        return (int)Db::pdo()->lastInsertId();
    }

    /* ---------------- the HTTP session ---------------- */

    private function login(int $sbu, string $staffId): bool
    {
        $this->cookieJar = '';
        $page = $this->http('GET', '/login.php');
        if (!preg_match('/name="_csrf" value="([^"]+)"/', $page, $m)) {
            throw new RuntimeException('no CSRF token on ' . $this->base . '/login.php');
        }
        $this->http('POST', '/login.php', http_build_query([
            '_csrf'    => $m[1],
            'staff_id' => $staffId,
            'password' => Env::get('MKT_BRIDGE_PASS', ''),
            'sbu_id'   => $sbu,
        ]));
        // Signed in when the dashboard no longer bounces to login.
        $probe = $this->httpStatus('GET', '/dashboard.php');
        return $probe === 200;
    }

    private function api(string $pathQuery): array
    {
        $body = $this->http('GET', '/api.php?path=' . $pathQuery);
        $j = json_decode($body, true);
        if (!is_array($j) || empty($j['ok'])) {
            throw new RuntimeException('mkt api ' . $pathQuery . ': '
                . mb_substr(is_array($j) ? (string)($j['message'] ?? 'not ok') : $body, 0, 160));
        }
        return $j;
    }

    private function http(string $method, string $path, string $post = ''): string
    {
        [$status, $body] = $this->request($method, $path, $post);
        if ($status >= 400) {
            throw new RuntimeException("$path HTTP $status");
        }
        return $body;
    }

    private function httpStatus(string $method, string $path): int
    {
        return $this->request($method, $path)[0];
    }

    /** @return array{0:int,1:string} */
    private function request(string $method, string $path, string $post = ''): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['User-Agent: ' . Http::UA, 'Accept: */*'];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 40,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
        ];
        // One cookie string per sweep-unit, held in memory. A file jar
        // would leak sessions between parallel runs.
        if ($this->cookieJar !== '') $opts[CURLOPT_COOKIE] = $this->cookieJar;
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $post;
        }
        $opts[CURLOPT_HEADERFUNCTION] = function ($c, string $line): int {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $line, $m)) {
                $pair = trim($m[1]);
                $name = strtok($pair, '=');
                // Replace an existing cookie of the same name.
                $kept = array_filter(explode('; ', $this->cookieJar),
                    static fn(string $c2) => $c2 !== '' && strtok($c2, '=') !== $name);
                $this->cookieJar = implode('; ', array_merge($kept, [$pair]));
            }
            return strlen($line);
        };
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $this->apiCalls++;
        if ($body === false) throw new RuntimeException("$path: $err");
        return [$status, (string)$body];
    }
}
