<?php
declare(strict_types=1);

/**
 * What every collector shares: how a number gets written down.
 *
 * Collectors differ entirely in how they ASK -- an API key, a Page
 * token, a person typing -- and not at all in what they do with the
 * answer. Everything below the ask is here, once, so a new platform is
 * one class with one fetch method.
 *
 * Two rules every subclass inherits:
 *
 *   1. Never write 0 for "we did not get a number". NULL means unknown
 *      and 0 means zero, and conflating them is how a share-of-voice
 *      denominator silently changes. The `n()` helper enforces it.
 *
 *   2. Always stamp `source`. A figure whose provenance is not recorded
 *      cannot be defended in a meeting, and this whole portal exists to
 *      be shown in meetings.
 */
abstract class Collector
{
    protected string $runId;
    protected int $apiCalls = 0;
    protected int $quotaUsed = 0;

    public function __construct(?string $runId = null)
    {
        $this->runId = $runId ?: bin2hex(random_bytes(16));
    }

    abstract public function platform(): string;

    /** Is this collector usable right now -- key present, tables there? */
    abstract public function ready(): bool;

    /** Why not, in a sentence a marketing manager can act on. */
    abstract public function blockedReason(): string;

    /**
     * Read one channel.
     * @return array{ok:bool, items:int, error:string}
     */
    abstract public function collect(array $channel, int $days): array;

    /* ---------------- writing ---------------- */

    /** Unknown stays unknown. */
    protected static function n($v): ?int
    {
        if ($v === null || $v === '' || !is_numeric($v)) return null;
        return max(0, (int)$v);
    }

    protected function saveSnapshot(int $channelId, string $date, array $v, string $source, ?array $raw = null): void
    {
        Db::run(
            "INSERT INTO sl_channel_snapshot
               (channel_id, snap_date, followers, following, content_count, lifetime_views,
                reach, impressions, engagements, follows, unfollows, source, raw, fetched_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE
               followers      = COALESCE(VALUES(followers), followers),
               following      = COALESCE(VALUES(following), following),
               content_count  = COALESCE(VALUES(content_count), content_count),
               lifetime_views = COALESCE(VALUES(lifetime_views), lifetime_views),
               reach          = COALESCE(VALUES(reach), reach),
               impressions    = COALESCE(VALUES(impressions), impressions),
               engagements    = COALESCE(VALUES(engagements), engagements),
               follows        = COALESCE(VALUES(follows), follows),
               unfollows      = COALESCE(VALUES(unfollows), unfollows),
               source         = VALUES(source),
               raw            = COALESCE(VALUES(raw), raw),
               fetched_at     = NOW()",
            [$channelId, $date,
             self::n($v['followers'] ?? null), self::n($v['following'] ?? null),
             self::n($v['content_count'] ?? null), self::n($v['lifetime_views'] ?? null),
             self::n($v['reach'] ?? null), self::n($v['impressions'] ?? null),
             self::n($v['engagements'] ?? null),
             self::n($v['follows'] ?? null), self::n($v['unfollows'] ?? null),
             $source,
             $raw === null ? null : json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        // COALESCE on update, not plain VALUES: a second collector
        // filling in one more column for the same day must not blank
        // the columns the first one already got.
    }

    /** @return int the sl_content id */
    protected function saveContent(int $channelId, string $platform, array $c): int
    {
        Db::run(
            "INSERT INTO sl_content
               (channel_id, platform, ext_id, published_at, kind, title, body, permalink, thumb_url, duration_s, lang)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               title     = VALUES(title),
               body      = VALUES(body),
               permalink = VALUES(permalink),
               thumb_url = VALUES(thumb_url),
               kind      = VALUES(kind),
               duration_s= COALESCE(VALUES(duration_s), duration_s)",
            [$channelId, $platform, (string)$c['ext_id'], (string)$c['published_at'],
             mb_substr((string)($c['kind'] ?? ''), 0, 30),
             mb_substr((string)($c['title'] ?? ''), 0, 400),
             $c['body'] ?? null,
             mb_substr((string)($c['permalink'] ?? ''), 0, 600),
             mb_substr((string)($c['thumb_url'] ?? ''), 0, 600),
             self::n($c['duration_s'] ?? null),
             mb_substr((string)($c['lang'] ?? ''), 0, 10)]);

        return (int)Db::one("SELECT id FROM sl_content WHERE platform = ? AND ext_id = ?",
            [$platform, (string)$c['ext_id']], 0);
    }

    protected function saveMetric(int $contentId, string $date, array $v, string $source, ?array $raw = null): void
    {
        $likes    = self::n($v['likes'] ?? null);
        $comments = self::n($v['comments'] ?? null);
        $shares   = self::n($v['shares'] ?? null);
        $saves    = self::n($v['saves'] ?? null);

        // Engagement is stored rather than summed in a view, because the
        // definition differs per platform -- YouTube's API has no shares
        // figure at all -- and the definition has to travel with the row.
        $eng = $v['engagement'] ?? null;
        if ($eng === null) {
            $parts = array_filter([$likes, $comments, $shares, $saves],
                static fn($x) => $x !== null);
            $eng = $parts ? array_sum($parts) : null;
        }

        Db::run(
            "INSERT INTO sl_content_metric
               (content_id, snap_date, views, reach, likes, comments, shares, saves,
                clicks, video_views, engagement, est_reach, source, raw, fetched_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE
               views       = COALESCE(VALUES(views), views),
               reach       = COALESCE(VALUES(reach), reach),
               likes       = COALESCE(VALUES(likes), likes),
               comments    = COALESCE(VALUES(comments), comments),
               shares      = COALESCE(VALUES(shares), shares),
               saves       = COALESCE(VALUES(saves), saves),
               clicks      = COALESCE(VALUES(clicks), clicks),
               video_views = COALESCE(VALUES(video_views), video_views),
               engagement  = COALESCE(VALUES(engagement), engagement),
               est_reach   = COALESCE(VALUES(est_reach), est_reach),
               source      = VALUES(source),
               raw         = COALESCE(VALUES(raw), raw),
               fetched_at  = NOW()",
            [$contentId, $date,
             self::n($v['views'] ?? null), self::n($v['reach'] ?? null),
             $likes, $comments, $shares, $saves,
             self::n($v['clicks'] ?? null), self::n($v['video_views'] ?? null),
             self::n($eng), self::n($v['est_reach'] ?? null),
             $source,
             $raw === null ? null : json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    /* ---------------- logging ---------------- */

    protected function logStart(?int $channelId): int
    {
        Db::run("INSERT INTO sl_sync_log (run_id, platform, channel_id, started_at) VALUES (?,?,?,NOW())",
            [$this->runId, $this->platform(), $channelId]);
        return (int)Db::pdo()->lastInsertId();
    }

    protected function logEnd(int $logId, bool $ok, int $items, string $error = ''): void
    {
        Db::run("UPDATE sl_sync_log
                    SET finished_at = NOW(), ok = ?, items = ?, api_calls = ?, quota_used = ?, error = ?
                  WHERE id = ?",
            [$ok ? 1 : 0, $items, $this->apiCalls, $this->quotaUsed, mb_substr($error, 0, 800), $logId]);
    }

    public function runId(): string { return $this->runId; }
    public function quotaUsed(): int { return $this->quotaUsed; }
}
