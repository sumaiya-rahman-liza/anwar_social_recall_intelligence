<?php
declare(strict_types=1);

/**
 * Every aggregate the Monitor and Intelligence screens read.
 *
 * One class rather than query-per-page, because the same five numbers
 * (total mentions, share of voice, sentiment split, reach, engagement)
 * appear on four screens each and have to agree on all of them. A
 * dashboard whose Overview and Brand health disagree about the negative
 * share is worse than one that shows neither.
 *
 * EVERY METHOD TAKES THE SAME FILTER
 * ----------------------------------
 * `$f` is the filter bar: from, to, sbu[], platform[], topic[],
 * intent[], sentiment[], brand[]. `where()` turns it into SQL once, so
 * a new filter added to the bar reaches every chart without touching
 * twelve queries.
 *
 * PERIOD-ON-PERIOD
 * ----------------
 * Every headline carries a delta against the immediately preceding
 * window of the same length. That is what makes "344 mentions" mean
 * something. `previous()` shifts the filter back by its own span.
 */
final class Insights
{
    /** Normalise the request into a filter array. */
    public static function filter(array $q, array $sbuScope = [], int $defaultDays = 30): array
    {
        // Default window is 30 days unless a screen asks for longer.
        // The listing screens compare against the window before them,
        // so their default stays short enough that a comparable
        // previous window actually has data in it; the dashboard asks
        // for 365 because an overview's job is the year, with the
        // filter bar still narrowing to any month.
        $to   = isset($q['to'])   && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$q['to'])   ? (string)$q['to']   : date('Y-m-d');
        $from = isset($q['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$q['from']) ? (string)$q['from']
              : date('Y-m-d', strtotime('-' . (max(1, $defaultDays) - 1) . ' days', strtotime($to)));
        if ($from > $to) [$from, $to] = [$to, $from];

        $unit = class_exists('Unit') ? Unit::id() : 0;

        $arr = static function ($v): array {
            if ($v === null || $v === '') return [];
            if (is_array($v)) return array_values(array_filter(array_map('strval', $v), static fn($x) => $x !== ''));
            return array_values(array_filter(explode(',', (string)$v), static fn($x) => $x !== ''));
        };

        return [
            'from'      => $from,
            'to'        => $to,
            'sbu'       => $sbuScope,
            // The active business unit. Not a filter the reader sets â€”
            // the session always has one, and every query is scoped by
            // it. "Cement shows cement" has to be structural, because
            // a comparison across units is not merely cluttered, it is
            // wrong: Anwar Cement's share against BSRM is meaningless.
            'unit'      => $unit,
            // Only count mentions we can link to a live post.
            //
            // The default is conditional on purpose. Once any verified
            // data exists, Evidence mode is ON â€” what a screen shows is
            // then, by default, what a sceptic could open. Before that
            // it would hide everything and leave a new install looking
            // broken, so it starts off and the demo banner explains
            // why. Either way the toggle is one click and the strip at
            // the top always says which mode you are in.
            'verified'  => isset($q['unverified'])
                ? (string)$q['unverified'] !== '1'
                : self::hasVerified($unit),
            // Set by the screens that report on us rather than on the
            // market. Not reader-settable: which brands a screen is
            // about is a property of the screen, not a filter.
            'own'       => false,
            'rivals'    => false,
            'platform'  => $arr($q['platform'] ?? null),
            'topic'     => $arr($q['topic'] ?? null),
            'intent'    => $arr($q['intent'] ?? null),
            'sentiment' => $arr($q['sentiment'] ?? null),
            'brand'     => array_map('intval', $arr($q['brand'] ?? null)),
            'days'      => max(1, (int)round((strtotime($to) - strtotime($from)) / 86400) + 1),
        ];
    }

    /**
     * Does THIS UNIT have any mention with a working permalink?
     *
     * Unit-aware, and that is the whole point. An earlier version
     * asked the question globally, so the moment one channel anywhere
     * in the group was linked, Evidence mode switched on for every
     * unit â€” and the three units with no linked channel yet went
     * completely blank. Every chart empty, with a toggle nobody would
     * think to look for.
     *
     * A default that empties the screen is a broken default. So the
     * question is asked per unit: Cement Sheet can be in Evidence mode
     * because it has real posts, while Polymer still shows its demo
     * rows with the banner until somebody links a channel for it.
     *
     * And it is a THRESHOLD, not a single row. One linked channel
     * yields a handful of verified mentions; switching the whole unit
     * into Evidence mode on the strength of that hides hundreds of
     * rows to show four, which reads as broken even though every
     * figure is defensible. Below the threshold the screens stay full
     * and say plainly that they include unverifiable items; above it,
     * there is enough real material for Evidence mode to be useful.
     */
    public const EVIDENCE_FLOOR = 25;

    public static function hasVerified(int $unit = 0): bool
    {
        static $cache = [];
        if (array_key_exists($unit, $cache)) return $cache[$unit];
        try {
            $sql  = "SELECT COUNT(*) FROM sl_mention m WHERE m.evidence='VERIFIED' AND m.url <> ''";
            $args = [];
            if ($unit > 0) {
                $sql .= " AND (m.sbu_id = ? OR EXISTS (
                            SELECT 1 FROM sl_brand_market bm
                              JOIN sl_market mk ON mk.id = bm.market_id
                             WHERE bm.brand_id = m.brand_id AND mk.sbu_id = ?))";
                $args = [$unit, $unit];
            }
            $cache[$unit] = (int)Db::one($sql, $args, 0) >= self::EVIDENCE_FLOOR;
        } catch (Throwable) {
            $cache[$unit] = false;
        }
        return $cache[$unit];
    }

    /** The window immediately before this one, same length. */
    public static function previous(array $f): array
    {
        $span = $f['days'];
        $p = $f;
        $p['to']   = date('Y-m-d', strtotime($f['from'] . ' -1 day'));
        $p['from'] = date('Y-m-d', strtotime($p['to'] . ' -' . ($span - 1) . ' day'));
        return $p;
    }

    /** @return array{0:string,1:array} SQL fragment and bound args, for an alias `m`. */
    private static function where(array $f, string $a = 'm'): array
    {
        $sql = " AND $a.said_at >= ? AND $a.said_at < (? + INTERVAL 1 DAY)";
        $args = [$f['from'], $f['to']];

        $in = static function (string $col, array $vals) use (&$sql, &$args): void {
            if (!$vals) return;
            $sql .= " AND $col IN (" . implode(',', array_fill(0, count($vals), '?')) . ')';
            foreach ($vals as $v) $args[] = $v;
        };
        $in("$a.platform",    $f['platform']);
        $in("$a.topic_code",  $f['topic']);
        $in("$a.intent_code", $f['intent']);
        $in("$a.sentiment",   $f['sentiment']);
        $in("$a.brand_id",    $f['brand']);

        // Evidence first: a mention with no working permalink cannot
        // be shown to a sceptic, so by default it is not counted.
        if (!empty($f['verified'])) {
            $sql .= " AND $a.evidence = 'VERIFIED' AND $a.url <> ''";
        }

        // Ours only, for the screens that are about us.
        //
        // Brand health says "whether sentiment about Anwar brands is
        // improving" and then counted every brand in the unit, so 85-95%
        // of its mentions were competitors: unit 2's net sentiment was
        // 627 Shah/Crown/Bashundhara mentions against 34 of our own, and
        // a bad week for Shah Cement read as a bad week for us. Share of
        // voice, Competitors and Trends are market-wide on purpose and
        // must not set this -- the market is the thing they measure.
        if (!empty($f['own'])) {
            $sql .= " AND EXISTS (SELECT 1 FROM sl_brand b3
                                   WHERE b3.id = $a.brand_id AND b3.kind = 'OWN')";
        }
        // The mirror of `own`: competitors only. The Mentions screen
        // shows the two piles side by side, and a side-by-side made by
        // two different mechanisms would eventually disagree with its
        // own totals; both halves go through this one WHERE.
        if (!empty($f['rivals'])) {
            $sql .= " AND EXISTS (SELECT 1 FROM sl_brand b4
                                   WHERE b4.id = $a.brand_id AND b4.kind = 'COMPETITOR')";
        }

        // The active unit. A competitor belongs to every unit whose
        // market it competes in -- Akij sells pipe, cement and steel --
        // so the scope goes through sl_brand_market rather than
        // trusting the denormalised sbu_id alone.
        $unit = (int)($f['unit'] ?? 0);
        if ($unit > 0) {
            $sql .= " AND ($a.sbu_id = ? OR EXISTS (
                            SELECT 1 FROM sl_brand_market bm
                              JOIN sl_market mk ON mk.id = bm.market_id
                             WHERE bm.brand_id = $a.brand_id AND mk.sbu_id = ?))";
            $args[] = $unit;
            $args[] = $unit;
        } elseif (!empty($f['sbu'])) {
            // No active unit (a token-authenticated API call): fall
            // back to the permission scope.
            $sql .= " AND ($a.brand_id IS NULL OR EXISTS (SELECT 1 FROM sl_brand b2 WHERE b2.id = $a.brand_id"
                  . " AND (b2.kind = 'COMPETITOR' OR b2.sbu_id IN (" . implode(',', array_map('intval', $f['sbu'])) . "))))";
        }
        return [$sql, $args];
    }

    /**
     * The active unit, for the screens that do not build a full filter.
     *
     * PERMISSION IS NOT SELECTION, and the Action screens had the two
     * confused. opportunities(), replyQueue(), the brief list and the
     * channel worklist were all scoped by `Auth::scope()` -- the units a
     * person MAY see -- and nothing else. Head office has an empty
     * scope, meaning "all four", so for the people who actually use the
     * slider those screens were byte-identical under every unit: the
     * Ispat reply queue held Polymer's pipe comments and the Cement
     * worklist listed every rebar channel in the register.
     *
     * Unit.php's own header states the distinction; these call sites
     * just never applied it. The permission scope is kept as well --
     * narrowing to a unit must not widen what somebody may read.
     */
    private static function activeUnit(): int
    {
        return class_exists('Unit') ? Unit::id() : 0;
    }

    /**
     * Limit a table carrying its own sbu_id to the active unit.
     *
     * sbu_id IS NULL means group-wide and belongs to every unit, the
     * same convention as sl_ai_audit and sl_ai_question.
     *
     * @return array{0:string,1:array}
     */
    private static function unitScope(string $a, int $unit): array
    {
        if ($unit <= 0) return ['', []];
        return [" AND ($a.sbu_id IS NULL OR $a.sbu_id = ?)", [$unit]];
    }

    /** Percentage change, null when the base is zero (not "+100%"). */
    public static function delta(?float $now, ?float $before): ?float
    {
        if ($before === null || $before == 0.0) return null;
        if ($now === null) return null;
        return round(100 * ($now - $before) / abs($before), 1);
    }

    /* ============================================================
       HEADLINES
       ============================================================ */

    /**
     * Us against the rest, under the current filter.
     *
     * Brand health answers "how are WE doing" and Competitors answers
     * "who owns the market"; every other screen showed a mixed pile
     * with no way to tell which side of it was us. One row, four
     * numbers, same WHERE as everything else on the page -- so the
     * split always agrees with the totals beside it.
     *
     * @return array{ours:int, rivals:int, ours_eng:int, rivals_eng:int, ours_pct:float}
     */
    public static function oursVsRivals(array $f): array
    {
        [$w, $a] = self::where($f);
        $r = Db::row(
            "SELECT SUM(b.kind='OWN')        AS ours,
                    SUM(b.kind='COMPETITOR') AS rivals,
                    SUM(IF(b.kind='OWN',        COALESCE(m.engagement,0), 0)) AS ours_eng,
                    SUM(IF(b.kind='COMPETITOR', COALESCE(m.engagement,0), 0)) AS rivals_eng
               FROM sl_mention m JOIN sl_brand b ON b.id = m.brand_id
              WHERE 1=1 $w", $a) ?: [];
        $ours   = (int)($r['ours'] ?? 0);
        $rivals = (int)($r['rivals'] ?? 0);
        return [
            'ours'       => $ours,
            'rivals'     => $rivals,
            'ours_eng'   => (int)($r['ours_eng'] ?? 0),
            'rivals_eng' => (int)($r['rivals_eng'] ?? 0),
            'ours_pct'   => ($ours + $rivals) > 0 ? round(100 * $ours / ($ours + $rivals), 1) : 0.0,
        ];
    }

    public static function headline(array $f): array
    {
        [$w, $a] = self::where($f);
        $r = Db::row(
            "SELECT COUNT(*) AS mentions,
                    SUM(m.sentiment='POS') AS pos,
                    SUM(m.sentiment='NEU') AS neu,
                    SUM(m.sentiment='NEG') AS neg,
                    SUM(COALESCE(m.engagement,0)) AS engagement,
                    SUM(COALESCE(m.est_reach,0))  AS reach,
                    COUNT(DISTINCT m.author_handle) AS authors,
                    SUM(m.is_seeded=1) AS seeded,
                    SUM(m.is_demo=1)   AS demo
               FROM sl_mention m WHERE 1=1 $w", $a) ?: [];

        $tot = max(1, (int)($r['mentions'] ?? 0));
        $r['pos_pct'] = round(100 * (int)($r['pos'] ?? 0) / $tot, 1);
        $r['neg_pct'] = round(100 * (int)($r['neg'] ?? 0) / $tot, 1);
        // NPS on the promoter/detractor convention: positive share
        // minus negative share, on a -100..+100 scale.
        $r['nps'] = round($r['pos_pct'] - $r['neg_pct'], 1);
        $r['daily_avg'] = round((int)($r['mentions'] ?? 0) / max(1, $f['days']), 1);
        return $r;
    }

    /** Mentions per day, for the volume line. */
    public static function daily(array $f, string $metric = 'mentions'): array
    {
        [$w, $a] = self::where($f);
        $col = match ($metric) {
            'engagement' => 'SUM(COALESCE(m.engagement,0))',
            'reach'      => 'SUM(COALESCE(m.est_reach,0))',
            default      => 'COUNT(*)',
        };
        $rows = Db::rows(
            "SELECT DATE(m.said_at) d, $col v,
                    SUM(m.sentiment='POS') pos, SUM(m.sentiment='NEU') neu, SUM(m.sentiment='NEG') neg
               FROM sl_mention m WHERE 1=1 $w
              GROUP BY DATE(m.said_at) ORDER BY d", $a);
        return self::padDays($rows, $f);
    }

    /**
     * Fill missing days with zeros.
     *
     * Without this a quiet week draws as a straight line between the
     * days either side of it, which reads as steady activity rather
     * than as no activity â€” the opposite of the truth.
     */
    private static function padDays(array $rows, array $f): array
    {
        $by = [];
        foreach ($rows as $r) $by[(string)$r['d']] = $r;
        $out = [];
        $d = strtotime($f['from']);
        $end = strtotime($f['to']);
        while ($d <= $end) {
            $k = date('Y-m-d', $d);
            $out[] = $by[$k] ?? ['d' => $k, 'v' => 0, 'pos' => 0, 'neu' => 0, 'neg' => 0];
            $d = strtotime('+1 day', $d);
        }
        return $out;
    }

    /* ============================================================
       BREAKDOWNS
       ============================================================ */

    public static function byPlatform(array $f): array
    {
        [$w, $a] = self::where($f);
        return Db::rows(
            "SELECT m.platform, p.name, COUNT(*) mentions,
                    SUM(m.sentiment='POS') pos, SUM(m.sentiment='NEU') neu, SUM(m.sentiment='NEG') neg,
                    SUM(COALESCE(m.engagement,0)) engagement
               FROM sl_mention m JOIN sl_platform p ON p.code = m.platform
              WHERE 1=1 $w GROUP BY m.platform, p.name ORDER BY mentions DESC", $a);
    }

    /** @param string $kind TOPIC or INTENT */
    public static function byTaxonomy(array $f, string $kind = 'TOPIC'): array
    {
        [$w, $a] = self::where($f);
        $col = $kind === 'INTENT' ? 'intent_code' : 'topic_code';
        return Db::rows(
            "SELECT t.code, t.name, COUNT(*) mentions,
                    SUM(m.sentiment='POS') pos, SUM(m.sentiment='NEU') neu, SUM(m.sentiment='NEG') neg,
                    SUM(COALESCE(m.engagement,0)) engagement
               FROM sl_mention m JOIN sl_topic t ON t.code = m.$col AND t.kind = ?
              WHERE 1=1 $w GROUP BY t.code, t.name ORDER BY mentions DESC",
            array_merge([$kind], $a));
    }

    /** Share of voice across brands, by mention volume. */
    public static function shareOfVoice(array $f): array
    {
        [$w, $a] = self::where($f);
        return Db::rows(
            "SELECT b.id, b.name, b.kind, b.slug, COUNT(*) mentions,
                    SUM(m.sentiment='POS') pos,
                    SUM(COALESCE(m.engagement,0)) engagement,
                    SUM(COALESCE(m.est_reach,0)) reach
               FROM sl_mention m JOIN sl_brand b ON b.id = m.brand_id
              WHERE 1=1 $w GROUP BY b.id, b.name, b.kind, b.slug
              ORDER BY mentions DESC", $a);
    }

    /** Share of voice per day per brand, for the multi-line chart. */
    public static function sovOverTime(array $f, int $topN = 7): array
    {
        [$w, $a] = self::where($f);
        $brands = array_slice(self::shareOfVoice($f), 0, $topN);
        if (!$brands) return ['labels' => [], 'series' => []];
        $ids = array_column($brands, 'id');

        $rows = Db::rows(
            "SELECT DATE(m.said_at) d, m.brand_id, COUNT(*) n
               FROM sl_mention m WHERE 1=1 $w
                AND m.brand_id IN (" . implode(',', array_map('intval', $ids)) . ")
              GROUP BY DATE(m.said_at), m.brand_id", $a);

        $totals = [];
        $by = [];
        foreach ($rows as $r) {
            $by[(int)$r['brand_id']][(string)$r['d']] = (int)$r['n'];
            $totals[(string)$r['d']] = ($totals[(string)$r['d']] ?? 0) + (int)$r['n'];
        }

        // Bucket the window into at most ~18 points.
        //
        // Seven brands plotted daily over ten weeks is 490 points of
        // noisy percentages, and it draws as spaghetti nobody can read
        // a trend out of. Share of voice is a slow-moving measure; the
        // day-to-day jitter is sampling noise, not signal. So long
        // windows are aggregated into weeks, which is the resolution
        // the number is actually meaningful at.
        $allDays = [];
        $d = strtotime($f['from']); $end = strtotime($f['to']);
        while ($d <= $end) { $allDays[] = date('Y-m-d', $d); $d = strtotime('+1 day', $d); }

        $bucketSize = (int)max(1, ceil(count($allDays) / 18));
        $buckets = array_chunk($allDays, $bucketSize);

        $labels = [];
        foreach ($buckets as $bk) {
            $labels[] = $bucketSize === 1
                ? date('M j', strtotime($bk[0]))
                : date('M j', strtotime($bk[0]));
        }

        $series = [];
        foreach ($brands as $i => $b) {
            $pts = [];
            foreach ($buckets as $bk) {
                $mine = 0; $all = 0;
                foreach ($bk as $k) {
                    $mine += $by[(int)$b['id']][$k] ?? 0;
                    $all  += $totals[$k] ?? 0;
                }
                // Null, not zero, when nobody in the market posted at
                // all â€” a 0% share of nothing is not a fact about us.
                $pts[] = $all > 0 ? round(100 * $mine / $all, 1) : null;
            }
            $series[] = [
                'name'   => $b['name'],
                'points' => $pts,
                'colour' => $b['kind'] === 'OWN' ? Chart::SERIES[0] : Chart::colour($i + 1),
            ];
        }
        return ['labels' => $labels, 'series' => $series, 'brands' => $brands,
                'bucket_days' => $bucketSize];
    }

    /* ============================================================
       COMMUNITY Â· INFLUENCERS Â· MEDIA
       ============================================================ */

    public static function communities(array $f, int $limit = 8): array
    {
        [$w, $a] = self::where($f);
        return Db::rows(
            "SELECT c.id, c.name, c.platform, c.members, c.url, COUNT(*) mentions,
                    SUM(COALESCE(m.engagement,0)) engagement,
                    COUNT(DISTINCT m.author_handle) authors,
                    SUM(m.sentiment='NEG') neg
               FROM sl_mention m JOIN sl_community c ON c.id = m.community_id
              WHERE 1=1 $w GROUP BY c.id, c.name, c.platform, c.members, c.url
              ORDER BY mentions DESC LIMIT " . max(1, $limit), $a);
    }

    public static function topVoices(array $f, int $limit = 10): array
    {
        [$w, $a] = self::where($f);
        return Db::rows(
            "SELECT m.author_handle, m.author, m.platform,
                    MAX(m.author_followers) followers,
                    COUNT(*) conversations,
                    SUM(COALESCE(m.engagement,0)) engagement,
                    SUM(m.sentiment='POS') pos, SUM(m.sentiment='NEG') neg,
                    -- the voice's latest mention, so the row can open
                    -- the place it was actually heard
                    SUBSTRING_INDEX(MAX(CONCAT(m.said_at, '~~', COALESCE(m.url,''))), '~~', -1) AS last_url
               FROM sl_mention m
              WHERE m.author_handle <> '' $w
              GROUP BY m.author_handle, m.author, m.platform
              ORDER BY conversations DESC, engagement DESC LIMIT " . max(1, $limit), $a);
    }

    /**
     * Press coverage is scoped to the unit, like everything else.
     *
     * A story is attached to the brand it is about, so the same walk
     * through sl_brand_market that `where()` does for a mention works
     * here -- a competitor belongs to every unit whose market it
     * competes in.
     *
     * This was missing. media(), mediaDaily() and the story list all
     * filtered on date alone, so the Media screen showed byte-identical
     * figures under all four units: Ispat's reader saw ACI's branded-
     * goods coverage and Cement's reader saw rebar. It took `$f`, which
     * carries the unit, and ignored it.
     *
     * Stories with brand_id NULL are kept. An untagged story is a gap in
     * tagging, not a story belonging to nobody, and dropping it would
     * quietly shrink the totals.
     *
     * @return array{0:string,1:array} [fragment, args] for alias `s`
     */
    private static function mediaWhere(array $f): array
    {
        $sql  = " AND s.published_at >= ? AND s.published_at < (? + INTERVAL 1 DAY)";
        $args = [$f['from'], $f['to']];

        $unit = (int)($f['unit'] ?? 0);
        if ($unit > 0) {
            $sql .= " AND (s.brand_id IS NOT NULL AND EXISTS (
                            SELECT 1 FROM sl_brand b2
                             WHERE b2.id = s.brand_id
                               AND (b2.sbu_id = ? OR EXISTS (
                                     SELECT 1 FROM sl_brand_market bm
                                       JOIN sl_market mk ON mk.id = bm.market_id
                                      WHERE bm.brand_id = b2.id AND mk.sbu_id = ?))))";
            $args[] = $unit;
            $args[] = $unit;
        }
        return [$sql, $args];
    }

    public static function media(array $f): array
    {
        [$w, $a] = self::mediaWhere($f);
        return Db::rows(
            "SELECT o.id, o.name, o.kind,
                    COUNT(*) stories,
                    SUM(s.sentiment='POS') pos, SUM(s.sentiment='NEU') neu, SUM(s.sentiment='NEG') neg
               FROM sl_media_story s JOIN sl_media_outlet o ON o.id = s.outlet_id
              WHERE 1=1 $w
              GROUP BY o.id, o.name, o.kind ORDER BY stories DESC", $a);
    }

    public static function mediaDaily(array $f): array
    {
        [$w, $a] = self::mediaWhere($f);
        return Db::rows(
            "SELECT DATE(s.published_at) d,
                    SUM(s.sentiment='POS') pos, SUM(s.sentiment='NEU') neu, SUM(s.sentiment='NEG') neg
               FROM sl_media_story s
              WHERE 1=1 $w
              GROUP BY DATE(s.published_at) ORDER BY d", $a);
    }

    /** The story list under the charts, scoped the same way. */
    public static function mediaStories(array $f, int $limit = 40): array
    {
        [$w, $a] = self::mediaWhere($f);
        return Db::rows(
            "SELECT s.*, o.name AS outlet, o.kind, b.name AS brand_name
               FROM sl_media_story s
               JOIN sl_media_outlet o ON o.id = s.outlet_id
               LEFT JOIN sl_brand b ON b.id = s.brand_id
              WHERE 1=1 $w
              ORDER BY s.published_at DESC LIMIT " . max(1, $limit), $a);
    }

    /* ============================================================
       TRENDS
       ============================================================ */

    public static function hashtags(array $f, int $limit = 10): array
    {
        [$w, $a] = self::where($f);
        $rows = Db::rows(
            "SELECT m.hashtags, m.sentiment FROM sl_mention m WHERE m.hashtags <> '' $w", $a);
        $tally = [];
        foreach ($rows as $r) {
            foreach (array_filter(array_map('trim', explode(',', (string)$r['hashtags']))) as $h) {
                $tally[$h] ??= ['tag' => $h, 'n' => 0, 'pos' => 0, 'neg' => 0];
                $tally[$h]['n']++;
                if ($r['sentiment'] === 'POS') $tally[$h]['pos']++;
                if ($r['sentiment'] === 'NEG') $tally[$h]['neg']++;
            }
        }
        usort($tally, static fn($x, $y) => $y['n'] <=> $x['n']);
        $total = array_sum(array_column($tally, 'n')) ?: 1;
        $out = [];
        foreach (array_slice($tally, 0, $limit) as $t) {
            $t['pct'] = round(100 * $t['n'] / $total, 1);
            $t['sentiment'] = $t['neg'] > $t['pos'] ? 'NEG' : ($t['pos'] > $t['n'] * 0.3 ? 'POS' : 'NEU');
            $out[] = $t;
        }
        return $out;
    }

    /** Word frequency over mention bodies, for the cloud. */
    public static function keywords(array $f, int $limit = 45): array
    {
        [$w, $a] = self::where($f);
        $rows = Db::rows("SELECT m.body, m.sentiment FROM sl_mention m WHERE 1=1 $w LIMIT 4000", $a);

        // English stop words plus the Bangla function words that
        // otherwise dominate any count of Bangladeshi comments.
        static $stop = [
            'the','and','for','are','but','not','you','all','can','her','was','one','our','out','has','have',
            'with','this','that','from','they','will','what','when','your','there','their','would','about',
            'which','been','into','than','them','some','more','very','just','like','also','only','please',
            'à¦à¦‡','à¦¸à§‡à¦‡','à¦•à¦°à§‡','à¦¹à¦¬à§‡','à¦¹à¦¯à¦¼','à¦†à¦°','à¦à¦°','à¦•à¦¿','à¦•à§€','à¦¨à¦¾','à¦¤à§‹','à¦†à¦®à¦¿','à¦†à¦®à¦¾à¦°','à¦†à¦ªà¦¨à¦¿','à¦†à¦ªà¦¨à¦¾à¦°','à¦¥à§‡à¦•à§‡',
            'à¦œà¦¨à§à¦¯','à¦¸à¦¾à¦¥à§‡','à¦•à¦°à¦¾','à¦¯à¦¾à¦¯à¦¼','à¦à¦¬à¦‚','à¦•à¦¿à¦¨à§à¦¤à§','à¦­à¦¾à¦‡','à¦à¦•à¦Ÿà¦¾','à¦à¦•à¦Ÿà¦¿','à¦…à¦¨à§‡à¦•','à¦•à§‹à¦¨','à¦•à§‹à¦¨à§‹','à¦¬à¦¾','à¦¯à§‡',
        ];

        $tally = [];
        foreach ($rows as $r) {
            $txt = mb_strtolower((string)$r['body']);
            $txt = preg_replace('/https?:\/\/\S+/u', ' ', $txt) ?? '';
            // \p{L} keeps Bangla together; a plain \w+ would shred it.
            preg_match_all('/[\p{L}\p{N}]{3,}/u', $txt, $m);
            foreach (array_unique($m[0] ?? []) as $word) {
                if (in_array($word, $stop, true)) continue;
                $tally[$word] ??= ['text' => $word, 'weight' => 0, 'pos' => 0, 'neg' => 0];
                $tally[$word]['weight']++;
                if ($r['sentiment'] === 'POS') $tally[$word]['pos']++;
                if ($r['sentiment'] === 'NEG') $tally[$word]['neg']++;
            }
        }
        usort($tally, static fn($x, $y) => $y['weight'] <=> $x['weight']);
        $out = [];
        foreach (array_slice($tally, 0, $limit) as $t) {
            $t['sentiment'] = $t['neg'] > $t['pos'] ? 'NEG' : ($t['pos'] > $t['neg'] ? 'POS' : 'NEU');
            $out[] = $t;
        }
        return $out;
    }

    /** Keyword sentiment split, for the stacked bar beside the cloud. */
    public static function keywordSentiment(array $f, int $limit = 6): array
    {
        $words = self::keywords($f, $limit);
        $out = [];
        foreach ($words as $wd) {
            $neu = max(0, (int)$wd['weight'] - (int)$wd['pos'] - (int)$wd['neg']);
            $out[] = [
                'label' => $wd['text'],
                'segments' => [
                    [(int)$wd['pos'], Chart::POS, 'Positive'],
                    [$neu,            Chart::NEU, 'Neutral'],
                    [(int)$wd['neg'], Chart::NEG, 'Negative'],
                ],
                'note' => Chart::n($wd['weight']),
                'weight' => (int)$wd['weight'],
                'neg_pct' => $wd['weight'] > 0 ? round(100 * (int)$wd['neg'] / (int)$wd['weight'], 1) : 0.0,
            ];
        }
        return $out;
    }

    /** Engagement spikes: one bubble per topic per day. */
    public static function spikes(array $f, int $topTopics = 5): array
    {
        [$w, $a] = self::where($f);
        $topics = array_slice(self::byTaxonomy($f, 'TOPIC'), 0, $topTopics);
        if (!$topics) return ['points' => [], 'labels' => [], 'series' => [], 'biggest' => null];
        $codes = array_column($topics, 'code');
        $index = array_flip($codes);

        $rows = Db::rows(
            "SELECT DATE(m.said_at) d, m.topic_code, SUM(COALESCE(m.engagement,0)) eng, COUNT(*) n
               FROM sl_mention m WHERE 1=1 $w
                AND m.topic_code IN (" . implode(',', array_fill(0, count($codes), '?')) . ")
              GROUP BY DATE(m.said_at), m.topic_code HAVING eng > 0", array_merge($a, $codes));

        $labels = []; $days = [];
        $d = strtotime($f['from']); $end = strtotime($f['to']);
        while ($d <= $end) { $days[] = date('Y-m-d', $d); $labels[] = date('M j', $d); $d = strtotime('+1 day', $d); }
        $pos = array_flip($days);
        $span = max(1, count($days) - 1);

        $points = []; $biggest = null;
        foreach ($rows as $r) {
            if (!isset($pos[(string)$r['d']])) continue;
            $name = $topics[$index[(string)$r['topic_code']]]['name'] ?? (string)$r['topic_code'];
            $points[] = [
                'x' => $pos[(string)$r['d']] / $span,
                'y' => (float)$r['eng'],
                'r' => (float)$r['n'],
                'series' => $index[(string)$r['topic_code']],
                'name' => $name . ' Â· ' . date('M j', strtotime((string)$r['d'])) . ' Â· '
                        . Chart::n($r['eng']) . ' engagement across ' . (int)$r['n'] . ' mention(s)',
            ];
            if ($biggest === null || (float)$r['eng'] > $biggest['eng']) {
                $biggest = ['topic' => $name, 'eng' => (float)$r['eng'], 'd' => (string)$r['d']];
            }
        }
        return ['points' => $points, 'labels' => $labels,
                'series' => array_column($topics, 'name'), 'biggest' => $biggest];
    }

    /* ============================================================
       CONTENT PERFORMANCE -- when the audience is awake
       ============================================================ */

    public static function heat(array $f): array
    {
        [$w, $a] = self::where($f);
        $rows = Db::rows(
            "SELECT WEEKDAY(m.said_at) wd, HOUR(m.said_at) hh, SUM(COALESCE(m.engagement,0)) eng, COUNT(*) n
               FROM sl_mention m WHERE 1=1 $w GROUP BY WEEKDAY(m.said_at), HOUR(m.said_at)", $a);

        $grid = array_fill(0, 7, array_fill(0, 24, 0));
        $byDay = array_fill(0, 7, 0);
        $peak = ['d' => null, 'h' => null, 'v' => 0];
        foreach ($rows as $r) {
            // MySQL WEEKDAY() is 0=Monday; the grid is 0=Sunday.
            $d = ((int)$r['wd'] + 1) % 7;
            $h = (int)$r['hh'];
            $v = (float)$r['eng'];
            $grid[$d][$h] = $v;
            $byDay[$d] += $v;
            if ($v > $peak['v']) $peak = ['d' => $d, 'h' => $h, 'v' => $v];
        }
        $names = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
        $full  = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
        $totAll = array_sum($byDay) ?: 1;
        $bestDay  = array_keys($byDay, max($byDay))[0] ?? 0;
        $worstDay = array_keys($byDay, min($byDay))[0] ?? 0;

        $hr = static fn(int $h): string => $h === 0 ? '12AM'
            : ($h < 12 ? $h . 'AM' : ($h === 12 ? '12PM' : ($h - 12) . 'PM'));

        // The sentence under the chart is DERIVED, not written.
        //
        // It used to be prose asserting that Thursday evening carried
        // this market and Friday morning was dead. That is true of
        // Bangladeshi construction in general, but it was hardcoded â€”
        // so when the data said Friday noon, the chart and the caption
        // beside it disagreed on screen. A caption that can contradict
        // its own chart is worse than no caption.
        $note = $peak['d'] === null
            ? 'Not enough engagement in this window to find a pattern.'
            : sprintf('Busiest window is %s around %s. %s is the strongest day at %d%% of the week\'s '
                    . 'engagement; %s is the quietest. Posting against that pattern is the cheapest reach there is.',
                $full[$peak['d']], $hr((int)$peak['h']), $full[$bestDay],
                (int)round(100 * $byDay[$bestDay] / $totAll), $full[$worstDay]);

        return [
            'grid' => $grid,
            'peak_label' => $peak['d'] === null ? 'â€”' : $names[$peak['d']] . ' ' . $hr((int)$peak['h']),
            'peak_value' => $peak['v'],
            'best_day' => $names[$bestDay],
            'best_day_pct' => round(100 * $byDay[$bestDay] / $totAll, 0),
            'note' => $note,
        ];
    }

    /* ============================================================
       BRAND HEALTH
       ============================================================ */

    public static function seededSplit(array $f): array
    {
        [$w, $a] = self::where($f);
        $r = Db::row("SELECT SUM(m.is_seeded=0) organic, SUM(m.is_seeded=1) seeded
                        FROM sl_mention m WHERE 1=1 $w", $a) ?: [];
        $o = (int)($r['organic'] ?? 0); $s = (int)($r['seeded'] ?? 0);
        return ['organic' => $o, 'seeded' => $s,
                'organic_pct' => ($o + $s) > 0 ? round(100 * $o / ($o + $s)) : 0];
    }

    public static function npsDaily(array $f): array
    {
        $rows = self::daily($f);
        $out = [];
        foreach ($rows as $r) {
            $t = (int)$r['pos'] + (int)$r['neu'] + (int)$r['neg'];
            $out[] = $t > 0 ? round(100 * ((int)$r['pos'] - (int)$r['neg']) / $t, 1) : null;
        }
        return $out;
    }

    /* ============================================================
       ACTION QUEUES
       ============================================================ */

    public static function opportunities(array $sbuScope = []): array
    {
        $sql = "SELECT o.*, b.name AS brand_name FROM sl_opportunity o
                LEFT JOIN sl_brand b ON b.id = o.brand_id WHERE 1=1";
        $args = [];
        if ($sbuScope) {
            $sql .= ' AND (o.sbu_id IS NULL OR o.sbu_id IN (' . implode(',', array_map('intval', $sbuScope)) . '))';
        }
        [$uw, $ua] = self::unitScope('o', self::activeUnit());
        $sql .= $uw;
        $args = array_merge($args, $ua);
        $rows = Db::rows($sql . ' ORDER BY FIELD(o.risk,"HIGH","MEDIUM","LOW"), o.created_at DESC', $args);
        $cols = ['NEEDS_ACTION' => [], 'ACTION_TAKEN' => [], 'COMPLETED' => []];
        foreach ($rows as $r) $cols[$r['status']][] = $r;
        return $cols;
    }

    public static function replyQueue(string $status = 'NEEDS_REPLY', array $sbuScope = []): array
    {
        $sql = "SELECT t.*, m.author, m.author_handle, m.author_followers, m.body, m.said_at,
                       m.platform, m.sentiment, m.url, m.lang, m.est_reach, m.engagement,
                       m.comments_n, m.shares_n, m.likes,
                       c.name AS community_name, b.name AS brand_name
                  FROM sl_reply_task t
                  LEFT JOIN sl_mention m   ON m.id = t.mention_id
                  LEFT JOIN sl_community c ON c.id = m.community_id
                  LEFT JOIN sl_brand b     ON b.id = t.brand_id
                 WHERE ";
        // OPEN = everything not finished. The approval step was retired
        // (a reply is written and submitted by the same person), but
        // rows that were parked NEEDS_APPROVAL before that must keep
        // appearing rather than vanish into a tab that no longer exists.
        $args = [];
        if ($status === 'OPEN') {
            $sql .= "t.status <> 'DONE'";
        } else {
            $sql .= "t.status = ?";
            $args[] = $status;
        }
        if ($sbuScope) {
            $sql .= ' AND (t.sbu_id IS NULL OR t.sbu_id IN (' . implode(',', array_map('intval', $sbuScope)) . '))';
        }
        [$uw, $ua] = self::unitScope('t', self::activeUnit());
        $sql .= $uw;
        $args = array_merge($args, $ua);
        return Db::rows($sql . ' ORDER BY FIELD(t.risk,"HIGH","MEDIUM","LOW"), m.said_at DESC', $args);
    }

    /* ============================================================
       MENTION LIST
       ============================================================ */

    public static function mentions(array $f, int $limit = 60, int $offset = 0): array
    {
        [$w, $a] = self::where($f);
        return Db::rows(
            "SELECT m.*, b.name AS brand_name, b.kind AS brand_kind, c.name AS community_name,
                    t.name AS topic_name, i.name AS intent_name
               FROM sl_mention m
               LEFT JOIN sl_brand b     ON b.id = m.brand_id
               LEFT JOIN sl_community c ON c.id = m.community_id
               LEFT JOIN sl_topic t     ON t.code = m.topic_code AND t.kind='TOPIC'
               LEFT JOIN sl_topic i     ON i.code = m.intent_code AND i.kind='INTENT'
              WHERE 1=1 $w ORDER BY m.said_at DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $a);
    }

    /** Is anything on screen demo data? Every page says so if it is. */
    public static function demoCount(array $f): int
    {
        [$w, $a] = self::where($f);
        return (int)Db::one("SELECT COUNT(*) FROM sl_mention m WHERE m.is_demo=1 $w", $a, 0);
    }
}
