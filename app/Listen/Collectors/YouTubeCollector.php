<?php
declare(strict_types=1);

/**
 * YouTube -- the one platform that answers honestly about competitors.
 *
 * The Data API v3 returns, for ANY public channel, with nothing but an
 * API key and no permission from its owner:
 *
 *   channels.list    subscriberCount, viewCount (lifetime), videoCount
 *   videos.list      viewCount, likeCount, commentCount per video
 *   search.list      finds a channel by name
 *
 * No token, no app review, no business verification. Free. This is why
 * the portal treats YouTube as the anchor: it is the only platform
 * where "their reach vs our reach" is a measured comparison rather than
 * a modelled one, because a view count IS reach.
 *
 * QUOTA IS THE REAL CONSTRAINT
 * ----------------------------
 * Billing is in units a day, not calls, and the costs are wildly
 * uneven:
 *
 *   channels.list   1 unit   (up to 50 channels in ONE call)
 *   playlistItems   1 unit   (up to 50 videos)
 *   videos.list     1 unit   (up to 50 video ids in ONE call)
 *   search.list   100 units  <-- a hundred times dearer
 *
 * Default allowance is 10,000 units a day. Spent, every call 403s with
 * `quotaExceeded` and the portal would look broken rather than
 * throttled. So:
 *
 *   - search is used ONLY by bin/resolve-channels.php, never by a sync
 *   - channel reads are batched 50 at a time
 *   - videos are read through the uploads playlist, not search
 *   - this class counts units and stops itself before the API does
 *
 * At 1 unit per 50 channels and ~3 units per channel's recent videos,
 * all 52 brands cost well under 200 units a day. The budget is not
 * tight unless somebody runs the resolver in a loop.
 */
final class YouTubeCollector extends Collector
{
    private const BASE = 'https://www.googleapis.com/youtube/v3';

    private const COST_CHANNELS = 1;
    private const COST_PLAYLIST = 1;
    private const COST_VIDEOS   = 1;
    private const COST_SEARCH   = 100;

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
        return 'No YouTube API key. Get one free at console.cloud.google.com -- create a project, '
             . 'enable "YouTube Data API v3", make an API key, then paste it on the Setup screen '
             . '(or put it in YOUTUBE_API_KEY in .env). No Google account of ours needs to own '
             . 'anything: the key reads public channels, including every competitor.';
    }

    private function key(): ?string
    {
        if ($this->key !== null) return $this->key;
        $k = Env::get('YOUTUBE_API_KEY', '');
        if ($k === '') {
            $sealed = Db::one("SELECT secret_enc FROM sl_credential
                                WHERE platform = 'YOUTUBE' AND status = 'ACTIVE'
                                ORDER BY id DESC LIMIT 1");
            if (is_string($sealed)) $k = (string)Crypto::open($sealed);
        }
        return $this->key = ($k !== '' ? $k : null);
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

    /* ============================================================
       Resolving: find a channel by brand name
       ============================================================ */

    /**
     * Search for a brand's channel. 100 quota units a go, so this is
     * called by the resolver script and never by a sync.
     *
     * Returns candidates, ranked, WITHOUT choosing. "Crown Cement" and
     * "Crown Cement Bangladesh" and a fan channel called "Crown Cement
     * Official" are three different answers and a machine should not
     * pick between them silently -- `verified` stays 0 until a person
     * confirms on the Channels screen.
     *
     * @return array{ok:bool, candidates:array, error:string}
     */
    public function findChannel(string $brandName, string $extraTerms = 'Bangladesh'): array
    {
        if (!$this->ready()) return ['ok' => false, 'candidates' => [], 'error' => $this->blockedReason()];
        if (!$this->spend(self::COST_SEARCH)) {
            return ['ok' => false, 'candidates' => [],
                    'error' => 'Quota budget for this run is spent. Raise YOUTUBE_QUOTA_BUDGET or try tomorrow.'];
        }

        $q = trim($brandName . ' ' . $extraTerms);
        $r = $this->call('search', [
            'part' => 'snippet', 'type' => 'channel', 'q' => $q,
            'maxResults' => 10, 'regionCode' => 'BD', 'relevanceLanguage' => 'bn',
        ]);
        if ($r['status'] !== 200) {
            return ['ok' => false, 'candidates' => [], 'error' => $r['error'] ?: "HTTP {$r['status']}"];
        }

        $cands = [];
        foreach ((array)($r['json']['items'] ?? []) as $it) {
            $cid = $it['snippet']['channelId'] ?? ($it['id']['channelId'] ?? '');
            if (!$cid) continue;
            $title = (string)($it['snippet']['title'] ?? '');
            $cands[] = [
                'external_id' => $cid,
                'title'       => $title,
                'description' => mb_substr((string)($it['snippet']['description'] ?? ''), 0, 300),
                'url'         => 'https://www.youtube.com/channel/' . $cid,
                'thumb'       => $it['snippet']['thumbnails']['default']['url'] ?? '',
                // crude name closeness, only to order the list a human reads
                'score'       => self::closeness($brandName, $title),
            ];
        }
        usort($cands, static fn($a, $b) => $b['score'] <=> $a['score']);

        return ['ok' => true, 'candidates' => $cands, 'error' => ''];
    }

    private static function closeness(string $brand, string $title): float
    {
        $b = mb_strtolower(trim($brand));
        $t = mb_strtolower(trim($title));
        if ($b === $t) return 1.0;
        if (str_contains($t, $b)) return 0.8;
        similar_text($b, $t, $pct);
        return round($pct / 100, 3);
    }

    /* ============================================================
       Collecting
       ============================================================ */

    /**
     * Read one channel: its totals today, plus its recent videos and
     * their numbers.
     */
    public function collect(array $channel, int $days = 90): array
    {
        $logId = $this->logStart((int)$channel['id']);
        if (!$this->ready()) {
            $this->logEnd($logId, false, 0, $this->blockedReason());
            return ['ok' => false, 'items' => 0, 'error' => $this->blockedReason()];
        }

        $cid = trim((string)($channel['external_id'] ?? ''));
        if ($cid === '') {
            $msg = 'No channel id on file. Run bin/resolve-channels.php or paste one on the Channels screen.';
            $this->logEnd($logId, false, 0, $msg);
            return ['ok' => false, 'items' => 0, 'error' => $msg];
        }

        try {
            $info = $this->channelInfo([$cid]);
            if (!isset($info[$cid])) {
                $msg = 'YouTube returned nothing for that channel id. It may have been deleted or renamed.';
                BrandRegistry::noteSync((int)$channel['id'], false, $msg);
                $this->logEnd($logId, false, 0, $msg);
                return ['ok' => false, 'items' => 0, 'error' => $msg];
            }
            $c = $info[$cid];

            $this->saveSnapshot((int)$channel['id'], date('Y-m-d'), [
                'followers'      => $c['subscribers'],
                'content_count'  => $c['videos'],
                'lifetime_views' => $c['views'],
            ], 'API', $c['raw']);

            $items = 1;
            if ($c['uploads']) {
                $items += $this->videos((int)$channel['id'], $c['uploads'], $days);
            }

            BrandRegistry::noteSync((int)$channel['id'], true);
            $this->logEnd($logId, true, $items);
            return ['ok' => true, 'items' => $items, 'error' => ''];

        } catch (Throwable $e) {
            BrandRegistry::noteSync((int)$channel['id'], false, $e->getMessage());
            $this->logEnd($logId, false, 0, $e->getMessage());
            return ['ok' => false, 'items' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * Totals for up to 50 channels in ONE unit of quota. The whole
     * competitor set is one call.
     *
     * @param string[] $ids
     * @return array<string, array>
     */
    public function channelInfo(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 50) as $chunk) {
            if (!$this->spend(self::COST_CHANNELS)) break;
            $r = $this->call('channels', [
                'part' => 'snippet,statistics,contentDetails',
                'id'   => implode(',', $chunk),
                'maxResults' => 50,
            ]);
            if ($r['status'] !== 200) {
                throw new RuntimeException($r['error'] ?: "channels.list HTTP {$r['status']}");
            }
            foreach ((array)($r['json']['items'] ?? []) as $it) {
                $id = (string)($it['id'] ?? '');
                if ($id === '') continue;
                $st = $it['statistics'] ?? [];
                $out[$id] = [
                    'title'       => (string)($it['snippet']['title'] ?? ''),
                    'subscribers' => ($st['hiddenSubscriberCount'] ?? false) ? null : ($st['subscriberCount'] ?? null),
                    // A channel can hide its subscriber count. NULL, not
                    // 0 -- "hidden" and "nobody" are different facts.
                    'views'       => $st['viewCount'] ?? null,
                    'videos'      => $st['videoCount'] ?? null,
                    'uploads'     => $it['contentDetails']['relatedPlaylists']['uploads'] ?? '',
                    'raw'         => $it,
                ];
            }
        }
        return $out;
    }

    /**
     * Recent videos and their numbers, via the uploads playlist rather
     * than search -- 1 unit instead of 100, and it returns the channel's
     * own ordering rather than YouTube's idea of relevance.
     */
    private function videos(int $channelId, string $uploadsPlaylist, int $days): int
    {
        $cutoff = strtotime("-$days days");
        $ids = [];
        $meta = [];
        $page = '';

        for ($p = 0; $p < 4; $p++) {          // at most 200 videos per channel per run
            if (!$this->spend(self::COST_PLAYLIST)) break;
            $r = $this->call('playlistItems', [
                'part' => 'snippet,contentDetails',
                'playlistId' => $uploadsPlaylist,
                'maxResults' => 50,
                'pageToken'  => $page ?: null,
            ]);
            if ($r['status'] !== 200) {
                throw new RuntimeException($r['error'] ?: "playlistItems HTTP {$r['status']}");
            }

            $stop = false;
            foreach ((array)($r['json']['items'] ?? []) as $it) {
                $vid = $it['contentDetails']['videoId'] ?? '';
                $at  = strtotime((string)($it['contentDetails']['videoPublishedAt']
                        ?? ($it['snippet']['publishedAt'] ?? '')));
                if (!$vid || !$at) continue;
                if ($at < $cutoff) { $stop = true; break; }
                $ids[] = $vid;
                $meta[$vid] = [
                    'published_at' => date('Y-m-d H:i:s', $at),
                    'title'        => (string)($it['snippet']['title'] ?? ''),
                    'body'         => (string)($it['snippet']['description'] ?? ''),
                    'thumb_url'    => $it['snippet']['thumbnails']['medium']['url']
                                      ?? ($it['snippet']['thumbnails']['default']['url'] ?? ''),
                ];
            }
            // The uploads playlist is newest-first, so the first video
            // older than the cutoff means every one after it is too.
            if ($stop) break;
            $page = (string)($r['json']['nextPageToken'] ?? '');
            if ($page === '') break;
        }

        if (!$ids) return 0;

        $n = 0;
        $today = date('Y-m-d');
        foreach (array_chunk($ids, 50) as $chunk) {
            if (!$this->spend(self::COST_VIDEOS)) break;
            $r = $this->call('videos', [
                'part' => 'snippet,statistics,contentDetails',
                'id'   => implode(',', $chunk),
                'maxResults' => 50,
            ]);
            if ($r['status'] !== 200) {
                throw new RuntimeException($r['error'] ?: "videos.list HTTP {$r['status']}");
            }

            foreach ((array)($r['json']['items'] ?? []) as $it) {
                $vid = (string)($it['id'] ?? '');
                if ($vid === '' || !isset($meta[$vid])) continue;
                $st  = $it['statistics'] ?? [];
                $dur = self::seconds((string)($it['contentDetails']['duration'] ?? ''));

                $contentId = $this->saveContent($channelId, 'YOUTUBE', [
                    'ext_id'       => $vid,
                    'published_at' => $meta[$vid]['published_at'],
                    // Under ~60s with a vertical aspect is a Short. The
                    // API does not say outright, and the distinction
                    // matters: Shorts views are not comparable with
                    // long-form views in any average.
                    'kind'         => ($dur !== null && $dur <= 60) ? 'short' : 'video',
                    'title'        => $meta[$vid]['title'],
                    'body'         => mb_substr($meta[$vid]['body'], 0, 20000),
                    'permalink'    => 'https://www.youtube.com/watch?v=' . $vid,
                    'thumb_url'    => $meta[$vid]['thumb_url'],
                    'duration_s'   => $dur,
                    'lang'         => (string)($it['snippet']['defaultAudioLanguage']
                                      ?? ($it['snippet']['defaultLanguage'] ?? '')),
                ]);
                if (!$contentId) continue;

                $likes    = self::n($st['likeCount'] ?? null);
                $comments = self::n($st['commentCount'] ?? null);
                $views    = self::n($st['viewCount'] ?? null);
                // likeCount and commentCount are absent when the
                // uploader turns them off -- again NULL, not 0.

                $this->saveMetric($contentId, $today, [
                    'views'       => $views,
                    'video_views' => $views,
                    // YouTube publishes real views, so there is nothing
                    // to model: views are the reach. Written to
                    // est_reach rather than reach because reach is
                    // reserved for figures from an account's own
                    // insights, and this did not come from ours.
                    'est_reach'   => $views,
                    'likes'       => $likes,
                    'comments'    => $comments,
                    'shares'      => null,   // the API does not expose it
                    'engagement'  => ($likes === null && $comments === null)
                                      ? null : (int)$likes + (int)$comments,
                ], 'API', $st);
                $n++;
            }
        }
        return $n;
    }

    /** ISO-8601 duration -> seconds. PT1M30S is 90. */
    private static function seconds(string $iso): ?int
    {
        if ($iso === '' || !preg_match('/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', $iso, $m)) {
            return null;
        }
        return ((int)($m[1] ?? 0)) * 86400 + ((int)($m[2] ?? 0)) * 3600
             + ((int)($m[3] ?? 0)) * 60 + ((int)($m[4] ?? 0));
    }
}
