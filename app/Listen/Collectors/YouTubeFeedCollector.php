<?php
declare(strict_types=1);

/**
 * Real YouTube posts, with real links, and no API key at all.
 *
 * WHY THIS EXISTS
 * ---------------
 * Everything on screen has to be clickable through to the live post,
 * or nobody can confirm the post exists. The Data API does that, but
 * it needs a key somebody has to go and create. This does not need
 * anything:
 *
 *     https://www.youtube.com/feeds/videos.xml?channel_id=UC...
 *
 * A published Atom feed, served by YouTube for any public channel, no
 * credential, no quota, no approval. The same kind of thing as the
 * Google News feed the press collector reads. It carries, per video:
 *
 *     yt:videoId, title, published, the watch URL,
 *     media:description, media:thumbnail,
 *     media:statistics views, media:starRating count  (= likes)
 *
 * which is enough to fill the Content performance table with rows that
 * open the actual video on YouTube.
 *
 * WHAT IT DOES NOT GIVE, AND WHY THAT IS FINE
 * -------------------------------------------
 * Only the latest 15 videos per channel, and no comment counts. So it
 * is breadth, not depth: run it to get every tracked channel's recent
 * output with working links today, and add the API key later for
 * history, comments and search. The two write to the same tables and
 * the API version simply fills in more columns.
 *
 * RESOLVING A CHANNEL
 * -------------------
 * The feed is keyed on the UC... channel id, and a brand gives you
 * "youtube.com/@AnwarIspatLtd". `resolve()` fetches that public page
 * once and reads the channelId the page itself publishes in its own
 * metadata -- the same lookup a feed reader does when you paste a site
 * into it. One request per channel, ever, and the id is stored.
 */
final class YouTubeFeedCollector extends Collector
{
    private const FEED = 'https://www.youtube.com/feeds/videos.xml';

    public function platform(): string { return 'YOUTUBE'; }

    /** Always. That is the entire point of this collector. */
    public function ready(): bool { return true; }

    public function blockedReason(): string { return ''; }

    /**
     * Read one channel's feed and write its videos.
     *
     * @param array $channel an sl_channel row with external_id set
     */
    public function collect(array $channel, int $days = 180): array
    {
        $logId = $this->logStart((int)$channel['id']);
        $cid = trim((string)($channel['external_id'] ?? ''));

        if (!preg_match('/^UC[\w-]{20,}$/', $cid)) {
            $msg = 'No YouTube channel id on file. Paste the channel URL on the Channels screen '
                 . 'and it will be resolved automatically.';
            BrandRegistry::noteSync((int)$channel['id'], false, $msg);
            $this->logEnd($logId, false, 0, $msg);
            return ['ok' => false, 'items' => 0, 'error' => $msg];
        }

        try {
            $n = $this->readFeed($cid, (int)$channel['id'],
                    (int)($channel['brand_id'] ?? 0), $days);
            BrandRegistry::noteSync((int)$channel['id'], true);
            $this->logEnd($logId, true, $n);
            return ['ok' => true, 'items' => $n, 'error' => ''];
        } catch (Throwable $e) {
            BrandRegistry::noteSync((int)$channel['id'], false, $e->getMessage());
            $this->logEnd($logId, false, 0, $e->getMessage());
            return ['ok' => false, 'items' => 0, 'error' => $e->getMessage()];
        }
    }

    /** @return int videos written */
    public function readFeed(string $channelId, int $slChannelId, int $brandId, int $days = 180): int
    {
        $r = Http::get(self::FEED . '?channel_id=' . rawurlencode($channelId),
            ['Accept: application/atom+xml, application/xml, text/xml']);
        $this->apiCalls++;

        if ($r['status'] !== 200 || $r['body'] === '') {
            throw new RuntimeException($r['error'] ?: "feed HTTP {$r['status']}"
                . ' — check the channel id, or the channel may have no public videos.');
        }

        // LIBXML_NONET, entities off: this is third-party XML.
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($r['body'], 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) throw new RuntimeException('The feed did not parse as XML.');

        $cutoff = strtotime("-$days days");
        $today  = date('Y-m-d');
        $n = 0;

        foreach ($xml->entry ?? [] as $entry) {
            $yt    = $entry->children('http://www.youtube.com/xml/schemas/2015');
            $media = $entry->children('http://search.yahoo.com/mrss/');

            $vid = trim((string)($yt->videoId ?? ''));
            $at  = strtotime((string)$entry->published);
            if ($vid === '' || !$at || $at < $cutoff) continue;

            $title = trim((string)$entry->title);
            $group = $media->group ?? null;
            $desc  = $group ? trim((string)$group->description) : '';

            // Shorts and long-form share the /watch?v= form, and it
            // redirects correctly for both, so one shape of link works
            // everywhere and keeps the table consistent.
            $url = 'https://www.youtube.com/watch?v=' . $vid;
            // Published by YouTube for every public video; no API call.
            $thumb = 'https://i.ytimg.com/vi/' . $vid . '/hqdefault.jpg';

            $views = null; $likes = null;
            if ($group && isset($group->community)) {
                $stats = $group->community->statistics->attributes();
                if (isset($stats['views'])) $views = (int)$stats['views'];
                $star = $group->community->starRating->attributes();
                // starRating/@count is the like count in this feed.
                if (isset($star['count'])) $likes = (int)$star['count'];
            }

            $contentId = $this->saveContent($slChannelId, 'YOUTUBE', [
                'ext_id'       => $vid,
                'published_at' => date('Y-m-d H:i:s', $at),
                'kind'         => 'video',
                'title'        => $title,
                'body'         => $desc !== '' ? mb_substr($desc, 0, 20000) : null,
                'permalink'    => $url,
                'thumb_url'    => $thumb,
                'lang'         => preg_match('/\p{Bengali}/u', $title . $desc) ? 'bn' : 'en',
            ]);
            if (!$contentId) continue;

            $this->saveMetric($contentId, $today, [
                'views'       => $views,
                'video_views' => $views,
                // A published view count IS reach, and it is real --
                // which is why YouTube is the one platform where a
                // competitor's reach is measured, not modelled.
                'est_reach'   => $views,
                'likes'       => $likes,
                'comments'    => null,     // the feed does not carry it
                'engagement'  => $likes,
            ], 'API');

            // The video is also a mention of the brand, with a
            // permalink -- so it counts as evidence and can be opened.
            if ($brandId > 0) {
                $this->saveAsMention($brandId, $slChannelId, $vid, $title, $desc, $url,
                    date('Y-m-d H:i:s', $at), $views, $likes,
                    trim((string)($entry->author->name ?? '')), $channelId);
            }
            $n++;
        }
        return $n;
    }

    /** Record the video as a verified mention of the brand. */
    private function saveAsMention(int $brandId, int $slChannelId, string $vid, string $title,
                                   string $desc, string $url, string $when,
                                   ?int $views, ?int $likes, string $author, string $channelId): void
    {
        $body = trim($title . "\n" . $desc);
        $sbu = Db::one("SELECT COALESCE(b.sbu_id, MIN(mk.sbu_id)) FROM sl_brand b
                          LEFT JOIN sl_brand_market bm ON bm.brand_id = b.id
                          LEFT JOIN sl_market mk ON mk.id = bm.market_id
                         WHERE b.id = ? GROUP BY b.id, b.sbu_id", [$brandId]);

        Db::run(
            "INSERT INTO sl_mention
               (brand_id, sbu_id, platform, ext_id, found_at, said_at, author, author_handle,
                body, url, parent_url, parent_title, sentiment, tag, topic_code, intent_code,
                lang, likes, engagement, est_reach, is_seeded, is_demo, risk, evidence,
                source_kind, collected_run)
             VALUES (?,?, 'YOUTUBE', ?, NOW(), ?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,0,'LOW','VERIFIED','YT_FEED',?)
             ON DUPLICATE KEY UPDATE
               body = VALUES(body), url = VALUES(url), likes = VALUES(likes),
               engagement = VALUES(engagement), est_reach = VALUES(est_reach),
               evidence = 'VERIFIED'",
            [
                $brandId, $sbu === false ? null : $sbu,
                'ytf_' . $vid, $when,
                mb_substr($author, 0, 190),
                mb_substr($channelId, 0, 160),
                mb_substr($body, 0, 4000),
                $url,
                'https://www.youtube.com/channel/' . $channelId,
                mb_substr($author, 0, 400),
                YouTubeListenCollector::sentimentOf($body),
                YouTubeListenCollector::intentOf($body),
                YouTubeListenCollector::topicOf($body),
                YouTubeListenCollector::intentOf($body),
                preg_match('/\p{Bengali}/u', $body) ? 'bn' : 'en',
                $likes, $likes, $views,
                $this->runId,
            ]);
        // is_seeded = 1: this is the brand's own upload, not somebody
        // in the market talking about it. Brand health separates the
        // two, and counting our own marketing as positive sentiment
        // about ourselves would measure the budget, not the reputation.
    }

    /* ============================================================
       Resolving a channel URL to its id
       ============================================================ */

    /**
     * Turn anything a person might paste into a UC... channel id.
     *
     * Accepts a bare id, /channel/UC..., /@handle, /c/name or /user/name.
     * For the last three it fetches the page once and reads the
     * channelId the page publishes about itself.
     *
     * @return array{ok:bool, channel_id:string, title:string, error:string}
     */
    public function resolve(string $input): array
    {
        $in = trim($input);
        $fail = static fn(string $m): array =>
            ['ok' => false, 'channel_id' => '', 'title' => '', 'error' => $m];

        if ($in === '') return $fail('Nothing to resolve.');

        // Already an id, or a /channel/ URL containing one.
        if (preg_match('/(UC[\w-]{20,})/', $in, $m)) {
            return $this->confirm($m[1]);
        }

        // Build a page URL from a handle or a vanity path.
        $url = '';
        if (preg_match('~youtube\.com/(@[\w.\-]+|c/[\w.\-]+|user/[\w.\-]+)~i', $in, $m)) {
            $url = 'https://www.youtube.com/' . $m[1];
        } elseif (preg_match('/^@[\w.\-]+$/', $in)) {
            $url = 'https://www.youtube.com/' . $in;
        } elseif (preg_match('/^[\w.\-]+$/', $in)) {
            $url = 'https://www.youtube.com/@' . $in;
        } else {
            return $fail('That does not look like a YouTube channel id, handle or URL.');
        }

        $r = Http::get($url, ['Accept: text/html']);
        $this->apiCalls++;
        if ($r['status'] !== 200 || $r['body'] === '') {
            return $fail("Could not open $url (HTTP {$r['status']}). Check the handle.");
        }

        // The page states its own channel id in its metadata. Several
        // spellings, because YouTube's markup varies by surface.
        foreach (['/"channelId":"(UC[\w-]{20,})"/',
                  '~<meta itemprop="(?:channelId|identifier)" content="(UC[\w-]{20,})"~',
                  '~/channel/(UC[\w-]{20,})~'] as $pat) {
            if (preg_match($pat, $r['body'], $m)) {
                $out = $this->confirm($m[1]);
                if ($out['ok']) $out['stats'] = self::pageStats($r['body']);
                return $out;
            }
        }
        return $fail('Opened the page but found no channel id in it. Use the /channel/UC... URL.');
    }

    /**
     * Find channels by name, without an API key.
     *
     * The search results page carries the same ytInitialData JSON the
     * channel page does, and resolve() already reads channel ids out of
     * that markup -- this is the identical trick pointed at search. The
     * `sp` parameter is YouTube's own "channels only" filter, so video
     * and playlist noise never reaches the parser.
     *
     * This is what replaces the Data API's search.list for discovery.
     * That call costs 100 quota units of a 10,000/day allowance; this
     * page costs nothing, which is why all 34 blind channels can be
     * attempted in one run instead of being rationed.
     *
     * Candidates are CANDIDATES. Nothing returned here may be linked
     * until nameMatches() accepts the title and confirm() has fetched
     * the channel's own feed -- the same two gates a hand-typed handle
     * passes through. A search result that skipped them would relink
     * the @BSRM/"Brahian Roman" accident at scale.
     *
     * @return array<array{channel_id:string, title:string}>
     */
    public function searchChannels(string $query, int $limit = 8): array
    {
        $q = trim($query);
        if ($q === '') return [];

        $r = Http::get('https://www.youtube.com/results?search_query=' . rawurlencode($q)
            . '&sp=EgIQAg%253D%253D', ['Accept: text/html', 'Accept-Language: en']);
        $this->apiCalls++;
        if ($r['status'] !== 200 || $r['body'] === '') return [];

        // One chunk per channelRenderer block, in the order YouTube
        // ranked them. Chunking first keeps a block's title and
        // description from pairing with a neighbour's channel id.
        $chunks = explode('"channelRenderer":', $r['body']);
        array_shift($chunks);

        $out = [];
        $seen = [];
        $str = static fn(string $js): string => (string)(json_decode('"' . $js . '"') ?? $js);
        foreach ($chunks as $chunk) {
            $chunk = substr($chunk, 0, 6000);
            if (!preg_match('/^\{"channelId":"(UC[\w-]{20,})"/', $chunk, $id)) continue;
            if (isset($seen[$id[1]])) continue;
            $seen[$id[1]] = true;

            $title = preg_match('/"title":\{"simpleText":"((?:[^"\\\\]|\\\\.)*)"/', $chunk, $t)
                ? $str($t[1]) : '';

            // The snippet is the channel's own description, and it is
            // the only context the results page offers. --find uses it
            // to tell Shah Cement from a namesake vlogger, so it is
            // kept even though resolve() never needed it.
            $desc = '';
            if (preg_match('/"descriptionSnippet":\{"runs":\[(.*?)\]\}/s', $chunk, $d)) {
                preg_match_all('/"text":"((?:[^"\\\\]|\\\\.)*)"/', $d[1], $runs);
                $desc = implode('', array_map($str, $runs[1]));
            }

            $out[] = ['channel_id' => $id[1], 'title' => $title, 'desc' => $desc];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /**
     * Does the channel YouTube returned plausibly belong to this brand?
     *
     * Resolving "@BSRM" returns a channel called **Brahian Roman** —
     * a real channel, correctly resolved, and nothing whatsoever to do
     * with the steel company. Linked silently, the portal would have
     * reported a stranger's view counts as BSRM's competitive activity
     * and been confidently, invisibly wrong.
     *
     * So a resolved channel is checked against the brand name before
     * it can be attached: one has to contain the other, or they have
     * to share a distinctive word, or be close enough on a similarity
     * measure. A person can still force it — they may know the channel
     * is "Abul Khair Group" for the brand "Shah Cement" — but they
     * have to say so rather than have it happen by default.
     *
     * @return array{ok:bool, reason:string}
     */
    public static function nameMatches(string $brand, string $channelTitle): array
    {
        $norm = static fn(string $s): string =>
            trim(preg_replace('/\s+/u', ' ',
                mb_strtolower(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? '')) ?? '');

        $b = $norm($brand);
        $c = $norm($channelTitle);
        if ($b === '' || $c === '') return ['ok' => false, 'reason' => 'No name to compare.'];

        // Corporate filler, plus the brand names that are ordinary
        // English words. Declared before the containment test because
        // a one-word generic brand must not pass on containment alone:
        // "Smart" is inside "Smart Living Channel", and that channel
        // has nothing to do with the pipe brand.
        static $weak = ['group', 'ltd', 'limited', 'plc', 'bd', 'bangladesh', 'industries',
                        'company', 'co', 'cement', 'steel', 'official', 'the', 'and',
                        'crown', 'smart', 'fresh', 'tiger', 'premier', 'diamond', 'aman',
                        'scan', 'lira', 'import', 'woodland'];

        $bTokens = array_values(array_filter(explode(' ', $b)));
        $brandIsOneGenericWord = count($bTokens) === 1 && in_array($bTokens[0], $weak, true);

        if ($brandIsOneGenericWord) {
            // Only an exact title match will do. Anything looser and a
            // stranger's channel gets reported as a competitor's.
            return $b === $c
                ? ['ok' => true, 'reason' => '']
                : ['ok' => false, 'reason' => sprintf(
                    '"%s" is an ordinary word, and YouTube resolved it to a channel called "%s". '
                  . 'That is too weak to link automatically. Open the channel, confirm it is the '
                  . 'right company, and tick "I have opened it and it is this brand".',
                    $brand, $channelTitle)];
        }

        if (str_contains($c, $b) || str_contains($b, $c)) return ['ok' => true, 'reason' => ''];

        // Share a word that actually distinguishes a company. "group",
        // "ltd" and "cement" are in half the names in this market and
        // prove nothing on their own.
        $bw = array_diff(explode(' ', $b), $weak);
        $cw = array_diff(explode(' ', $c), $weak);
        foreach ($bw as $w) {
            if (mb_strlen($w) >= 3 && in_array($w, $cw, true)) return ['ok' => true, 'reason' => ''];
        }

        similar_text($b, $c, $pct);
        if ($pct >= 70) return ['ok' => true, 'reason' => ''];

        return ['ok' => false, 'reason' => sprintf(
            'YouTube resolved that to a channel called "%s", which does not look like "%s". '
          . 'Check the handle. If it really is the right channel, tick "I have opened it and '
          . 'it is this brand" to link it anyway.', $channelTitle, $brand)];
    }

    /** Prove the id by fetching its feed and reading the channel name.
     * Public because --find runs search candidates through the same
     * proof a hand-typed handle gets; a second spelling of this check
     * would drift from the first. */
    public function confirm(string $channelId): array
    {
        $r = Http::get(self::FEED . '?channel_id=' . rawurlencode($channelId));
        $this->apiCalls++;
        if ($r['status'] !== 200) {
            return ['ok' => false, 'channel_id' => $channelId, 'title' => '',
                    'error' => "YouTube has no public feed for $channelId (HTTP {$r['status']})."];
        }
        $title = preg_match('~<name>([^<]*)</name>~', $r['body'], $m) ? trim($m[1]) : '';
        $count = substr_count($r['body'], '<entry>');
        return ['ok' => true, 'channel_id' => $channelId, 'title' => $title,
                'error' => $count === 0 ? 'Resolved, but the channel has no public videos.' : ''];
    }

    /**
     * The real numbers a public channel page publishes about itself:
     * subscribers, lifetime views and video count. The channel page
     * carries them in its own JSON -- reading it is the same lookup a
     * browser does, and it is what fills the Competitors screen with
     * real, dated figures rather than estimates.
     *
     * @return array{subs:?int, views:?int, videos:?int}
     */
    public static function pageStats(string $html): array
    {
        $pick = static function (string $key, string $unit) use ($html): ?int {
            $pat = '/"' . preg_quote($key, '/') . '":\{"simpleText":"([\d.,]+[KM]?)\s*'
                 . preg_quote($unit, '/') . '"/';
            if (!preg_match($pat, $html, $m)) {
                $pat2 = '/"' . preg_quote($key, '/') . '":"([\d.,]+[KM]?)\s*'
                      . preg_quote($unit, '/') . '"/';
                if (!preg_match($pat2, $html, $m)) return null;
            }
            $s = str_replace(',', '', $m[1]);
            if (preg_match('/^([\d.]+)([KM])$/', $s, $mm)) {
                $n = (float)$mm[1];
                $s = (string)round($mm[2] === 'K' ? $n * 1000 : $n * 1000000);
            }
            return ctype_digit($s) ? (int)$s : null;
        };
        return [
            'subs'   => $pick('subscriberCountText', 'subscribers'),
            'views'  => $pick('viewCountText', 'views'),
            'videos' => $pick('videoCountText', 'videos'),
        ];
    }

    /** Read a channel page's published numbers by channel id. */
    public function pageStatsById(string $channelId): array
    {
        $r = Http::get('https://www.youtube.com/channel/' . rawurlencode($channelId),
            ['Accept: text/html']);
        $this->apiCalls++;
        return ($r['status'] === 200 && $r['body'] !== '')
            ? self::pageStats((string)$r['body'])
            : ['subs' => null, 'views' => null, 'videos' => null];
    }

    /**
     * Write today's snapshot row for a channel. These are real public
     * figures, so source is IMPORT (a public page read, not an API).
     */
    public function recordSnapshot(int $slChannelId, array $stats): void
    {
        $subs   = $stats['subs']   ?? null;
        $views  = $stats['views']  ?? null;
        $videos = $stats['videos'] ?? null;
        if ($subs === null && $views === null && $videos === null) return;
        Db::run(
            "INSERT INTO sl_channel_snapshot
               (channel_id, snap_date, followers, content_count, lifetime_views, source)
             VALUES (?, CURDATE(), ?, ?, ?, 'IMPORT')
             ON DUPLICATE KEY UPDATE
               followers = VALUES(followers),
               content_count = VALUES(content_count),
               lifetime_views = VALUES(lifetime_views),
               source = 'IMPORT', fetched_at = NOW()",
            [$slChannelId, $subs, $videos, $views]);
    }

    /**
     * How long to wait between channels, in microseconds.
     *
     * The feed costs no quota, which is not the same as being free to
     * hammer. There is no published rate limit to respect, so the only
     * signal is the punishment: 24 channels read back-to-back earns a
     * blanket 503 on the endpoint for that IP, lasting hours, and it
     * does not discriminate by user agent or Accept header -- every
     * subsequent read fails until the cooldown lapses.
     *
     * That is how 16 of 24 linked channels came to have never been read
     * successfully: the first few got through, the sweep tripped the
     * limit, and Http::get's 1s/2s backoff is far too short to climb out
     * of it -- it just spends the remaining tries inside the penalty.
     *
     * A second and a half per channel makes a full sweep take about 40
     * seconds. Nothing calls this on page load, so that cost is paid by
     * a cron job nobody is waiting for.
     */
    private const PACE_US = 1_500_000;

    /** Ceiling on the backoff, so a sweep cannot crawl indefinitely. */
    private const PACE_MAX_US = 16_000_000;

    /** How many times to come back for the channels still being refused. */
    private const MAX_PASSES = 3;

    /**
     * Read every resolved YouTube channel.
     *
     * @return array{channels:int, videos:int, errors:string[]}
     */
    public function sweep(?int $sbuId = null, int $days = 180): array
    {
        $out = ['channels' => 0, 'videos' => 0, 'errors' => []];
        $sql = "SELECT c.id, c.external_id, c.brand_id, b.name AS brand_name
                  FROM sl_channel c JOIN sl_brand b ON b.id = c.brand_id
                 WHERE c.platform='YOUTUBE' AND c.status='ACTIVE'
                   AND c.external_id REGEXP '^UC'";
        $args = [];
        if ($sbuId !== null) {
            $sql .= " AND (b.sbu_id = ? OR EXISTS (
                        SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                         WHERE bm.brand_id = b.id AND mk.sbu_id = ?))";
            $args[] = $sbuId; $args[] = $sbuId;
        }
        $sql .= " ORDER BY FIELD(b.kind,'OWN','COMPETITOR'), b.name";

        $rows = Db::rows($sql, $args);

        // EVERY CHANNEL GETS TRIED. BEING THROTTLED IS NOT A REASON TO STOP.
        //
        // An earlier version gave up after three consecutive 503s, on the
        // grounds that carrying on only lengthens the cooldown. That
        // protects the endpoint and abandons the job: twenty channels
        // went unread because the first three were unlucky, and whether
        // a brand got collected came down to where it fell in the
        // alphabet.
        //
        // So back off instead of bailing. A 503 doubles the wait, up to
        // a ceiling; a success resets it. The sweep slows down under
        // pressure and speeds up when the pressure lifts, which is what
        // the 503 is actually asking for -- it means "not so fast", not
        // "go away".
        //
        // Then the ones still refused get another pass, because the
        // block is temporary and by the end of a slow sweep it has often
        // already lifted. Passes continue while each one is still
        // rescuing channels, so the work stops when it is done rather
        // than when something went wrong.
        $pending = $rows;
        $pass = 0;
        $pace = self::PACE_US;

        while ($pending && $pass < self::MAX_PASSES) {
            $pass++;
            $stillFailing = [];

            foreach ($pending as $i => $ch) {
                if ($i > 0 || $pass > 1) usleep($pace);

                $r = $this->collect($ch, $days);
                if ($pass === 1) $out['channels']++;
                $out['videos'] += (int)$r['items'];

                if ($r['ok']) {
                    $pace = self::PACE_US;            // pressure lifted
                    continue;
                }

                if (self::isThrottle((string)$r['error'])) {
                    $pace = (int)min($pace * 2, self::PACE_MAX_US);
                    $stillFailing[] = $ch;            // worth another pass
                } else {
                    // A dead channel id or unparseable feed will not fix
                    // itself by waiting, so it is reported once and not
                    // retried -- retrying it is the one thing that would
                    // waste the sweep's time without helping anybody.
                    $out['errors'][] = $ch['brand_name'] . ': ' . $r['error'];
                }
            }

            // No channel recovered this pass: the block is still on, and
            // another identical pass would only confirm it.
            if (count($stillFailing) === count($pending)) {
                $pending = $stillFailing;
                break;
            }
            $pending = $stillFailing;
        }

        foreach ($pending as $ch) {
            $out['errors'][] = $ch['brand_name'] . ': still rate-limited after ' . $pass
                . ' pass(es). YouTube throttles the feed endpoint per IP and it clears on its own, '
                . 'usually within a few hours. Re-run then, or set a YOUTUBE_API_KEY to read through '
                . 'the Data API, which is quota-metered rather than throttled.';
        }
        $out['throttled'] = $pending !== [];
        return $out;
    }

    /** Is this a "slow down" rather than a "this channel is wrong"? */
    private static function isThrottle(string $error): bool
    {
        foreach (['503', '429', '500', '502', '504', 'timed out', 'timeout'] as $needle) {
            if (stripos($error, $needle) !== false) return true;
        }
        return false;
    }
}
