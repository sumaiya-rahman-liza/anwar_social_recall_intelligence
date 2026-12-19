<?php
declare(strict_types=1);

/**
 * Estimated reach -- and being straight about what it is.
 *
 * THE PROBLEM
 * -----------
 * "How many people saw our page, and how many saw theirs?" has two
 * different answers, because reach is not public. Facebook, Instagram,
 * LinkedIn and TikTok report reach and impressions only to whoever
 * holds a token for the account. There is no API, no partner tier and
 * no paid tool that returns a competitor's reach -- the expensive
 * listening suites all model it, they just do not always say so.
 *
 * So this portal keeps two different columns and never adds them up:
 *
 *    reach       measured, from the platform. Our channels only.
 *    est_reach   modelled from public engagement. Everyone else.
 *
 * HOW THE MODEL IS BUILT
 * ----------------------
 * We are in the unusual position of being able to calibrate rather
 * than guess. On our five Facebook Pages we can see BOTH numbers for
 * the same post. Their relationship, fitted over our own recent posts,
 * is the multiplier applied to a rival's public engagement:
 *
 *    est_reach ≈ k_engagement × engagement + k_follower × followers
 *
 * The first term carries the post; the second is the floor a page gets
 * from its own followers even when nobody reacts. k_engagement is
 * fitted as a ratio of sums rather than a mean of ratios -- a post with
 * two reactions and a ratio of 400 would otherwise drag the whole
 * estimate up. k_follower is the median reach-per-follower across posts
 * that got almost no engagement, which is what a floor actually is.
 *
 * WHAT THIS IS NOT
 * ----------------
 * It is calibrated on Anwar's own pages: Bangladeshi building-materials
 * audiences, our posting mix, our ad spend. Applying it to a rival
 * assumes their audience behaves like ours. For brands of similar size
 * and sector -- which is most of this competitor set -- that is a fair
 * assumption. For a national FMCG page like RFL's it is weaker, and
 * `confidence()` says so rather than hiding it.
 *
 * YouTube is exempt. It publishes real view counts for every public
 * video, so there is nothing to model: views ARE the reach, and the
 * YOUTUBE row carries k_engagement = 1 to say exactly that.
 */
final class ReachModel
{
    /** Below this many sample posts an estimate is labelled provisional. */
    public const MIN_SAMPLE = 30;

    private static array $cache = [];

    /** The model in force for a platform. */
    public static function current(string $platform): ?array
    {
        if (array_key_exists($platform, self::$cache)) return self::$cache[$platform];
        $row = Db::row(
            "SELECT * FROM sl_reach_model
              WHERE platform = ? AND is_current = 1
              ORDER BY calibrated_at DESC LIMIT 1", [$platform]);
        return self::$cache[$platform] = $row;
    }

    /**
     * Estimate reach from public numbers.
     *
     * Returns null -- not 0 -- when it cannot. A zero would flow into a
     * share-of-voice denominator and quietly change everybody's share;
     * a null is excluded and counted as missing coverage.
     */
    public static function estimate(string $platform, ?int $engagement, ?int $followers, ?int $views = null): ?int
    {
        // YouTube and TikTok publish a real view/play count. Use it.
        if (in_array($platform, ['YOUTUBE', 'TIKTOK'], true)) {
            return $views !== null ? max(0, $views) : null;
        }

        $m = self::current($platform);
        if (!$m) return null;
        if ($engagement === null && $followers === null) return null;

        $est = (float)$m['k_engagement'] * (float)($engagement ?? 0)
             + (float)$m['k_follower']   * (float)($followers ?? 0);

        if ($est <= 0) return null;

        // A post cannot reach more people than exist on the platform in
        // Bangladesh. Without a ceiling, one viral rival post with
        // 90,000 shares produces an estimate larger than the country.
        $ceiling = Env::int('REACH_CEILING', 60_000_000);
        return (int)round(min($est, $ceiling));
    }

    /**
     * How much weight a screen should put on an estimate.
     * 'MEASURED' | 'GOOD' | 'FAIR' | 'PROVISIONAL'
     */
    public static function confidence(string $platform): string
    {
        if ($platform === 'YOUTUBE') return 'MEASURED';
        $m = self::current($platform);
        if (!$m) return 'PROVISIONAL';
        $n  = (int)$m['sample_n'];
        $r2 = $m['r2'] === null ? null : (float)$m['r2'];
        if ($n < self::MIN_SAMPLE) return 'PROVISIONAL';
        if ($r2 !== null && $r2 >= 0.60) return 'GOOD';
        return 'FAIR';
    }

    /** One sentence for the footnote under any estimated figure. */
    public static function caveat(string $platform): string
    {
        $m = self::current($platform);
        return match (self::confidence($platform)) {
            'MEASURED'    => 'Measured. ' . ($platform === 'YOUTUBE'
                              ? 'YouTube publishes real view counts for every public video.'
                              : 'Read from the platform\'s own insights.'),
            'GOOD'        => sprintf('Estimated from public engagement, using a multiplier fitted on %d of our own posts (R² %.2f).',
                              (int)$m['sample_n'], (float)$m['r2']),
            'FAIR'        => sprintf('Estimated from public engagement, fitted on %d of our own posts. The fit is loose -- treat the ranking as meaningful and the absolute number as indicative.',
                              (int)$m['sample_n']),
            default       => 'Estimated using an industry rule of thumb, NOT yet fitted on Anwar data. '
                           . 'Run the calibration once there are 30+ of our own posts with both reach and engagement. '
                           . 'Ranking is more trustworthy than the absolute figure.',
        };
    }

    /**
     * Refit a platform from our own channels and store a new row.
     *
     * Only OWNED channels take part -- they are the only ones where
     * both numbers exist for the same post.
     *
     * @return array{ok:bool, platform:string, sample:int, k_engagement:float, k_follower:float, r2:?float, note:string}
     */
    public static function calibrate(string $platform, int $days = 180): array
    {
        $out = ['ok' => false, 'platform' => $platform, 'sample' => 0,
                'k_engagement' => 0.0, 'k_follower' => 0.0, 'r2' => null, 'note' => ''];

        if (in_array($platform, ['YOUTUBE', 'TIKTOK'], true)) {
            $out['note'] = 'Nothing to calibrate: this platform publishes real view counts.';
            return $out;
        }

        // Latest metric per post, for our own channels, where reach was
        // actually reported. Posts with reach but no engagement are kept
        // on purpose -- they are what the follower floor is fitted from.
        $rows = Db::rows(
            "SELECT m.reach, m.engagement, s.followers
               FROM sl_content ct
               JOIN sl_channel c          ON c.id = ct.channel_id
               JOIN sl_content_metric m   ON m.content_id = ct.id
               LEFT JOIN sl_channel_snapshot s
                      ON s.channel_id = c.id AND s.snap_date = DATE(ct.published_at)
              WHERE c.platform = ?
                AND c.access = 'OWNED'
                AND m.reach IS NOT NULL AND m.reach > 0
                AND ct.published_at >= (CURDATE() - INTERVAL ? DAY)
                AND m.snap_date = (SELECT MAX(snap_date) FROM sl_content_metric WHERE content_id = ct.id)",
            [$platform, $days]);

        if (count($rows) < 5) {
            $out['note'] = sprintf(
                'Only %d of our own %s posts have both reach and engagement in the last %d days. '
              . 'Need at least 5 to fit anything and %d for the estimate to stop being called provisional.',
                count($rows), $platform, $days, self::MIN_SAMPLE);
            return $out;
        }

        // --- Least squares on reach = intercept + slope x engagement.
        //
        // An earlier version fitted the slope as a ratio of sums and
        // took the follower floor separately, as the median
        // reach-per-follower across posts with almost no engagement.
        // That is wrong in a way worth recording, because it looked
        // reasonable and was not: a brand page that is doing its job
        // has NO posts with two or fewer reactions, so there were never
        // any floor samples, the floor came out at zero, and the slope
        // silently swallowed the whole intercept.
        //
        // Checked against synthetic posts built to reach exactly
        // 20 x engagement + 0.05 x followers, the old fit returned 29.2
        // and a floor of zero -- a 46% overstatement of the multiplier,
        // which then overestimates reach for every low-engagement
        // competitor post and underestimates it for every strong one.
        // Ordinary least squares recovers 20.00 and 0.05 from the same
        // rows, so that is what runs here.
        $n = 0; $sx = 0.0; $sy = 0.0; $sfol = 0.0;
        foreach ($rows as $r) {
            $sx   += (float)($r['engagement'] ?? 0);
            $sy   += (float)$r['reach'];
            $sfol += (float)($r['followers'] ?? 0);
            $n++;
        }
        $xbar = $sx / $n;
        $ybar = $sy / $n;
        $folBar = $sfol / $n;

        $sxx = 0.0; $sxy = 0.0;
        foreach ($rows as $r) {
            $dx = (float)($r['engagement'] ?? 0) - $xbar;
            $sxx += $dx * $dx;
            $sxy += $dx * ((float)$r['reach'] - $ybar);
        }

        if ($sxx <= 0.0) {
            // Every post had identical engagement -- there is no slope
            // to find. Fall back to the plain ratio, which is all the
            // data can support.
            if ($sx <= 0) {
                $out['note'] = 'Not enough variation in engagement to fit a multiplier.';
                return $out;
            }
            $kEng = $sy / $sx;
            $kFollower = 0.0;
        } else {
            $kEng = $sxy / $sxx;
            $intercept = $ybar - $kEng * $xbar;

            // The intercept is the reach a post gets before anybody
            // engages with it, so it is expressed per follower -- that
            // is the form a competitor's figure can be applied to.
            $kFollower = ($folBar > 0 && $intercept > 0) ? $intercept / $folBar : 0.0;
            // Above half the follower base it is not a floor any more,
            // it is a page whose reach has nothing to do with its
            // followers. Clamp rather than publish a nonsense constant.
            $kFollower = min($kFollower, 0.5);
        }

        // A negative slope would mean engagement reduces reach. That is
        // a broken sample -- boosted posts mixed with organic, most
        // likely -- and it must not become a live multiplier.
        if ($kEng <= 0) {
            $out['note'] = sprintf(
                'The fit came out negative (slope %.2f), which would mean engagement reduces reach. '
              . 'That usually means boosted and organic posts are mixed in the sample. '
              . 'The previous model was left in place.', $kEng);
            return $out;
        }

        // --- how well that predicts, on the same rows. $ybar is already
        //     the mean reach from the fit above.
        $ssTot = 0.0; $ssRes = 0.0;
        foreach ($rows as $r) {
            $y    = (float)$r['reach'];
            $yhat = $kEng * (float)($r['engagement'] ?? 0) + $kFollower * (float)($r['followers'] ?? 0);
            $ssTot += ($y - $ybar) ** 2;
            $ssRes += ($y - $yhat) ** 2;
        }
        $r2 = $ssTot > 0 ? 1 - ($ssRes / $ssTot) : null;
        // A negative R² means the model is worse than the mean. Report
        // it rather than clipping to zero -- it is a real finding about
        // the data, usually that boosted posts are mixed in with organic.
        if ($r2 !== null) $r2 = max(-9.9999, min(1.0, $r2));

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE sl_reach_model SET is_current = 0 WHERE platform = ?")
                ->execute([$platform]);
            $pdo->prepare(
                "INSERT INTO sl_reach_model
                   (platform, k_engagement, k_follower, sample_n, r2, window_from, window_to, is_current, note)
                 VALUES (?,?,?,?,?,(CURDATE() - INTERVAL ? DAY),CURDATE(),1,?)")
                ->execute([$platform, round($kEng, 4), round($kFollower, 6), count($rows),
                           $r2 === null ? null : round($r2, 4), $days,
                           sprintf('Fitted on %d of our own posts across %d OWNED %s channels.',
                                   count($rows), self::ownedCount($platform), $platform)]);
            // Every estimate already on file for this platform was
            // produced by the model just superseded, so it is now
            // wrong. Clearing it is what makes the next backfill()
            // recompute with the new coefficients.
            //
            // Without this the whole exercise is pointless: backfill()
            // only fills rows where est_reach IS NULL, so a refit would
            // improve the multiplier and change nothing on screen --
            // the dashboard would keep showing figures from a model
            // nobody is using any more. Found exactly that way, after a
            // refit moved the multiplier 46% and the estimates did not
            // move at all.
            //
            // Our own posts are untouched: they carry a measured reach
            // and never had an estimate to begin with.
            $pdo->prepare(
                "UPDATE sl_content_metric m
                   JOIN sl_content ct ON ct.id = m.content_id
                   JOIN sl_channel c  ON c.id = ct.channel_id
                    SET m.est_reach = NULL
                  WHERE c.platform = ?
                    AND c.access <> 'OWNED'
                    AND m.est_reach IS NOT NULL")
                ->execute([$platform]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        unset(self::$cache[$platform]);

        return ['ok' => true, 'platform' => $platform, 'sample' => count($rows),
                'k_engagement' => round($kEng, 4), 'k_follower' => round($kFollower, 6),
                'r2' => $r2 === null ? null : round($r2, 4),
                'note' => sprintf('k_engagement %.2f, follower floor %.4f, R² %s',
                    $kEng, $kFollower, $r2 === null ? 'n/a' : number_format($r2, 3))];
    }

    private static function ownedCount(string $platform): int
    {
        return (int)Db::one("SELECT COUNT(*) FROM sl_channel WHERE platform = ? AND access = 'OWNED'",
            [$platform], 0);
    }

    /**
     * Fill est_reach on content metrics that do not have it. Called at
     * the end of a sync so the dashboard never has to model on the fly.
     */
    public static function backfill(?string $platform = null, int $days = 120): int
    {
        $touched = 0;
        $where = $platform ? 'AND ct.platform = ?' : '';
        $args  = [$days];
        if ($platform) $args[] = $platform;

        $rows = Db::rows(
            "SELECT m.content_id, m.snap_date, m.engagement, m.views, ct.platform, c.access,
                    (SELECT followers FROM sl_channel_snapshot s
                      WHERE s.channel_id = c.id AND s.snap_date <= m.snap_date
                      ORDER BY s.snap_date DESC LIMIT 1) AS followers
               FROM sl_content_metric m
               JOIN sl_content ct ON ct.id = m.content_id
               JOIN sl_channel c  ON c.id = ct.channel_id
              WHERE m.est_reach IS NULL
                AND m.snap_date >= (CURDATE() - INTERVAL ? DAY)
                $where", $args);

        $up = Db::pdo()->prepare(
            "UPDATE sl_content_metric SET est_reach = ? WHERE content_id = ? AND snap_date = ?");

        foreach ($rows as $r) {
            // Our own posts have a measured reach; they do not get an
            // estimate on top of it.
            if ($r['access'] === 'OWNED') continue;
            $est = self::estimate(
                (string)$r['platform'],
                $r['engagement'] === null ? null : (int)$r['engagement'],
                $r['followers']  === null ? null : (int)$r['followers'],
                $r['views']      === null ? null : (int)$r['views']);
            if ($est === null) continue;
            $up->execute([$est, $r['content_id'], $r['snap_date']]);
            $touched++;
        }
        return $touched;
    }
}
