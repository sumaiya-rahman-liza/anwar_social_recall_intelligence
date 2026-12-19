<?php
declare(strict_types=1);

/**
 * Share of voice -- "how much of this market's social noise is ours".
 *
 * Computed per market, because a share is only meaningful among brands
 * that actually compete: Anwar Ispat's share against BSRM and KSRM
 * means something; its share against Morium does not.
 *
 * THREE SHARES, NOT ONE
 * ---------------------
 *   posts       share of everything published. Needs no privileged
 *               access at all -- just the ability to read a public
 *               feed -- so it is the most complete and the least
 *               flattering to anyone who posts rarely but well.
 *   engagement  share of reactions, comments and shares. Measured for
 *               everyone, and the backbone of the report.
 *   reach       share of people reached. MIXED PROVENANCE: measured
 *               for our channels, modelled for everyone else's. Shown
 *               last and always labelled.
 *
 * COVERAGE IS STORED WITH THE SHARE
 * ---------------------------------
 * A 40% share in a market where we can see 4 of 16 brands is not a 40%
 * share; it is 40% of the quarter of the market we happen to watch.
 * coverage_pct travels in the same row so no screen can show one
 * without the other, and `warning()` turns it into a sentence.
 *
 * Rebuilt by bin/sync.php after every run. sl_sov is a cache: it can be
 * truncated and recomputed from sl_content / sl_content_metric at any
 * time without losing anything.
 */
final class ShareOfVoice
{
    /** Below this, a share is not worth putting on a chart. */
    public const MIN_COVERAGE = 50.0;

    /**
     * Recompute one month for every market.
     *
     * @param string $monthStart 'YYYY-MM-01'
     * @return array{markets:int, rows:int}
     */
    public static function rebuildMonth(string $monthStart, array $sbuScope = []): array
    {
        $monthStart = date('Y-m-01', strtotime($monthStart));
        $monthEnd   = date('Y-m-t', strtotime($monthStart));

        $markets = BrandRegistry::markets($sbuScope);
        $rows = 0;

        $pdo = Db::pdo();
        $del = $pdo->prepare("DELETE FROM sl_sov WHERE period_kind='MONTH' AND period_start=? AND market_id=?");
        $ins = $pdo->prepare(
            "INSERT INTO sl_sov
               (period_kind, period_start, market_id, brand_id, platform,
                posts, followers, engagement, views, reach_known, reach_est,
                sov_pct, reach_sov_pct, coverage_pct)
             VALUES ('MONTH',?,?,?,?,?,?,?,?,?,?,?,?,?)");

        foreach ($markets as $m) {
            $marketId = (int)$m['id'];
            $coverage = $m['coverage_pct'] === null ? null : (float)$m['coverage_pct'];

            // Per brand per platform, for this market, this month.
            $facts = Db::rows(
                "SELECT b.id AS brand_id, c.platform, c.access,
                        COUNT(DISTINCT ct.id)                              AS posts,
                        COALESCE(SUM(m.engagement), 0)                     AS engagement,
                        COALESCE(SUM(m.views), 0)                          AS views,
                        SUM(CASE WHEN c.access = 'OWNED' THEN m.reach END)  AS reach_known,
                        SUM(CASE WHEN c.access <> 'OWNED' THEN m.est_reach END) AS reach_est,
                        (SELECT s.followers FROM sl_channel_snapshot s
                          WHERE s.channel_id = c.id AND s.snap_date <= ?
                          ORDER BY s.snap_date DESC LIMIT 1)               AS followers
                   FROM sl_brand b
                   JOIN sl_brand_market bm ON bm.brand_id = b.id AND bm.market_id = ?
                   JOIN sl_channel c       ON c.brand_id = b.id AND c.status = 'ACTIVE'
                                          AND c.access <> 'UNRESOLVED'
                   LEFT JOIN sl_content ct ON ct.channel_id = c.id
                                          AND ct.published_at BETWEEN ? AND ?
                   LEFT JOIN sl_content_metric m
                          ON m.content_id = ct.id
                         AND m.snap_date = (SELECT MAX(snap_date) FROM sl_content_metric
                                             WHERE content_id = ct.id)
                  WHERE b.status = 'ACTIVE'
                  GROUP BY b.id, c.id, c.platform, c.access",
                [$monthEnd, $marketId, $monthStart . ' 00:00:00', $monthEnd . ' 23:59:59']);

            if (!$facts) continue;

            // Roll per-platform rows up into an ALL row per brand, so a
            // screen can ask "share across everything" without summing
            // in SQL and getting the followers double-counted.
            $byBrand = [];
            foreach ($facts as $f) {
                $bid = (int)$f['brand_id'];
                $byBrand[$bid] ??= ['posts' => 0, 'engagement' => 0, 'views' => 0,
                                    'reach_known' => null, 'reach_est' => null, 'followers' => 0];
                $byBrand[$bid]['posts']      += (int)$f['posts'];
                $byBrand[$bid]['engagement'] += (int)$f['engagement'];
                $byBrand[$bid]['views']      += (int)$f['views'];
                $byBrand[$bid]['followers']  += (int)($f['followers'] ?? 0);
                if ($f['reach_known'] !== null) {
                    $byBrand[$bid]['reach_known'] = (int)$byBrand[$bid]['reach_known'] + (int)$f['reach_known'];
                }
                if ($f['reach_est'] !== null) {
                    $byBrand[$bid]['reach_est'] = (int)$byBrand[$bid]['reach_est'] + (int)$f['reach_est'];
                }
            }

            // Denominators. NULL reach contributes nothing -- a brand we
            // cannot estimate is missing from the reach share, which is
            // exactly what coverage_pct is there to warn about.
            $totEng = 0; $totReach = 0;
            foreach ($byBrand as $v) {
                $totEng   += $v['engagement'];
                $totReach += (int)($v['reach_known'] ?? 0) + (int)($v['reach_est'] ?? 0);
            }

            // Per-platform denominators as well, so a share is always
            // taken against the right total. Sharing one platform's
            // engagement against every platform's total would make each
            // brand's Facebook share look small purely because YouTube
            // exists.
            $platTotEng = []; $platTotReach = [];
            foreach ($facts as $f) {
                $p = (string)$f['platform'];
                $platTotEng[$p]   = ($platTotEng[$p] ?? 0) + (int)$f['engagement'];
                $platTotReach[$p] = ($platTotReach[$p] ?? 0)
                                  + (int)($f['reach_known'] ?? 0) + (int)($f['reach_est'] ?? 0);
            }

            $del->execute([$monthStart, $marketId]);

            // per-platform detail
            foreach ($facts as $f) {
                $p = (string)$f['platform'];
                $pEng   = $platTotEng[$p] ?? 0;
                $pReach = $platTotReach[$p] ?? 0;
                $thisReach = (int)($f['reach_known'] ?? 0) + (int)($f['reach_est'] ?? 0);
                $ins->execute([
                    $monthStart, $marketId, (int)$f['brand_id'], $p,
                    (int)$f['posts'], $f['followers'] === null ? null : (int)$f['followers'],
                    (int)$f['engagement'], (int)$f['views'],
                    $f['reach_known'] === null ? null : (int)$f['reach_known'],
                    $f['reach_est']   === null ? null : (int)$f['reach_est'],
                    $pEng > 0 ? round(100 * (int)$f['engagement'] / $pEng, 2) : null,
                    // Left NULL, not 0, when this brand has no reach
                    // figure on this platform -- it is unknown, and the
                    // chart skips it rather than plotting a zero.
                    ($pReach > 0 && $thisReach > 0) ? round(100 * $thisReach / $pReach, 2) : null,
                    $coverage,
                ]);
                $rows++;
            }

            // the ALL row
            foreach ($byBrand as $bid => $v) {
                $reach = (int)($v['reach_known'] ?? 0) + (int)($v['reach_est'] ?? 0);
                $ins->execute([
                    $monthStart, $marketId, $bid, 'ALL',
                    $v['posts'], $v['followers'] ?: null, $v['engagement'], $v['views'],
                    $v['reach_known'], $v['reach_est'],
                    $totEng   > 0 ? round(100 * $v['engagement'] / $totEng, 2) : null,
                    $totReach > 0 && $reach > 0 ? round(100 * $reach / $totReach, 2) : null,
                    $coverage,
                ]);
                $rows++;
            }
        }

        return ['markets' => count($markets), 'rows' => $rows];
    }

    /** Rebuild the last N months. */
    public static function rebuildRecent(int $months = 6, array $sbuScope = []): array
    {
        $out = [];
        for ($i = 0; $i < max(1, $months); $i++) {
            $m = date('Y-m-01', strtotime("-$i month"));
            $out[$m] = self::rebuildMonth($m, $sbuScope);
        }
        return $out;
    }

    /**
     * The table one market's screen shows: every brand ranked, ours
     * marked, for one month and one platform ('ALL' for everything).
     */
    public static function table(int $marketId, string $monthStart, string $platform = 'ALL'): array
    {
        $monthStart = date('Y-m-01', strtotime($monthStart));
        return Db::rows(
            "SELECT s.*, b.name AS brand_name, b.kind, b.company, b.slug
               FROM sl_sov s
               JOIN sl_brand b ON b.id = s.brand_id
              WHERE s.period_kind = 'MONTH' AND s.period_start = ?
                AND s.market_id = ? AND s.platform = ?
              ORDER BY s.engagement DESC, b.name",
            [$monthStart, $marketId, $platform]);
    }

    /** One brand's share across months, for a trend line. */
    public static function trend(int $brandId, int $marketId, int $months = 12, string $platform = 'ALL'): array
    {
        return Db::rows(
            "SELECT period_start, posts, engagement, views, reach_known, reach_est,
                    sov_pct, reach_sov_pct, coverage_pct
               FROM sl_sov
              WHERE period_kind = 'MONTH' AND brand_id = ? AND market_id = ? AND platform = ?
                AND period_start >= (DATE_FORMAT(CURDATE(),'%Y-%m-01') - INTERVAL ? MONTH)
              ORDER BY period_start",
            [$brandId, $marketId, $platform, $months]);
    }

    /** The sentence that has to sit next to any share-of-voice figure. */
    public static function warning(?float $coveragePct, int $blindBrands = 0): string
    {
        if ($coveragePct === null) {
            return 'Coverage for this market is unknown -- treat every share below as indicative only.';
        }
        if ($coveragePct >= 90) return '';
        if ($coveragePct >= self::MIN_COVERAGE) {
            return sprintf('Based on the %.0f%% of this market we can currently see%s. '
                . 'Shares are of the tracked brands, not of the whole market.',
                $coveragePct, $blindBrands ? sprintf(' (%d brand(s) untracked)', $blindBrands) : '');
        }
        return sprintf('ONLY %.0f%% OF THIS MARKET IS TRACKED%s. These shares describe a '
            . 'minority of the competitive set and should not be reported as market share of voice '
            . 'until the missing accounts are added on the Channels screen.',
            $coveragePct, $blindBrands ? sprintf(' — %d brand(s) have no account on file', $blindBrands) : '');
    }
}
