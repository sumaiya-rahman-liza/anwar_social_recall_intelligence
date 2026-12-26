<?php
declare(strict_types=1);

/**
 * The advisor: everything the data already knows, said out loud.
 *
 * Two jobs. First, the FINDINGS sweep: deterministic rules read the
 * tables every other screen reads and write anything exceptional to
 * sl_insight -- a machine-blind website, a question a rival owns, a
 * unit posting at half its rivals' pace, a collector switched off.
 * Every row carries `method`: how it was derived, so nothing on the
 * Advisor screen asks to be taken on faith.
 *
 * Second, PROJECTIONS: a least-squares line through the recent weekly
 * points, extended one step. That is all a projection is here, and
 * the page says so -- "at the current pace" is a statement about the
 * pace, not a promise about the future. A portal that forecasts with
 * more confidence than its data carries is lying in graphs.
 */
final class Advisor
{
    /** Re-derive every finding. Idempotent; safe on every page view. */
    public static function sweep(): array
    {
        $out = ['written' => 0];
        $units = Db::rows("SELECT id, name FROM aop_mkt.sbu ORDER BY id");
        if (!$units) $units = [];

        foreach (self::websiteRules() as $i)             $out['written'] += self::note(...$i);
        foreach ($units as $u) {
            foreach (self::aiRules((int)$u['id'], (string)$u['name']) as $i)     $out['written'] += self::note(...$i);
            foreach (self::socialRules((int)$u['id'], (string)$u['name']) as $i) $out['written'] += self::note(...$i);
        }
        foreach (self::coverageRules() as $i)            $out['written'] += self::note(...$i);
        foreach (self::configRules() as $i)              $out['written'] += self::note(...$i);
        return $out;
    }

    /* ------------- the rules ------------- */

    /** Our websites against the rivals', from Website watch. */
    private static function websiteRules(): array
    {
        $out = [];
        $rows = Db::rows(
            "SELECT b.name, b.kind, b.sbu_id, s.id AS site_id, s.url,
                    sn.text_chars, sn.has_jsonld
               FROM sl_site s
               JOIN sl_brand b ON b.id = s.brand_id
               JOIN sl_site_snapshot sn ON sn.id =
                    (SELECT MAX(id) FROM sl_site_snapshot WHERE site_id = s.id AND ok = 1)
              WHERE s.status = 'ACTIVE' AND b.status = 'ACTIVE'");

        $rivalChars = array_map(static fn($r) => (int)$r['text_chars'],
            array_filter($rows, static fn($r) => $r['kind'] === 'COMPETITOR'));
        sort($rivalChars);
        $rivalMedian = $rivalChars ? $rivalChars[(int)(count($rivalChars) / 2)] : 0;
        $rivalsWithLd = count(array_filter($rows,
            static fn($r) => $r['kind'] === 'COMPETITOR' && (int)$r['has_jsonld'] === 1));

        foreach ($rows as $r) {
            if ($r['kind'] !== 'OWN') continue;
            if ((int)$r['text_chars'] < 500) {
                $out[] = ['ACT', 'website', $r['sbu_id'] ? (int)$r['sbu_id'] : null,
                    $r['name'] . '\'s website is machine-blind',
                    sprintf('%s shows a crawler %s characters of text; the rival median is %s. '
                          . 'The December audit\'s rule: engines named Anwar Group in 98%% of answers '
                          . 'when they could read one of our sites, 12%% when they could not.',
                        $r['url'], number_format((int)$r['text_chars']), number_format($rivalMedian)),
                    'Readable characters from the latest Website watch snapshot (plain fetch, no '
                  . 'JavaScript -- what AI crawlers get), compared with the median of all tracked rivals.',
                    'site-profile.php?site=' . (int)$r['site_id']];
            }
            if ((int)$r['has_jsonld'] === 0 && $rivalsWithLd >= 2) {
                $out[] = ['WATCH', 'website', $r['sbu_id'] ? (int)$r['sbu_id'] : null,
                    'No structured data on ' . $r['name'] . '\'s site',
                    sprintf('%d rival site(s) carry JSON-LD structured data; %s does not. It is the '
                          . 'cheapest fix on the web team\'s list.', $rivalsWithLd, $r['url']),
                    'JSON-LD presence detected in the page source on the latest weekly read.',
                    'site-profile.php?site=' . (int)$r['site_id']];
            }
        }

        $changed = Db::rows(
            "SELECT b.name, s.id AS site_id, sn.changes FROM sl_site_snapshot sn
               JOIN sl_site s ON s.id = sn.site_id
               JOIN sl_brand b ON b.id = s.brand_id
              WHERE b.kind = 'COMPETITOR' AND sn.changes IS NOT NULL AND sn.changes <> ''
                AND sn.fetched_at > (NOW() - INTERVAL 8 DAY)");
        foreach ($changed as $c) {
            $out[] = ['WATCH', 'website', null,
                $c['name'] . ' changed their website this week',
                mb_substr((string)$c['changes'], 0, 300),
                'Diff between this week\'s and last week\'s read of their homepage: titles, '
              . 'headings and text volume. A rival\'s new product line lands on their site first.',
                'site-profile.php?site=' . (int)$c['site_id']];
        }
        return $out;
    }

    /** The AI gap board, condensed to what must be acted on. */
    private static function aiRules(int $unit, string $name): array
    {
        $audit = AiRecall::latestAudit($unit);
        if (!$audit) {
            return [['INFO', 'ai', $unit, 'No AI audit on file for ' . $name,
                'Until one runs, this unit\'s AI visibility is unmeasured -- not zero, unmeasured.',
                'Checked sl_ai_audit for a MEASURED audit belonging to this unit.', 'ai.php']];
        }
        $board = AiRecall::gapBoard((int)$audit['id']);
        $buckets = ['RIVAL_PICKED' => 0, 'ABSENT' => 0, 'OPEN' => 0, 'WIN' => 0];
        $topRival = [];
        foreach ($board as $r) {
            $buckets[$r['bucket']]++;
            if ($r['bucket'] === 'RIVAL_PICKED' && $r['top_rival']) {
                $topRival[(string)$r['top_rival']] = ($topRival[(string)$r['top_rival']] ?? 0) + 1;
            }
        }
        arsort($topRival);
        $armsN = BrandRegistry::armsByName($unit);
        $out = [];
        if ($buckets['RIVAL_PICKED'] > 0) {
            $rv = array_key_first($topRival);
            if ($rv !== null) $rv = $armsN[$rv] ?? $rv;
            $out[] = ['ACT', 'ai', $unit,
                sprintf('%d question(s) where AI sends %s\'s buyers to a rival', $buckets['RIVAL_PICKED'], $name),
                sprintf('Most often to %s. Each is a buyer who asked, got a confident answer, and it '
                      . 'was somebody else. The gap board lists every one with what the engines said.',
                    $rv ?: 'various rivals'),
                'From the latest audit\'s per-question gap board: questions where an engine '
              . 'RECOMMENDED a competitor and never this unit\'s own brands.',
                'ai-gaps.php'];
        }
        if ($buckets['OPEN'] > 0) {
            $out[] = ['WATCH', 'ai', $unit,
                sprintf('%d open-ground question(s) for %s', $buckets['OPEN'], $name),
                'Questions where no company is recommended at all — the cheapest wins available, '
              . 'because no rival defends them yet. One good page per question.',
                'Gap-board bucket OPEN: no RECOMMENDED stance for anyone in the latest audit.',
                'ai-gaps.php'];
        }
        return $out;
    }

    /** Posting pace, ours against the rivals', last 28 days. */
    private static function socialRules(int $unit, string $name): array
    {
        $r = Db::row(
            "SELECT SUM(b.kind = 'OWN') AS own_posts,
                    SUM(b.kind = 'COMPETITOR') AS rival_posts,
                    COUNT(DISTINCT CASE WHEN b.kind = 'COMPETITOR' THEN b.id END) AS rivals
               FROM sl_content ct
               JOIN sl_channel c ON c.id = ct.channel_id
               JOIN sl_brand b   ON b.id = c.brand_id
              WHERE b.status = 'ACTIVE' AND ct.published_at > (NOW() - INTERVAL 28 DAY)
                AND (c.sbu_id IS NULL OR c.sbu_id = ?)
                AND (b.sbu_id = ? OR EXISTS (SELECT 1 FROM sl_brand_market bm
                       JOIN sl_market mk ON mk.id = bm.market_id
                      WHERE bm.brand_id = b.id AND mk.sbu_id = ?))", [$unit, $unit, $unit]) ?: [];
        $own = (int)($r['own_posts'] ?? 0);
        $rivals = max(1, (int)($r['rivals'] ?? 0));
        $rivalAvg = (int)($r['rival_posts'] ?? 0) / $rivals;
        if ($rivalAvg >= 2 && $own < $rivalAvg / 2) {
            return [['WATCH', 'social', $unit,
                $name . ' publishes at less than half its rivals\' pace',
                sprintf('%d post(s) in 28 days against a rival average of %.1f. Output volume is '
                      . 'the one lever entirely in our hands.', $own, $rivalAvg),
                'Tracked posts in the last 28 days (YouTube + own Facebook + hand entries), this '
              . 'unit\'s own brands against the average across its tracked rivals.',
                'competitor-posts.php']];
        }
        return [];
    }

    /** Blind spots: channels and hand counts going stale. */
    private static function coverageRules(): array
    {
        $out = [];
        $blind = Db::row(
            "SELECT COUNT(*) n FROM sl_channel c JOIN sl_brand b ON b.id = c.brand_id
              WHERE c.status = 'ACTIVE' AND b.status = 'ACTIVE' AND b.kind = 'COMPETITOR'
                AND c.platform = 'YOUTUBE' AND c.access = 'UNRESOLVED'");
        if ((int)($blind['n'] ?? 0) > 0) {
            $out[] = ['WATCH', 'coverage', null,
                (int)$blind['n'] . ' competitor YouTube channel(s) still unlinked',
                'YouTube is the one platform that reports fully on rivals, free — every unlinked '
              . 'channel is a rival whose output the portal cannot see.',
                'Channels with access = UNRESOLVED on the Channels screen; linking is pasting the '
              . 'channel URL once.',
                'channels.php?access=UNRESOLVED&platform=YOUTUBE'];
        }
        $stale = Db::row(
            "SELECT COUNT(DISTINCT c.id) n FROM sl_channel c JOIN sl_brand b ON b.id = c.brand_id
              WHERE c.access = 'MANUAL' AND c.status = 'ACTIVE' AND b.status = 'ACTIVE'
                AND NOT EXISTS (SELECT 1 FROM sl_manual_entry me
                                 WHERE me.channel_id = c.id AND me.snap_date > (CURDATE() - INTERVAL 45 DAY))");
        if ((int)($stale['n'] ?? 0) > 0) {
            $out[] = ['WATCH', 'coverage', null,
                (int)$stale['n'] . ' hand-counted channel(s) have gone stale',
                'No spot-check entry in 45 days. Monthly is the intent — a stale hand count '
              . 'quietly becomes a wrong number on every chart that uses it.',
                'Channels kept by hand (access = MANUAL) with no sl_manual_entry in 45 days.',
                'spot-check.php'];
        }
        return $out;
    }

    /** Switched-off capability the data cannot substitute for. */
    private static function configRules(): array
    {
        $out = [];
        foreach (AiEngine::all() as $e) {
            if ($e['status'] !== 'ACTIVE') continue;
            $err = trim((string)$e['last_error']);
            if ($err !== '' && AiRecall::isQuotaError($err)) {
                $out[] = ['INFO', 'config', null,
                    $e['name'] . ' is out of quota or credit',
                    'The key is good; the allowance is spent. Audits run on fewer engines until it '
                  . 'resets or the account is topped up — which thins the AI sample.',
                    'The engine\'s own last error, classified as a quota message rather than a fault.',
                    'setup.php'];
            }
        }
        if (Env::get('SERPAPI_KEY', '') === '') {
            $out[] = ['INFO', 'config', null,
                'Google AI Overviews is not being measured',
                'The one AI surface buyers hit without choosing to. A SerpApi key switches the '
              . 'collector on; the code is already deployed and waiting.',
                'SERPAPI_KEY is absent from the environment.',
                'setup.php'];
        }
        if (!Mailer::configured()) {
            $out[] = ['INFO', 'config', null,
                'The Sunday report email is switched off',
                'Leaders read what arrives by itself. SMTP credentials and REPORT_TO in the '
              . 'environment switch it on; the script and schedule already exist.',
                'Mailer::configured() — SMTP_HOST / USER / PASS / FROM not all set.',
                'weekly.php'];
        }
        return $out;
    }

    /* ------------- projections ------------- */

    /**
     * Next week's engagement, ours and the rivals', as a trend line
     * extended one step -- with the fit quality carried along so the
     * screen can say how much the line is worth.
     *
     * @return array{ours:?array, rivals:?array, visibility:?array}
     */
    public static function projections(int $unit): array
    {
        $rows = Db::rows(
            "SELECT DATE(ct.published_at + INTERVAL (7 - DAYOFWEEK(ct.published_at)) DAY) wk,
                    b.kind, SUM(m.engagement) eng
               FROM sl_content ct
               JOIN sl_channel c ON c.id = ct.channel_id
               JOIN sl_brand b   ON b.id = c.brand_id
               LEFT JOIN sl_content_metric m ON m.content_id = ct.id
                    AND m.snap_date = (SELECT MAX(m2.snap_date) FROM sl_content_metric m2
                                        WHERE m2.content_id = ct.id)
              WHERE b.status = 'ACTIVE' AND ct.published_at > (NOW() - INTERVAL 63 DAY)
                AND ct.published_at < (CURDATE() - INTERVAL (DAYOFWEEK(CURDATE()) - 1) DAY)
                AND (? = 0 OR c.sbu_id IS NULL OR c.sbu_id = ?)
                AND (? = 0 OR b.sbu_id = ? OR EXISTS (SELECT 1 FROM sl_brand_market bm
                       JOIN sl_market mk ON mk.id = bm.market_id
                      WHERE bm.brand_id = b.id AND mk.sbu_id = ?))
              GROUP BY wk, b.kind ORDER BY wk", [$unit, $unit, $unit, $unit, $unit]);

        $series = ['OWN' => [], 'COMPETITOR' => []];
        foreach ($rows as $r) $series[(string)$r['kind']][(string)$r['wk']] = (float)$r['eng'];

        $vis = [];
        $vq = "SELECT COALESCE(visibility_unit, visibility) v FROM sl_ai_audit
                WHERE state = 'MEASURED' AND answers_n > 0";
        $va = [];
        if ($unit > 0) { $vq .= ' AND sbu_id = ?'; $va[] = $unit; }
        foreach (Db::rows($vq . ' ORDER BY started_at DESC LIMIT 6', $va) as $r) {
            array_unshift($vis, (float)$r['v']);
        }

        return [
            'ours'       => self::project(array_values($series['OWN'])),
            'rivals'     => self::project(array_values($series['COMPETITOR'])),
            'visibility' => self::project($vis),
        ];
    }

    /**
     * Least squares over the points; the next value on that line.
     * Returns null when there are not enough points to draw one --
     * refusing to forecast IS the honest forecast there.
     */
    public static function project(array $points): ?array
    {
        $n = count($points);
        if ($n < 3) return null;
        $sx = $sy = $sxy = $sxx = 0.0;
        foreach ($points as $i => $y) { $sx += $i; $sy += $y; $sxy += $i * $y; $sxx += $i * $i; }
        $den = $n * $sxx - $sx * $sx;
        if ($den == 0.0) return null;
        $slope = ($n * $sxy - $sx * $sy) / $den;
        $icept = ($sy - $slope * $sx) / $n;
        $next  = max(0.0, $icept + $slope * $n);

        // Fit quality: how much of the movement the line explains.
        $mean = $sy / $n; $ssTot = 0.0; $ssRes = 0.0;
        foreach ($points as $i => $y) {
            $ssTot += ($y - $mean) ** 2;
            $ssRes += ($y - ($icept + $slope * $i)) ** 2;
        }
        $r2 = $ssTot > 0 ? max(0.0, 1 - $ssRes / $ssTot) : 0.0;

        return ['points' => $n, 'last' => end($points), 'next' => $next,
                'slope' => $slope, 'r2' => round($r2, 2)];
    }

    /* ------------- plumbing ------------- */

    private static function note(string $severity, string $kind, ?int $sbuId,
                                 string $title, string $detail, string $method, string $href): int
    {
        // One row per recurring finding: same rule + same subject
        // refreshes in place, so a dismissal stays dismissed.
        $dedupe = sha1($kind . '|' . ($sbuId ?? 0) . '|' . $title);
        return Db::run(
            "INSERT INTO sl_insight (sbu_id, severity, kind, title, detail, method, href, dedupe)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               severity = VALUES(severity), detail = VALUES(detail),
               method = VALUES(method), href = VALUES(href), found_at = NOW()",
            [$sbuId, $severity, $kind, mb_substr($title, 0, 200), $detail,
             mb_substr($method, 0, 400), mb_substr($href, 0, 300), $dedupe]);
    }

    /** Open findings for a unit (group-wide rows included), ACT first. */
    public static function open(int $unit): array
    {
        $sql = "SELECT * FROM sl_insight WHERE status = 'OPEN'";
        $args = [];
        if ($unit > 0) { $sql .= ' AND (sbu_id IS NULL OR sbu_id = ?)'; $args[] = $unit; }
        return Db::rows($sql . " ORDER BY FIELD(severity,'ACT','WATCH','INFO'), found_at DESC", $args);
    }

    public static function setStatus(int $id, string $status): void
    {
        if (!in_array($status, ['OPEN', 'DONE', 'DISMISSED'], true)) return;
        Db::run("UPDATE sl_insight SET status = ? WHERE id = ?", [$status, $id]);
    }

    /** Sweep when the newest finding is older than six hours. */
    public static function freshen(): void
    {
        $latest = Db::one("SELECT MAX(found_at) FROM sl_insight");
        if (!is_string($latest) || strtotime($latest) < time() - 6 * 3600) {
            try { self::sweep(); } catch (Throwable $e) { error_log('Advisor::freshen: ' . $e->getMessage()); }
        }
    }
}
