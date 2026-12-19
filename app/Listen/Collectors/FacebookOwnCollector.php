<?php
declare(strict_types=1);

/**
 * Our own Facebook Pages -- read out of the marketing app, not Facebook.
 *
 * The marketing app on mkt.a1polymer.net already holds a Page token for
 * each of the five Anwar Pages and already re-reads their posts and
 * numbers every hour (app/cron/facebook.php, FacebookGraph::sync). It
 * writes them into aop_mkt.dm_pages / dm_posts / dm_post_stats /
 * dm_page_stats.
 *
 * So this collector asks that database, not Facebook. Three reasons,
 * and the first is the one that matters:
 *
 *   1. ONE SET OF NUMBERS. If this portal asked Facebook separately,
 *      the two apps would read at different minutes and report
 *      different reach for the same post, and the first question in
 *      any meeting would be which one is right.
 *   2. No second copy of a Page token. Tokens stay sealed in dm_pages
 *      where they already are; a credential copied is a credential to
 *      rotate twice.
 *   3. No extra Facebook rate limit spent for numbers we already have.
 *
 * This is also where TRUE REACH enters the portal. These five Pages are
 * the only channels anywhere in the system with a measured `reach`, and
 * they are therefore what ReachModel calibrates the competitor
 * estimates on. If this collector stops working, every estimated
 * competitor reach in the portal quietly goes stale with it.
 *
 * Column mapping is deliberately one-to-one -- sl_content_metric was
 * given the same shape as dm_post_stats so there is no mapping layer
 * here to get wrong.
 */
final class FacebookOwnCollector extends Collector
{
    public function platform(): string { return 'FACEBOOK'; }

    public function ready(): bool
    {
        $mkt = Db::mkt();
        if ($mkt === null) return false;
        try {
            return (bool)$mkt->query("SHOW TABLES LIKE 'dm_post_stats'")->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    public function blockedReason(): string
    {
        if ($this->ready()) return '';
        if (Db::mkt() === null) return Db::mktReason();
        return 'aop_mkt is reachable but has no dm_post_stats table, so the marketing app\'s '
             . 'Digital Marketing schema was never applied to it. Our own Facebook reach cannot '
             . 'be read until it is.';
    }

    /**
     * @param array $channel an sl_channel row with dm_page_ref set
     */
    public function collect(array $channel, int $days = 90): array
    {
        $logId = $this->logStart((int)$channel['id']);
        if (!$this->ready()) {
            $this->logEnd($logId, false, 0, $this->blockedReason());
            return ['ok' => false, 'items' => 0, 'error' => $this->blockedReason()];
        }

        $mkt = Db::mkt();
        $pageRef = $channel['dm_page_ref'] === null ? 0 : (int)$channel['dm_page_ref'];

        // The seed matches dm_pages by name; if the Page was renamed in
        // the marketing app the link is empty and we try the name again
        // before giving up, because a rename is the likeliest cause.
        if ($pageRef <= 0 && ($channel['handle'] ?? '') !== '') {
            try {
                $st = $mkt->prepare("SELECT id FROM dm_pages WHERE platform='FACEBOOK' AND name = ? LIMIT 1");
                $st->execute([$channel['handle']]);
                $pageRef = (int)$st->fetchColumn();
                if ($pageRef > 0) {
                    Db::run("UPDATE sl_channel SET dm_page_ref = ? WHERE id = ?", [$pageRef, (int)$channel['id']]);
                }
            } catch (Throwable $e) {
                error_log('FacebookOwn relink: ' . $e->getMessage());
            }
        }

        if ($pageRef <= 0) {
            $msg = 'This Page is not linked to a row in aop_mkt.dm_pages. Open the Channels screen '
                 . 'and pick the right Page, or check it is still connected in the marketing app.';
            BrandRegistry::noteSync((int)$channel['id'], false, $msg);
            $this->logEnd($logId, false, 0, $msg);
            return ['ok' => false, 'items' => 0, 'error' => $msg];
        }

        try {
            $items = 0;
            $items += $this->pageDays($mkt, (int)$channel['id'], $pageRef, $days);
            $items += $this->posts($mkt, (int)$channel['id'], $pageRef, $days);

            // Carry the page id and name across so the UI can link out.
            $st = $mkt->prepare("SELECT page_id, name, last_sync_at, last_error FROM dm_pages WHERE id = ?");
            $st->execute([$pageRef]);
            if ($p = $st->fetch()) {
                Db::run("UPDATE sl_channel
                            SET external_id = ?, handle = ?,
                                url = CONCAT('https://www.facebook.com/', ?)
                          WHERE id = ?",
                    [(string)$p['page_id'], (string)$p['name'], (string)$p['page_id'], (int)$channel['id']]);

                // The marketing app's own failure is this portal's
                // failure too -- say so here rather than showing a
                // silently frozen number.
                if (!empty($p['last_error'])) {
                    $msg = 'The marketing app last failed to read this Page: ' . $p['last_error'];
                    BrandRegistry::noteSync((int)$channel['id'], true, $msg);
                    $this->logEnd($logId, true, $items, $msg);
                    return ['ok' => true, 'items' => $items, 'error' => $msg];
                }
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

    /** Page-level daily figures -- reach, views, engagements, followers. */
    private function pageDays(PDO $mkt, int $channelId, int $pageRef, int $days): int
    {
        $st = $mkt->prepare(
            "SELECT snap_date, reach, views, engagements, follows, unfollows, followers
               FROM dm_page_stats
              WHERE page_ref = ? AND snap_date >= (CURDATE() - INTERVAL ? DAY)
              ORDER BY snap_date");
        $st->execute([$pageRef, $days]);

        $n = 0;
        foreach ($st as $d) {
            $this->saveSnapshot($channelId, (string)$d['snap_date'], [
                'followers'   => $d['followers'],
                'reach'       => $d['reach'],        // MEASURED
                'impressions' => $d['views'],
                'engagements' => $d['engagements'],
                'follows'     => $d['follows'],
                'unfollows'   => $d['unfollows'],
            ], 'OWN_INSIGHTS');
            $this->apiCalls++;
            $n++;
        }
        return $n;
    }

    /** Posts and their numbers. */
    private function posts(PDO $mkt, int $channelId, int $pageRef, int $days): int
    {
        $st = $mkt->prepare(
            "SELECT p.fb_post_id, p.created_time, p.message, p.permalink, p.picture_url,
                    p.status_type, p.media_type,
                    s.snap_date, s.reach, s.views, s.reactions, s.comments, s.shares,
                    s.clicks, s.video_views
               FROM dm_posts p
               LEFT JOIN dm_post_stats s
                      ON s.fb_post_id = p.fb_post_id
                     AND s.snap_date = (SELECT MAX(snap_date) FROM dm_post_stats
                                         WHERE fb_post_id = p.fb_post_id)
              WHERE p.page_ref = ?
                AND p.created_time >= (CURDATE() - INTERVAL ? DAY)
              ORDER BY p.created_time DESC");
        $st->execute([$pageRef, $days]);

        $n = 0;
        foreach ($st as $p) {
            $contentId = $this->saveContent($channelId, 'FACEBOOK', [
                'ext_id'       => (string)$p['fb_post_id'],
                'published_at' => (string)$p['created_time'],
                'kind'         => (string)($p['media_type'] ?: $p['status_type'] ?: ''),
                // Facebook posts have no title; the first line of the
                // message is what every screen actually wants to show.
                'title'        => mb_substr(trim(strtok((string)($p['message'] ?? ''), "\n")), 0, 400),
                'body'         => $p['message'],
                'permalink'    => (string)($p['permalink'] ?? ''),
                'thumb_url'    => (string)($p['picture_url'] ?? ''),
            ]);
            if (!$contentId) continue;

            if ($p['snap_date'] !== null) {
                $reactions = self::n($p['reactions']);
                $comments  = self::n($p['comments']);
                $shares    = self::n($p['shares']);
                $this->saveMetric($contentId, (string)$p['snap_date'], [
                    'views'       => $p['views'],
                    'reach'       => $p['reach'],      // MEASURED -- the whole point
                    'likes'       => $reactions,
                    'comments'    => $comments,
                    'shares'      => $shares,
                    'clicks'      => $p['clicks'],
                    'video_views' => $p['video_views'],
                    'engagement'  => ($reactions === null && $comments === null && $shares === null)
                                     ? null : (int)$reactions + (int)$comments + (int)$shares,
                ], 'OWN_INSIGHTS');
            }
            $n++;
        }
        return $n;
    }

    /**
     * Comments on our own Pages, as mentions.
     *
     * The marketing app's DigitalMonitor already fetches these and
     * already sorts them into QUESTION / LEAD / COMPLAINT / PRAISE /
     * SPAM / OTHER -- by AI where it is switched on, by Bangla and
     * English keyword rules where it is not. Copying the result across
     * means the Mentions screen has real, already-classified Bangla
     * comments in it on day one, instead of waiting on a public-search
     * feed that may never be approved.
     *
     * Only comments from the public are taken: by_page = 0 excludes our
     * own replies, which would otherwise read as people talking about us.
     */
    public function mentions(int $channelId, int $brandId, int $days = 30): int
    {
        $mkt = Db::mkt();
        if ($mkt === null) return 0;

        $pageRef = (int)Db::one("SELECT dm_page_ref FROM sl_channel WHERE id = ?", [$channelId], 0);
        if ($pageRef <= 0) return 0;

        try {
            if (!$mkt->query("SHOW TABLES LIKE 'dm_comments'")->fetchColumn()) return 0;

            $st = $mkt->prepare(
                "SELECT c.fb_comment_id, c.from_name, c.message, c.created_time,
                        c.tag, c.sentiment, c.handled_at, c.permalink, c.fb_post_id
                   FROM dm_comments c
                  WHERE c.page_ref = ?
                    AND c.by_page = 0
                    AND c.created_time >= (CURDATE() - INTERVAL ? DAY)
                  ORDER BY c.created_time DESC
                  LIMIT 2000");
            $st->execute([$pageRef, $days]);

            $ins = Db::pdo()->prepare(
                "INSERT INTO sl_mention
                   (brand_id, platform, ext_id, found_at, said_at, author, body, url,
                    sentiment, tag, on_content, handled)
                 VALUES (?,'FACEBOOK',?,NOW(),?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                   body      = VALUES(body),
                   sentiment = VALUES(sentiment),
                   tag       = VALUES(tag),
                   handled   = VALUES(handled)");

            $n = 0;
            foreach ($st as $c) {
                // aop_mkt spells sentiment POSITIVE/NEUTRAL/NEGATIVE;
                // this schema spells it POS/NEU/NEG.
                $sent = match ((string)($c['sentiment'] ?? '')) {
                    'POSITIVE' => 'POS',
                    'NEGATIVE' => 'NEG',
                    'NEUTRAL'  => 'NEU',
                    default    => 'UNKNOWN',
                };
                // Link the comment to the post it sits on, when we hold it.
                $onContent = Db::one(
                    "SELECT id FROM sl_content WHERE platform = 'FACEBOOK' AND ext_id = ?",
                    [(string)$c['fb_post_id']]);

                $ins->execute([
                    $brandId,
                    (string)$c['fb_comment_id'],
                    (string)$c['created_time'],
                    mb_substr((string)($c['from_name'] ?? ''), 0, 190),
                    $c['message'],
                    mb_substr((string)($c['permalink'] ?? ''), 0, 600),
                    $sent,
                    mb_substr((string)($c['tag'] ?? ''), 0, 30),
                    $onContent === false || $onContent === null ? null : (int)$onContent,
                    empty($c['handled_at']) ? 0 : 1,
                ]);
                $n++;
            }
            return $n;

        } catch (Throwable $e) {
            error_log('FacebookOwn::mentions: ' . $e->getMessage());
            return 0;
        }
    }
}
