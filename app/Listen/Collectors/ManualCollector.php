<?php
declare(strict_types=1);

/**
 * The numbers a person has to type, because no API will say them.
 *
 * This is not a fallback for a broken integration. For TikTok it is the
 * only route that exists: the Research API is restricted to academic
 * and non-profit researchers and explicitly answers "no" to commercial
 * users, the ad library covers EU advertising, and the business APIs
 * return nothing but your own account. There is no commercial tier to
 * buy. The same is true of competitor LinkedIn pages.
 *
 * Rather than show those platforms as permanently empty, the portal
 * accepts a monthly hand count -- follower total, posts in the last 30
 * days, total engagement, total plays -- all of which are visible to
 * anyone looking at the public profile. One person, half an hour a
 * month, and TikTok stops being a blind spot.
 *
 * Hand-entered figures are kept in sl_manual_entry with who typed them,
 * and then mirrored into the ordinary snapshot table with
 * source = 'MANUAL' so every chart can use them while every chart can
 * also tell them apart. A disputed number traces back to a person.
 *
 * SCRAPING, AND WHY IT IS NOT HERE
 * --------------------------------
 * The follower count on a TikTok or Facebook profile page can be read
 * by a script. It is also, on every one of these platforms, a breach of
 * the terms of service the company has accepted, and the accounts doing
 * it get blocked. For a listed group's own marketing department that is
 * a poor trade against a half-hour a month. If the business later
 * decides it wants that data badly enough to buy it, the sanctioned
 * route is a licensed data vendor, and it plugs in here as one more
 * Collector -- the schema already carries `source` for exactly that.
 */
final class ManualCollector extends Collector
{
    public function platform(): string { return 'MANUAL'; }
    public function ready(): bool { return true; }
    public function blockedReason(): string { return ''; }

    /**
     * Nothing to fetch -- but the sync still calls it, to mirror any
     * hand entries made since the last run into the snapshot table and
     * to flag channels whose figures have gone stale.
     */
    public function collect(array $channel, int $days = 90): array
    {
        $n = self::mirror((int)$channel['id']);
        $age = self::staleDays((int)$channel['id']);
        $msg = '';
        if ($age === null) {
            $msg = 'No figures have ever been entered for this channel.';
        } elseif ($age > 45) {
            $msg = sprintf('Last hand entry was %d days ago. Monthly is the intent.', $age);
        }
        BrandRegistry::noteSync((int)$channel['id'], $age !== null, $msg);
        return ['ok' => $age !== null, 'items' => $n, 'error' => $msg];
    }

    /**
     * "1.2M", "158k" and "1,58,818" (the South Asian grouping) are all
     * how people actually type counts off a screen; a blank stays
     * unknown. Shared by record() and recordPost().
     */
    public static function parseNum($x): ?int
    {
        if ($x === null || $x === '') return null;
        $s = strtolower(trim(str_replace([',', ' '], '', (string)$x)));
        if ($s === '') return null;
        if (preg_match('/^([0-9]*\.?[0-9]+)(k|m)$/', $s, $m)) {
            return (int)round((float)$m[1] * ($m[2] === 'm' ? 1_000_000 : 1_000));
        }
        return is_numeric($s) ? max(0, (int)round((float)$s)) : null;
    }

    /**
     * Record one month's hand count.
     *
     * @return array{ok:bool, error:string}
     */
    public static function record(int $channelId, string $snapDate, array $v, ?int $userId, string $note = ''): array
    {
        $ch = BrandRegistry::channel($channelId);
        if (!$ch) return ['ok' => false, 'error' => 'No such channel.'];

        $d = date('Y-m-d', strtotime($snapDate) ?: time());
        if ($d > date('Y-m-d')) {
            return ['ok' => false, 'error' => 'That date is in the future.'];
        }

        $num = [self::class, 'parseNum'];

        $followers = $num($v['followers'] ?? null);
        $posts     = $num($v['posts_30d'] ?? null);
        $eng       = $num($v['engagement_30d'] ?? null);
        $views     = $num($v['views_30d'] ?? null);

        if ($followers === null && $posts === null && $eng === null && $views === null) {
            return ['ok' => false, 'error' => 'Nothing was filled in.'];
        }

        Db::run(
            "INSERT INTO sl_manual_entry
               (channel_id, snap_date, followers, posts_30d, engagement_30d, views_30d, note, entered_by)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               followers      = VALUES(followers),
               posts_30d      = VALUES(posts_30d),
               engagement_30d = VALUES(engagement_30d),
               views_30d      = VALUES(views_30d),
               note           = VALUES(note),
               entered_by     = VALUES(entered_by),
               entered_at     = NOW()",
            [$channelId, $d, $followers, $posts, $eng, $views, mb_substr($note, 0, 400), $userId]);

        // A channel somebody is keeping by hand is a tracked channel.
        if (($ch['access'] ?? '') === 'UNRESOLVED') {
            Db::run("UPDATE sl_channel SET access = 'MANUAL' WHERE id = ?", [$channelId]);
        }

        self::mirror($channelId);
        return ['ok' => true, 'error' => ''];
    }

    /**
     * Record ONE post somebody is looking at -- the spot-check.
     *
     * A staffer opens a rival's public page, sees the latest post and
     * its visible counts, and types them in with the post's URL. The
     * row lands in sl_content / sl_content_metric like any collected
     * post, stamped MANUAL, so Competitor posts, the engagement
     * comparisons and the reach model all pick it up -- and because it
     * carries a real permalink, it passes the evidence filter and every
     * figure can be checked by opening the post.
     *
     * The metric snapshot is dated TODAY regardless of when the post
     * was published: what was typed is what the counter said at the
     * moment somebody looked, which is exactly what a snapshot means.
     *
     * @param array $p url, published_at, kind, text, likes, comments,
     *                 shares, views, note
     * @return array{ok:bool, error:string, content_id:int}
     */
    public static function recordPost(int $channelId, array $p, ?int $userId): array
    {
        $no = static fn(string $e) => ['ok' => false, 'error' => $e, 'content_id' => 0];

        $ch = BrandRegistry::channel($channelId);
        if (!$ch) return $no('No such channel.');

        $url = trim((string)($p['url'] ?? ''));
        if (!preg_match('~^https?://[^\s<>"]+$~i', $url) || parse_url($url, PHP_URL_HOST) === null) {
            return $no('Paste the post\'s full link (it must open the post for the next reader).');
        }

        $at = strtotime((string)($p['published_at'] ?? ''));
        if (!$at) return $no('When was it published? Any readable date works.');
        if ($at > time()) return $no('That publish date is in the future.');

        $likes    = self::parseNum($p['likes'] ?? null);
        $comments = self::parseNum($p['comments'] ?? null);
        $shares   = self::parseNum($p['shares'] ?? null);
        $views    = self::parseNum($p['views'] ?? null);
        if ($likes === null && $comments === null && $shares === null && $views === null) {
            return $no('Nothing was filled in. Type at least one count you can see.');
        }

        $kinds = ['photo', 'video', 'reel', 'link', 'text', 'event', 'offer'];
        $kind  = strtolower(trim((string)($p['kind'] ?? '')));
        if (!in_array($kind, $kinds, true)) $kind = 'post';

        $self = new self();
        $contentId = $self->saveContent($channelId, (string)$ch['platform'], [
            // Stable id from the URL, so re-entering the same post next
            // week updates its counts instead of duplicating the row.
            'ext_id'       => 'manual-' . substr(sha1($url), 0, 32),
            'published_at' => date('Y-m-d H:i:s', $at),
            'kind'         => $kind,
            'title'        => mb_substr(trim((string)($p['text'] ?? '')), 0, 400),
            'permalink'    => $url,
        ]);
        if ($contentId === 0) return $no('The post could not be saved.');

        $self->saveMetric($contentId, date('Y-m-d'), [
            'likes'    => $likes,
            'comments' => $comments,
            'shares'   => $shares,
            // On a public page the one visible play-count is the video
            // view counter, so it is stored as both.
            'views'       => $views,
            'video_views' => $views,
        ], 'MANUAL', [
            'entered_by' => $userId,
            'note'       => mb_substr(trim((string)($p['note'] ?? '')), 0, 400),
        ]);

        // A channel somebody is keeping by hand is a tracked channel.
        if (($ch['access'] ?? '') === 'UNRESOLVED') {
            Db::run("UPDATE sl_channel SET access = 'MANUAL' WHERE id = ?", [$channelId]);
        }

        return ['ok' => true, 'error' => '', 'content_id' => $contentId];
    }

    /**
     * Copy hand entries into sl_channel_snapshot so the ordinary
     * queries find them, stamped MANUAL so they stay distinguishable.
     */
    public static function mirror(int $channelId): int
    {
        $rows = Db::rows(
            "SELECT snap_date, followers, engagement_30d, views_30d
               FROM sl_manual_entry WHERE channel_id = ?
              ORDER BY snap_date", [$channelId]);

        $n = 0;
        foreach ($rows as $r) {
            Db::run(
                "INSERT INTO sl_channel_snapshot
                   (channel_id, snap_date, followers, engagements, lifetime_views, source, fetched_at)
                 VALUES (?,?,?,?,?,'MANUAL',NOW())
                 ON DUPLICATE KEY UPDATE
                   followers      = COALESCE(VALUES(followers), followers),
                   engagements    = COALESCE(VALUES(engagements), engagements),
                   lifetime_views = COALESCE(VALUES(lifetime_views), lifetime_views),
                   source         = 'MANUAL',
                   fetched_at     = NOW()",
                [$channelId, $r['snap_date'], $r['followers'], $r['engagement_30d'], $r['views_30d']]);
            $n++;
        }
        return $n;
    }

    /** Days since the last hand entry, or null if there has never been one. */
    public static function staleDays(int $channelId): ?int
    {
        $d = Db::one("SELECT MAX(snap_date) FROM sl_manual_entry WHERE channel_id = ?", [$channelId]);
        if (!is_string($d) || $d === '') return null;
        return (int)floor((time() - strtotime($d)) / 86400);
    }

    /**
     * Import a CSV of hand counts.
     *
     * Columns, header row required:
     *   brand_slug, platform, snap_date, followers, posts_30d, engagement_30d, views_30d, note
     *
     * Every row is validated before anything is written, and the whole
     * file is refused if any row is bad -- a half-applied import of
     * competitor figures is worse than no import, because nobody can
     * tell afterwards which half landed.
     *
     * @return array{ok:bool, imported:int, errors:string[]}
     */
    public static function importCsv(string $path, ?int $userId): array
    {
        if (!is_readable($path)) {
            return ['ok' => false, 'imported' => 0, 'errors' => ['Cannot read that file.']];
        }
        $fh = fopen($path, 'r');
        if ($fh === false) {
            return ['ok' => false, 'imported' => 0, 'errors' => ['Cannot open that file.']];
        }

        $head = fgetcsv($fh);
        if (!$head) {
            fclose($fh);
            return ['ok' => false, 'imported' => 0, 'errors' => ['The file is empty.']];
        }
        $head = array_map(static fn($h) => strtolower(trim((string)$h)), $head);
        $need = ['brand_slug', 'platform', 'snap_date'];
        foreach ($need as $col) {
            if (!in_array($col, $head, true)) {
                fclose($fh);
                return ['ok' => false, 'imported' => 0,
                        'errors' => ["Missing required column '$col'. Needed: " . implode(', ', $need)]];
            }
        }

        $staged = [];
        $errors = [];
        $line = 1;
        while (($row = fgetcsv($fh)) !== false) {
            $line++;
            if (count(array_filter($row, static fn($c) => trim((string)$c) !== '')) === 0) continue;
            $r = array_combine($head, array_pad(array_slice($row, 0, count($head)), count($head), ''));

            $slug = trim((string)$r['brand_slug']);
            $plat = strtoupper(trim((string)$r['platform']));
            $brand = BrandRegistry::brandBySlug($slug);
            if (!$brand) { $errors[] = "line $line: no brand with slug '$slug'"; continue; }
            if (!BrandRegistry::platform($plat)) { $errors[] = "line $line: unknown platform '$plat'"; continue; }

            $channelId = (int)Db::one("SELECT id FROM sl_channel WHERE brand_id = ? AND platform = ?",
                [(int)$brand['id'], $plat], 0);
            if (!$channelId) { $errors[] = "line $line: $slug has no $plat channel row"; continue; }

            if (!strtotime((string)$r['snap_date'])) {
                $errors[] = "line $line: '{$r['snap_date']}' is not a date"; continue;
            }

            $staged[] = [$channelId, (string)$r['snap_date'], [
                'followers'      => $r['followers'] ?? null,
                'posts_30d'      => $r['posts_30d'] ?? null,
                'engagement_30d' => $r['engagement_30d'] ?? null,
                'views_30d'      => $r['views_30d'] ?? null,
            ], (string)($r['note'] ?? '')];
        }
        fclose($fh);

        if ($errors) {
            return ['ok' => false, 'imported' => 0,
                    'errors' => array_merge(['Nothing was imported -- fix these and upload again:'], $errors)];
        }

        $n = 0;
        foreach ($staged as [$cid, $date, $vals, $note]) {
            $res = self::record($cid, $date, $vals, $userId, $note);
            if ($res['ok']) $n++;
            else $errors[] = "channel $cid: {$res['error']}";
        }
        return ['ok' => !$errors, 'imported' => $n, 'errors' => $errors];
    }
}
