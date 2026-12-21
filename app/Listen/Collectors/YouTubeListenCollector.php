<?php
declare(strict_types=1);

/**
 * Listening across the whole of YouTube, not just our own channels.
 *
 * This is the collector that makes the portal's claims provable.
 *
 * Two sweeps, both against the official Data API v3, both returning a
 * permalink to a real public item that anybody can open:
 *
 *   searchTerm()   youtube.com/youtube/v3/search?q=<brand>&type=video
 *                  -> every public video mentioning the brand, by
 *                     anyone, anywhere. 100 quota units a term.
 *
 *   comments()     /commentThreads?videoId=<id>
 *                  -> the public comments underneath a video, ours or
 *                     a competitor's, with a permalink per comment.
 *                     1 quota unit a page.
 *
 * WHY THIS IS NOT SCRAPING
 * ------------------------
 * Neither call reads a web page or pretends to be a browser. Both are
 * documented endpoints, authenticated with an ordinary API key, within
 * a published quota. Nothing here breaches anyone's terms of service,
 * and nothing here can be blocked for looking like a bot -- because it
 * is not pretending to be anything.
 *
 * WHY IT IS STRONGER THAN WHAT CAME BEFORE
 * ----------------------------------------
 * The channel collector only ever saw accounts we had already listed.
 * This sees the market talking: a contractor reviewing rod brands, a
 * build vlog naming a cement, a competitor's own launch video and the
 * four hundred comments under it. Every row carries `url` and is
 * written with evidence = VERIFIED, so a disputed number resolves to a
 * list of links rather than to an argument.
 *
 * QUOTA, HONESTLY
 * ---------------
 * Search is the expensive call: 100 units against a 10,000/day budget,
 * so about 90 searches a day with room to spare for everything else.
 * That is why keywords carry a priority and `sweep()` works down them
 * in order, stamping last_swept_at, rather than searching all 52
 * brands every run. Comments are 1 unit a page and effectively free.
 */
final class YouTubeListenCollector extends Collector
{
    private const BASE = 'https://www.googleapis.com/youtube/v3';
    private const COST_SEARCH = 100;
    private const COST_COMMENTS = 1;
    private const COST_VIDEOS = 1;

    private ?string $key = null;
    private int $budget;

    public function __construct(?string $runId = null)
    {
        parent::__construct($runId);
        $this->budget = Env::int('YOUTUBE_QUOTA_BUDGET', 8000);
    }

    public function platform(): string { return 'YOUTUBE'; }

    public function ready(): bool
    {
        // An API key or an OAuth refresh token: same endpoints, same
        // quota, either credential will do.
        return $this->key() !== null || GoogleToken::available();
    }

    public function blockedReason(): string
    {
        if ($this->ready()) return '';
        return 'No YouTube API key. This is the single thing that turns the portal from demo '
             . 'data into evidence: with a free key from console.cloud.google.com it finds every '
             . 'public video and comment mentioning our brands or our competitors, each with a '
             . 'link you can open. Paste it on Setup.';
    }

    private function key(): ?string
    {
        if ($this->key !== null) return $this->key ?: null;
        $k = Env::get('YOUTUBE_API_KEY', '');
        if ($k === '') {
            $sealed = Db::one("SELECT secret_enc FROM sl_credential
                                WHERE platform='YOUTUBE' AND status='ACTIVE' ORDER BY id DESC LIMIT 1");
            if (is_string($sealed)) $k = (string)Crypto::open($sealed);
        }
        $this->key = $k;
        return $k !== '' ? $k : null;
    }

    private function spend(int $units): bool
    {
        if ($this->quotaUsed + $units > $this->budget) return false;
        $this->quotaUsed += $units;
        $this->apiCalls++;
        return true;
    }

    private function call(string $path, array $params): array
    {
        $headers = [];
        if ($this->key() !== null) {
            $params['key'] = $this->key();
        } elseif (($tok = GoogleToken::accessToken()) !== null) {
            $headers[] = 'Authorization: Bearer ' . $tok;
        }
        return Http::get(Http::url(self::BASE . '/' . ltrim($path, '/'), $params), $headers);
    }

    /** Not used directly -- this collector is driven by sweep(). */
    public function collect(array $channel, int $days = 30): array
    {
        return ['ok' => false, 'items' => 0, 'error' => 'Use sweep() or commentsForTrackedVideos().'];
    }

    /* ============================================================
       SWEEP -- find what the market is saying about each brand
       ============================================================ */

    /**
     * Work down the keyword list by priority, searching YouTube for
     * each and writing every hit as a verified mention.
     *
     * @return array{ok:bool, terms:int, mentions:int, quota:int, errors:string[]}
     */
    public function sweep(?int $sbuId = null, int $maxTerms = 12, int $days = 30): array
    {
        $out = ['ok' => true, 'terms' => 0, 'mentions' => 0, 'quota' => 0, 'errors' => []];
        if (!$this->ready()) {
            return ['ok' => false, 'terms' => 0, 'mentions' => 0, 'quota' => 0,
                    'errors' => [$this->blockedReason()]];
        }

        $sql = "SELECT k.id, k.term, k.brand_id, k.sbu_id, b.name AS brand_name, b.kind
                  FROM sl_keyword k
                  JOIN sl_brand b ON b.id = k.brand_id
                 WHERE k.status='ACTIVE' AND b.status='ACTIVE'";
        $args = [];
        if ($sbuId !== null) {
            // A competitor keyword belongs to every unit whose market
            // it competes in, so scope through the market table rather
            // than the denormalised column alone.
            $sql .= " AND (k.sbu_id = ? OR EXISTS (
                        SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                         WHERE bm.brand_id = b.id AND mk.sbu_id = ?))";
            $args[] = $sbuId; $args[] = $sbuId;
        }
        // Never swept first, then oldest swept, then by priority.
        $sql .= " ORDER BY k.last_swept_at IS NOT NULL, k.priority, k.last_swept_at
                  LIMIT " . max(1, $maxTerms);

        foreach (Db::rows($sql, $args) as $kw) {
            if ($this->quotaUsed + self::COST_SEARCH > $this->budget) {
                $out['errors'][] = 'Quota budget reached; remaining terms left for the next run.';
                break;
            }
            $logId = $this->logStart(null);
            try {
                $n = $this->searchTerm((string)$kw['term'], (int)$kw['brand_id'],
                        $kw['sbu_id'] === null ? null : (int)$kw['sbu_id'], $days);
                $out['mentions'] += $n;
                $out['terms']++;
                Db::run("UPDATE sl_keyword SET last_swept_at = NOW() WHERE id = ?", [(int)$kw['id']]);
                $this->logEnd($logId, true, $n);
            } catch (Throwable $e) {
                $out['errors'][] = $kw['term'] . ': ' . $e->getMessage();
                $this->logEnd($logId, false, 0, $e->getMessage());
                if (stripos($e->getMessage(), 'quota') !== false) break;
            }
        }

        $out['quota'] = $this->quotaUsed;
        return $out;
    }

    /**
     * One search term -> mentions.
     *
     * Adds "Bangladesh" to the query for short or ambiguous brand
     * names. "Crown" alone returns the British monarchy; "Crown Cement
     * Bangladesh" returns the cement.
     */
    public function searchTerm(string $term, int $brandId, ?int $sbuId, int $days = 30): int
    {
        if (!$this->spend(self::COST_SEARCH)) {
            throw new RuntimeException('Quota budget for this run is spent.');
        }

        $q = $term;
        if (mb_strlen($term) <= 12 && stripos($term, 'anwar') === false) {
            $q .= ' Bangladesh';
        }

        $r = $this->call('search', [
            'part'             => 'snippet',
            'q'                => $q,
            'type'             => 'video',
            'maxResults'       => 50,
            'order'            => 'date',
            'publishedAfter'   => gmdate('Y-m-d\TH:i:s\Z', strtotime("-$days days")),
            'relevanceLanguage'=> 'bn',
            'regionCode'       => 'BD',
        ]);
        if ($r['status'] !== 200) {
            throw new RuntimeException($r['error'] ?: "search HTTP {$r['status']}");
        }

        $items = (array)($r['json']['items'] ?? []);
        if (!$items) return 0;

        // Statistics do not come back from search, so the ids are
        // re-read in one batch -- 1 unit for up to 50 videos.
        $ids = [];
        foreach ($items as $it) {
            $vid = $it['id']['videoId'] ?? '';
            if ($vid) $ids[] = $vid;
        }
        $statsById = $this->videoStats($ids);

        $n = 0;
        foreach ($items as $it) {
            $vid = (string)($it['id']['videoId'] ?? '');
            if ($vid === '') continue;
            $sn = $it['snippet'] ?? [];
            $at = strtotime((string)($sn['publishedAt'] ?? ''));
            if (!$at) continue;

            $title = (string)($sn['title'] ?? '');
            $desc  = (string)($sn['description'] ?? '');
            $body  = trim($title . "\n" . $desc);

            // The brand name has to actually appear. YouTube's relevance
            // ranking will happily return a video about a different
            // company, and a mention that does not mention us is the
            // fastest way to lose a reader's trust in the whole portal.
            if (!self::mentions($body, $term)) continue;

            // A name match is not an identity for ordinary words. The
            // search for "Woodland" returned shoes, "Shyamoli" a bus
            // line and "Morium" a vlogger -- each contains the term and
            // none sells building materials. A short term that is not an
            // Anwar name must also show the brand's own industry in the
            // title or description, in English or Bangla, before the
            // video becomes a mention. Multi-word brand names carry
            // their own context and pass as before.
            if ($this->needsIndustryContext($term)
                && !$this->hasIndustryContext($body, $brandId)) continue;

            $st = $statsById[$vid] ?? [];
            $likes = self::n($st['likeCount'] ?? null);
            $cmts  = self::n($st['commentCount'] ?? null);
            $views = self::n($st['viewCount'] ?? null);

            $this->saveMention([
                'brand_id'     => $brandId,
                'sbu_id'       => $sbuId,
                'platform'     => 'YOUTUBE',
                'ext_id'       => 'ytv_' . $vid,
                'said_at'      => date('Y-m-d H:i:s', $at),
                'author'       => (string)($sn['channelTitle'] ?? ''),
                'author_handle'=> (string)($sn['channelId'] ?? ''),
                'body'         => mb_substr($body, 0, 4000),
                'url'          => 'https://www.youtube.com/watch?v=' . $vid,
                'parent_url'   => 'https://www.youtube.com/channel/' . (string)($sn['channelId'] ?? ''),
                'parent_title' => (string)($sn['channelTitle'] ?? ''),
                'source_kind'  => 'YT_VIDEO',
                'likes'        => $likes,
                'comments_n'   => $cmts,
                'engagement'   => ($likes === null && $cmts === null) ? null : (int)$likes + (int)$cmts,
                'est_reach'    => $views,
                'lang'         => self::looksBangla($body) ? 'bn' : 'en',
                'topic_code'   => self::topicOf($body),
                'intent_code'  => self::intentOf($body),
                'sentiment'    => self::sentimentOf($body),
            ]);
            $n++;
        }
        return $n;
    }

    /** Statistics for up to 50 video ids in one quota unit. */
    private function videoStats(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 50) as $chunk) {
            if (!$chunk || !$this->spend(self::COST_VIDEOS)) break;
            $r = $this->call('videos', ['part' => 'statistics', 'id' => implode(',', $chunk), 'maxResults' => 50]);
            if ($r['status'] !== 200) continue;
            foreach ((array)($r['json']['items'] ?? []) as $it) {
                $out[(string)($it['id'] ?? '')] = $it['statistics'] ?? [];
            }
        }
        return $out;
    }

    /* ============================================================
       COMMENTS -- what people say under the videos
       ============================================================ */

    /**
     * Pull public comments for videos already on file, ours and
     * competitors'. 1 unit a page, so this is the cheap half of the
     * system and the richest: it is where complaints actually live.
     *
     * @return array{videos:int, comments:int, errors:string[]}
     */
    public function commentsForTrackedVideos(?int $sbuId = null, int $maxVideos = 25, int $days = 45): array
    {
        $out = ['videos' => 0, 'comments' => 0, 'errors' => []];
        if (!$this->ready()) { $out['errors'][] = $this->blockedReason(); return $out; }

        $sql = "SELECT ct.id, ct.ext_id, ct.title, ct.permalink, c.brand_id, b.sbu_id
                  FROM sl_content ct
                  JOIN sl_channel c ON c.id = ct.channel_id
                  JOIN sl_brand   b ON b.id = c.brand_id
                 WHERE ct.platform = 'YOUTUBE'
                   AND ct.published_at >= (CURDATE() - INTERVAL ? DAY)
                   -- A video id has a fixed shape; demo rows (demo_post_*)
                   -- do not have it, and asking YouTube about them spent
                   -- real quota on guaranteed 404s -- 15 of 25 comment
                   -- lookups in one sweep were burned on furniture.
                   AND ct.ext_id REGEXP '^[A-Za-z0-9_-]{11}$'";
        $args = [$days];
        if ($sbuId !== null) {
            $sql .= " AND (b.sbu_id = ? OR EXISTS (
                        SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                         WHERE bm.brand_id = b.id AND mk.sbu_id = ?))";
            $args[] = $sbuId; $args[] = $sbuId;
        }
        $sql .= " ORDER BY ct.published_at DESC LIMIT " . max(1, $maxVideos);

        foreach (Db::rows($sql, $args) as $v) {
            if ($this->quotaUsed + self::COST_COMMENTS > $this->budget) {
                $out['errors'][] = 'Quota budget reached.';
                break;
            }
            try {
                $out['comments'] += $this->comments(
                    (string)$v['ext_id'], (int)$v['brand_id'],
                    $v['sbu_id'] === null ? null : (int)$v['sbu_id'],
                    (string)$v['title'], (string)$v['permalink']);
                $out['videos']++;
            } catch (Throwable $e) {
                // Comments disabled on a video is normal, not a fault.
                if (stripos($e->getMessage(), 'disabled') === false) {
                    $out['errors'][] = $v['ext_id'] . ': ' . $e->getMessage();
                }
                if (stripos($e->getMessage(), 'quota') !== false) break;
            }
        }
        return $out;
    }

    /** Comments under one video. Each gets its own permalink. */
    public function comments(string $videoId, int $brandId, ?int $sbuId,
                             string $parentTitle = '', string $parentUrl = '', int $maxPages = 2): int
    {
        $n = 0;
        $page = '';
        for ($p = 0; $p < $maxPages; $p++) {
            if (!$this->spend(self::COST_COMMENTS)) break;
            $r = $this->call('commentThreads', [
                'part'       => 'snippet',
                'videoId'    => $videoId,
                'maxResults' => 100,
                'order'      => 'time',
                'textFormat' => 'plainText',
                'pageToken'  => $page ?: null,
            ]);
            if ($r['status'] !== 200) {
                throw new RuntimeException($r['error'] ?: "commentThreads HTTP {$r['status']}");
            }

            foreach ((array)($r['json']['items'] ?? []) as $th) {
                $c = $th['snippet']['topLevelComment'] ?? null;
                if (!$c) continue;
                $cs  = $c['snippet'] ?? [];
                $cid = (string)($c['id'] ?? '');
                $at  = strtotime((string)($cs['publishedAt'] ?? ''));
                $text = (string)($cs['textOriginal'] ?? ($cs['textDisplay'] ?? ''));
                if ($cid === '' || !$at || trim($text) === '') continue;

                $likes = self::n($cs['likeCount'] ?? null);
                $replies = self::n($th['snippet']['totalReplyCount'] ?? null);

                $this->saveMention([
                    'brand_id'     => $brandId,
                    'sbu_id'       => $sbuId,
                    'platform'     => 'YOUTUBE',
                    'ext_id'       => 'ytc_' . $cid,
                    'said_at'      => date('Y-m-d H:i:s', $at),
                    'author'       => (string)($cs['authorDisplayName'] ?? ''),
                    'author_handle'=> (string)($cs['authorChannelId']['value'] ?? ''),
                    'body'         => mb_substr($text, 0, 4000),
                    // The documented deep link to a single comment.
                    'url'          => 'https://www.youtube.com/watch?v=' . $videoId . '&lc=' . $cid,
                    'parent_url'   => $parentUrl ?: ('https://www.youtube.com/watch?v=' . $videoId),
                    'parent_title' => $parentTitle,
                    'source_kind'  => 'YT_COMMENT',
                    'likes'        => $likes,
                    'comments_n'   => $replies,
                    'engagement'   => (int)$likes + (int)$replies,
                    'lang'         => self::looksBangla($text) ? 'bn' : 'en',
                    'topic_code'   => self::topicOf($text),
                    'intent_code'  => self::intentOf($text),
                    'sentiment'    => self::sentimentOf($text),
                ]);
                $n++;
            }

            $page = (string)($r['json']['nextPageToken'] ?? '');
            if ($page === '') break;
        }
        return $n;
    }

    /* ============================================================
       Writing, and the Bangla classifier
       ============================================================ */

    /**
     * Write a mention. evidence is VERIFIED because every path into
     * here carries a real permalink -- and the column is set from the
     * URL rather than asserted, so a bug that loses the link
     * downgrades the row instead of lying about it.
     */
    /** One ordinary word proves nothing; "Anwar Ispat" proves itself. */
    private function needsIndustryContext(string $term): bool
    {
        if (stripos($term, 'anwar') !== false) return false;
        return count(preg_split('/\s+/u', trim($term)) ?: []) < 2;
    }

    /** @var array<int, string[]> industry words per brand, per run */
    private array $ctxWords = [];

    private function hasIndustryContext(string $body, int $brandId): bool
    {
        if (!isset($this->ctxWords[$brandId])) {
            $markets = mb_strtolower((string)Db::one(
                "SELECT GROUP_CONCAT(m.name SEPARATOR '|') FROM sl_brand_market bm
                   JOIN sl_market m ON m.id = bm.market_id WHERE bm.brand_id = ?",
                [$brandId], ''));
            // English and Bangla both: the search runs with
            // relevanceLanguage=bn and most titles are Bangla.
            $map = [
                'cement'  => ['cement', 'concrete', 'সিমেন্ট', 'কংক্রিট'],
                'sheet'   => ['sheet', 'roof', 'galvani', 'শিট', 'টিন', 'ঢেউটিন', 'ছাউনি'],
                'roof'    => ['sheet', 'roof', 'galvani', 'শিট', 'টিন', 'ঢেউটিন', 'ছাউনি'],
                'pipe'    => ['pipe', 'upvc', 'pvc', 'পাইপ'],
                'fitting' => ['pipe', 'upvc', 'pvc', 'পাইপ', 'ফিটিংস'],
                'rebar'   => ['steel', 'rod', 'rebar', 'tmt', 'ispat', 'রড', 'ইস্পাত', 'স্টিল'],
                'rod'     => ['steel', 'rod', 'rebar', 'tmt', 'ispat', 'রড', 'ইস্পাত', 'স্টিল'],
                'steel'   => ['steel', 'rod', 'rebar', 'tmt', 'ispat', 'রড', 'ইস্পাত', 'স্টিল'],
                'pump'    => ['pump', 'পাম্প'],
                'tank'    => ['tank', 'water', 'ট্যাংক', 'পানি'],
                'polymer' => ['polymer', 'plastic', 'pvc', 'pipe', 'প্লাস্টিক', 'পাইপ'],
                'plastic' => ['polymer', 'plastic', 'pvc', 'প্লাস্টিক'],
                'door'    => ['door', 'upvc', 'দরজা'],
                'sanitary'=> ['sanitary', 'bathroom', 'স্যানিটারি', 'বাথরুম'],
            ];
            $words = [];
            foreach ($map as $needle => $list) {
                if (str_contains($markets, $needle)) $words = array_merge($words, $list);
            }
            if ($words === []) {
                $words = ['cement', 'steel', 'rod', 'pipe', 'sheet', 'construction',
                          'সিমেন্ট', 'রড', 'পাইপ', 'শিট', 'ইস্পাত', 'নির্মাণ'];
            }
            $this->ctxWords[$brandId] = array_values(array_unique($words));
        }
        $lb = mb_strtolower($body);
        foreach ($this->ctxWords[$brandId] as $w) {
            if (str_contains($lb, $w)) return true;
        }
        return false;
    }

    protected function saveMention(array $m): void
    {
        $url = trim((string)($m['url'] ?? ''));
        Db::run(
            "INSERT INTO sl_mention
               (brand_id, sbu_id, platform, ext_id, found_at, said_at, author, author_handle,
                author_followers, body, url, parent_url, parent_title, sentiment, tag,
                topic_code, intent_code, lang, hashtags, likes, comments_n, shares_n,
                engagement, est_reach, is_seeded, is_demo, risk, evidence, source_kind, collected_run)
             VALUES (?,?,?,?,NOW(),?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,0,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               body       = VALUES(body),
               likes      = VALUES(likes),
               comments_n = VALUES(comments_n),
               engagement = VALUES(engagement),
               est_reach  = COALESCE(VALUES(est_reach), est_reach),
               sentiment  = VALUES(sentiment),
               topic_code = VALUES(topic_code),
               intent_code= VALUES(intent_code),
               url        = VALUES(url),
               evidence   = VALUES(evidence)",
            [
                $m['brand_id'], $m['sbu_id'] ?? null, $m['platform'], $m['ext_id'],
                $m['said_at'], mb_substr((string)($m['author'] ?? ''), 0, 190),
                mb_substr((string)($m['author_handle'] ?? ''), 0, 160),
                $m['author_followers'] ?? null, $m['body'],
                mb_substr($url, 0, 600),
                mb_substr((string)($m['parent_url'] ?? ''), 0, 600),
                mb_substr((string)($m['parent_title'] ?? ''), 0, 400),
                $m['sentiment'] ?? 'UNKNOWN', $m['intent_code'] ?? '',
                $m['topic_code'] ?? '', $m['intent_code'] ?? '',
                $m['lang'] ?? '', '',
                $m['likes'] ?? null, $m['comments_n'] ?? null, $m['shares_n'] ?? null,
                $m['engagement'] ?? null, $m['est_reach'] ?? null,
                ($m['sentiment'] ?? '') === 'NEG' && (int)($m['engagement'] ?? 0) > 50 ? 'HIGH'
                    : (($m['sentiment'] ?? '') === 'NEG' ? 'MEDIUM' : 'LOW'),
                $url !== '' ? 'VERIFIED' : 'NO_LINK',
                $m['source_kind'] ?? '',
                $this->runId,
            ]);
    }

    /** Does the text really name the brand? Accent and case insensitive. */
    private static function mentions(string $body, string $term): bool
    {
        $b = mb_strtolower($body);
        $t = mb_strtolower(trim($term));
        if ($t === '') return false;
        if (mb_strpos($b, $t) !== false) return true;
        // "A1 Polymer" should also match "A1polymer" and "A-1 Polymer".
        $squash = static fn(string $s): string => preg_replace('/[^\p{L}\p{N}]+/u', '', $s) ?? '';
        return $squash($t) !== '' && mb_strpos($squash($b), $squash($t)) !== false;
    }

    private static function looksBangla(string $s): bool
    {
        return (bool)preg_match('/\p{Bengali}/u', $s);
    }

    /**
     * Topic, intent and sentiment from the text.
     *
     * The keyword sets are lifted from the marketing app's
     * DigitalMonitor::rules(), which has been classifying real Bangla
     * comments on the five Anwar Pages for months -- so this is tuned
     * vocabulary rather than a guess, and the two apps agree on what a
     * complaint is. Extended here with the construction-trade words
     * that matter for rod, cement and sheet.
     */
    public static function topicOf(string $text): string
    {
        $t = mb_strtolower($text);
        $has = static fn(string $re): bool => (bool)preg_match('~' . $re . '~u', $t);
        return match (true) {
            $has('দাম|প্রাইস|রেট|কত টাকা|কতো টাকা|price|rate|cost|tk\b|৳') => 'PRICE',
            $has('খারাপ|বাজে|ফাট|ভাঙ|নষ্ট|জমাট|মরিচা|লিক|quality|crack|rust|damaged|defect|broken|poor') => 'QUALITY',
            $has('স্টক|পাওয়া যা|শেষ|নাই|available|stock|out of stock|supply') => 'AVAILABILITY',
            $has('ডিলার|ডিস্ট্রিবিউট|পরিবেশক|dealer|distributor|agent|showroom') => 'DEALER',
            $has('ডেলিভারি|পরিবহন|গাড়ি|delivery|transport|shipment|truck') => 'DELIVERY',
            $has('গ্রেড|স্ট্রেংথ|শক্তি|মজবুত|grade|strength|psi|mpa|b500|b600|b420|tensile') => 'STRENGTH',
            $has('ঢালাই|কিউরিং|মিক্স|ছাদ|কলাম|casting|curing|mix|slab|column|foundation') => 'CONSTRUCTION',
            $has('ওয়ারেন্টি|গ্যারান্টি|সার্ভিস|warranty|guarantee|service|claim') => 'WARRANTY',
            $has('অফার|ছাড়|ডিসকাউন্ট|offer|discount|promotion|free') => 'OFFER',
            $has('ত্রাণ|বন্যা|সহায়তা|csr|relief|flood|donation|community') => 'CSR',
            $has('চাকরি|নিয়োগ|সিভি|job|vacancy|career|recruit|cv') => 'JOBS',
            default => 'BRAND',
        };
    }

    public static function intentOf(string $text): string
    {
        $t = mb_strtolower($text);
        $has = static fn(string $re): bool => (bool)preg_match('~' . $re . '~u', $t);
        return match (true) {
            $has('https?://') && $has('earn|income|crypto|bitcoin|loan|bet|casino|ইনকাম|আয় করুন') => 'SPAM',
            $has('খারাপ|বাজে|অভিযোগ|প্রতারণা|ভুয়া|ঠকা|ফেরত|complain|fraud|fake|cheat|refund|worst|scam') => 'COMPLAINT',
            $has('কিনতে|অর্ডার|নিতে চাই|কোথায় পা|ডিলার|buy|order|purchase|want to|where can i get|inbox|দাম কত') => 'LEAD',
            $has('নাকি|তুলনা|কোনটা ভালো|বনাম|\bvs\b|versus|compare|better than|which one') => 'COMPARISON',
            $has('\?|？|কি |কী |কেন|কিভাবে|কীভাবে|কবে|কোন|how|what|when|where|which|why') => 'INQUIRY',
            $has('ধন্যবাদ|ভালো|চমৎকার|অসাধারণ|দারুণ|সেরা|thanks|good|great|best|excellent|love|nice|👍|❤|🔥') => 'PRAISE',
            default => 'INFO',
        };
    }

    public static function sentimentOf(string $text): string
    {
        return match (self::intentOf($text)) {
            'COMPLAINT' => 'NEG',
            'PRAISE'    => 'POS',
            'SPAM'      => 'NEU',
            default     => 'NEU',
        };
    }
}
