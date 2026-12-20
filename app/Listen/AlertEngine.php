<?php
declare(strict_types=1);

/**
 * The alarm system.
 *
 * A dashboard that has to be opened to be useful gets opened twice and
 * then forgotten. This is the part that goes looking for you.
 *
 * EVERY ALERT CARRIES ITS EVIDENCE
 * --------------------------------
 * The first question anybody asks an alarm is "show me". So an alert
 * is not a sentence about a number -- it stores the sl_mention ids
 * that produced it, and the screen turns those into a list of links to
 * real posts. "Negative mentions are up 300%" is an argument;
 * "negative mentions are up 300%, here are the eleven posts" is a
 * briefing.
 *
 * Only VERIFIED mentions count. A row with no working permalink cannot
 * be shown to a sceptic, so it cannot raise an alarm either -- which
 * also means demo data never fires anything.
 *
 * COOLDOWNS ARE LOAD-BEARING
 * --------------------------
 * A condition that is true stays true. Without a cooldown the same
 * complaint spike alerts on every sync for three days, everyone learns
 * to ignore the alerts, and the system is worse than not having one.
 */
final class AlertEngine
{
    /** Below this many mentions in the baseline, a ratio means nothing. */
    private const MIN_BASELINE = 3;

    /**
     * Evaluate every active rule.
     *
     * @return array{checked:int, fired:int, skipped:int, alerts:array}
     */
    public static function run(?int $sbuId = null): array
    {
        $out = ['checked' => 0, 'fired' => 0, 'skipped' => 0, 'alerts' => []];
        if (!Db::installed()) return $out;

        try {
            $sql = "SELECT * FROM sl_alert_rule WHERE status='ACTIVE'";
            $args = [];
            if ($sbuId !== null) { $sql .= ' AND (sbu_id IS NULL OR sbu_id = ?)'; $args[] = $sbuId; }
            $rules = Db::rows($sql, $args);
        } catch (Throwable $e) {
            error_log('AlertEngine: ' . $e->getMessage());
            return $out;
        }

        // A rule with sbu_id NULL is evaluated once per unit, so Cement
        // can be alarming while Ispat is quiet.
        $units = $sbuId !== null ? [$sbuId] : self::units();

        foreach ($rules as $rule) {
            $targets = $rule['sbu_id'] !== null ? [(int)$rule['sbu_id']] : $units;
            foreach ($targets as $unit) {
                $out['checked']++;

                if (self::inCooldown($rule, $unit)) { $out['skipped']++; continue; }

                try {
                    $hit = match ((string)$rule['kind']) {
                        'NEGATIVE_SPIKE'   => self::negativeSpike($rule, $unit),
                        'COMPLAINT_VOLUME' => self::complaintVolume($rule, $unit),
                        'UNANSWERED_LEAD'  => self::unansweredLead($rule, $unit),
                        'COMPETITOR_SURGE' => self::competitorSurge($rule, $unit),
                        'SHARE_DROP'       => self::shareDrop($rule, $unit),
                        'CRISIS_KEYWORD'   => self::crisisKeyword($rule, $unit),
                        'SILENCE'          => self::silence($rule, $unit),
                        default            => null,
                    };
                } catch (Throwable $e) {
                    error_log('AlertEngine rule ' . $rule['id'] . ': ' . $e->getMessage());
                    $hit = null;
                }

                if ($hit === null) continue;

                self::fire($rule, $unit, $hit);
                $out['fired']++;
                $out['alerts'][] = $hit['title'];
            }
        }
        return $out;
    }

    private static function units(): array
    {
        $mkt = Db::mkt();
        if ($mkt !== null) {
            try {
                return array_map('intval', array_column(
                    $mkt->query("SELECT id FROM sbu WHERE status='ACTIVE' ORDER BY sort_order")->fetchAll(), 'id'));
            } catch (Throwable) { /* fall through */ }
        }
        return array_map('intval', array_column(
            Db::rows("SELECT DISTINCT sbu_id FROM sl_market WHERE sbu_id IS NOT NULL ORDER BY sbu_id"), 'sbu_id'));
    }

    private static function inCooldown(array $rule, int $unit): bool
    {
        $n = (int)Db::one(
            "SELECT COUNT(*) FROM sl_alert
              WHERE rule_id = ? AND (sbu_id <=> ?)
                AND fired_at > (NOW() - INTERVAL ? HOUR)",
            [(int)$rule['id'], $unit, (int)$rule['cooldown_hours']], 0);
        return $n > 0;
    }

    /** Verified mentions only, scoped to one unit. */
    private static function scopeSql(string $alias = 'm'): string
    {
        // A competitor mention belongs to every unit whose market that
        // brand competes in, so the scope goes through sl_brand_market
        // rather than trusting the denormalised column alone.
        return " AND $alias.evidence = 'VERIFIED'
                 AND ($alias.sbu_id = ? OR EXISTS (
                        SELECT 1 FROM sl_brand_market bm
                          JOIN sl_market mk ON mk.id = bm.market_id
                         WHERE bm.brand_id = $alias.brand_id AND mk.sbu_id = ?))";
    }

    /* ============================================================
       The rules
       ============================================================ */

    private static function negativeSpike(array $rule, int $unit): ?array
    {
        $w = (int)$rule['window_hours'];
        $scope = self::scopeSql();

        $now = (int)Db::one(
            "SELECT COUNT(*) FROM sl_mention m
              WHERE m.sentiment='NEG' AND m.said_at > (NOW() - INTERVAL ? HOUR) $scope",
            [$w, $unit, $unit], 0);

        // Baseline is the four windows before this one, averaged.
        $base = (float)Db::one(
            "SELECT COUNT(*) / 4 FROM sl_mention m
              WHERE m.sentiment='NEG'
                AND m.said_at <= (NOW() - INTERVAL ? HOUR)
                AND m.said_at >  (NOW() - INTERVAL ? HOUR) $scope",
            [$w, $w * 5, $unit, $unit], 0.0);

        if ($base < self::MIN_BASELINE || $now <= 0) return null;
        $ratio = $now / $base;
        if ($ratio < (float)$rule['threshold']) return null;

        $ids = self::ids("m.sentiment='NEG' AND m.said_at > (NOW() - INTERVAL $w HOUR)", $unit);

        return [
            'title' => sprintf('Negative mentions are %.1f× normal (%d in %dh)', $ratio, $now, $w),
            'body'  => sprintf('%d negative mentions in the last %d hours against a normal of %.1f. '
                             . 'Every one below is a live post you can open.', $now, $w, $base),
            'observed' => $now, 'expected' => round($base, 2), 'ids' => $ids, 'brand_id' => null,
        ];
    }

    private static function complaintVolume(array $rule, int $unit): ?array
    {
        $w = (int)$rule['window_hours'];
        $scope = self::scopeSql();
        $n = (int)Db::one(
            "SELECT COUNT(*) FROM sl_mention m
              WHERE m.intent_code='COMPLAINT' AND m.said_at > (NOW() - INTERVAL ? HOUR) $scope",
            [$w, $unit, $unit], 0);
        if ($n < (int)$rule['threshold']) return null;

        $ids = self::ids("m.intent_code='COMPLAINT' AND m.said_at > (NOW() - INTERVAL $w HOUR)", $unit);
        return [
            'title' => sprintf('%d complaints in the last %d hours', $n, $w),
            'body'  => 'Complaints above the threshold set for this unit. Each links to the post.',
            'observed' => $n, 'expected' => (float)$rule['threshold'], 'ids' => $ids, 'brand_id' => null,
        ];
    }

    private static function unansweredLead(array $rule, int $unit): ?array
    {
        $w = (int)$rule['window_hours'];
        $scope = self::scopeSql();
        // Buying intent, on OUR brands, that nobody has marked handled.
        $n = (int)Db::one(
            "SELECT COUNT(*) FROM sl_mention m
               JOIN sl_brand b ON b.id = m.brand_id AND b.kind='OWN'
              WHERE m.intent_code='LEAD' AND m.handled = 0
                AND m.said_at > (NOW() - INTERVAL ? HOUR) $scope",
            [$w, $unit, $unit], 0);
        if ($n < (int)$rule['threshold']) return null;

        $ids = self::ids("m.intent_code='LEAD' AND m.handled=0 AND m.said_at > (NOW() - INTERVAL $w HOUR)",
            $unit, " AND EXISTS (SELECT 1 FROM sl_brand b2 WHERE b2.id=m.brand_id AND b2.kind='OWN')");
        return [
            'title' => sprintf('%d people asked how to buy and nobody answered', $n),
            'body'  => sprintf('Public buying intent on our own brands in the last %d hours, still '
                             . 'unhandled. This is the most directly costly thing on the board.', $w),
            'observed' => $n, 'expected' => (float)$rule['threshold'], 'ids' => $ids, 'brand_id' => null,
        ];
    }

    private static function competitorSurge(array $rule, int $unit): ?array
    {
        $w = (int)$rule['window_hours'];
        $scope = self::scopeSql();

        $now = Db::rows(
            "SELECT m.brand_id, b.name, COUNT(*) n FROM sl_mention m
               JOIN sl_brand b ON b.id = m.brand_id AND b.kind='COMPETITOR'
              WHERE m.said_at > (NOW() - INTERVAL ? HOUR) $scope
              GROUP BY m.brand_id, b.name", [$w, $unit, $unit]);
        $was = Db::rows(
            "SELECT m.brand_id, COUNT(*) n FROM sl_mention m
               JOIN sl_brand b ON b.id = m.brand_id AND b.kind='COMPETITOR'
              WHERE m.said_at <= (NOW() - INTERVAL ? HOUR)
                AND m.said_at >  (NOW() - INTERVAL ? HOUR) $scope
              GROUP BY m.brand_id", [$w, $w * 2, $unit, $unit]);

        $totNow = max(1, array_sum(array_column($now, 'n')));
        $totWas = max(1, array_sum(array_column($was, 'n')));
        $wasBy = [];
        foreach ($was as $r) $wasBy[(int)$r['brand_id']] = (int)$r['n'];

        $worst = null;
        foreach ($now as $r) {
            $share  = 100 * (int)$r['n'] / $totNow;
            $before = 100 * ($wasBy[(int)$r['brand_id']] ?? 0) / $totWas;
            $gain   = $share - $before;
            if ($gain >= (float)$rule['threshold'] && ($worst === null || $gain > $worst['gain'])) {
                $worst = ['gain' => $gain, 'name' => $r['name'], 'id' => (int)$r['brand_id'],
                          'share' => $share, 'before' => $before];
            }
        }
        if ($worst === null) return null;

        $ids = self::ids("m.brand_id = " . (int)$worst['id'] . " AND m.said_at > (NOW() - INTERVAL $w HOUR)", $unit);
        return [
            'title' => sprintf('%s gained %.1f points of share of voice', $worst['name'], $worst['gain']),
            'body'  => sprintf('%s moved from %.1f%% to %.1f%% of this unit\'s conversation over the '
                             . 'last %d hours. The posts driving it are below.',
                             $worst['name'], $worst['before'], $worst['share'], $w),
            'observed' => round($worst['share'], 2), 'expected' => round($worst['before'], 2),
            'ids' => $ids, 'brand_id' => $worst['id'],
        ];
    }

    private static function shareDrop(array $rule, int $unit): ?array
    {
        $w = (int)$rule['window_hours'];
        $scope = self::scopeSql();

        $f = static fn(string $where, array $a): array => Db::row(
            "SELECT SUM(b.kind='OWN') ours, COUNT(*) total FROM sl_mention m
               JOIN sl_brand b ON b.id = m.brand_id
              WHERE $where $scope", $a) ?: ['ours' => 0, 'total' => 0];

        $now = $f("m.said_at > (NOW() - INTERVAL ? HOUR)", [$w, $unit, $unit]);
        $was = $f("m.said_at <= (NOW() - INTERVAL ? HOUR) AND m.said_at > (NOW() - INTERVAL ? HOUR)",
            [$w, $w * 2, $unit, $unit]);

        if ((int)$was['total'] < 10 || (int)$now['total'] < 5) return null;
        $nowPct = 100 * (int)$now['ours'] / max(1, (int)$now['total']);
        $wasPct = 100 * (int)$was['ours'] / max(1, (int)$was['total']);
        $drop = $wasPct - $nowPct;
        if ($drop < (float)$rule['threshold']) return null;

        $ids = self::ids("m.said_at > (NOW() - INTERVAL $w HOUR)", $unit,
            " AND EXISTS (SELECT 1 FROM sl_brand b3 WHERE b3.id=m.brand_id AND b3.kind='COMPETITOR')");
        return [
            'title' => sprintf('Our share of voice fell %.1f points', $drop),
            'body'  => sprintf('From %.1f%% to %.1f%% over %d hours. The competitor posts that '
                             . 'took the space are below.', $wasPct, $nowPct, $w),
            'observed' => round($nowPct, 2), 'expected' => round($wasPct, 2),
            'ids' => $ids, 'brand_id' => null,
        ];
    }

    private static function crisisKeyword(array $rule, int $unit): ?array
    {
        $term = trim((string)$rule['term']);
        if ($term === '') return null;
        $w = (int)$rule['window_hours'];
        $scope = self::scopeSql();

        $rows = Db::rows(
            "SELECT m.id FROM sl_mention m
              WHERE m.body LIKE ? AND m.said_at > (NOW() - INTERVAL ? HOUR) $scope
              LIMIT 50", ['%' . $term . '%', $w, $unit, $unit]);
        if (count($rows) < max(1, (int)$rule['threshold'])) return null;

        return [
            'title' => sprintf('"%s" appeared %d time(s)', $term, count($rows)),
            'body'  => 'A watched phrase showed up in public conversation.',
            'observed' => count($rows), 'expected' => (float)$rule['threshold'],
            'ids' => array_map('intval', array_column($rows, 'id')), 'brand_id' => null,
        ];
    }

    /**
     * A tracked channel that has stopped returning data.
     *
     * This is the rule that catches the portal lying by omission: a
     * dead token or a renamed channel shows up as a flat line, which
     * reads as "nothing happened" rather than "we stopped looking".
     */
    private static function silence(array $rule, int $unit): ?array
    {
        $hours = (int)$rule['threshold'] ?: 72;
        $rows = Db::rows(
            "SELECT c.id, c.platform, c.last_ok_at, c.last_error, b.name
               FROM sl_channel c
               JOIN sl_brand b ON b.id = c.brand_id
              WHERE c.status='ACTIVE' AND c.access <> 'UNRESOLVED'
                AND (c.last_ok_at IS NULL OR c.last_ok_at < (NOW() - INTERVAL ? HOUR))
                AND (b.sbu_id = ? OR EXISTS (
                      SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                       WHERE bm.brand_id = b.id AND mk.sbu_id = ?))
              LIMIT 20", [$hours, $unit, $unit]);
        if (!$rows) return null;

        $names = array_slice(array_map(static fn($r) => $r['name'] . ' (' . $r['platform'] . ')', $rows), 0, 6);
        return [
            'title' => sprintf('%d tracked channel(s) have returned nothing for %dh', count($rows), $hours),
            'body'  => 'A channel that stopped reporting looks identical to a channel with no activity. '
                     . 'Check these on the Channels screen: ' . implode(', ', $names)
                     . (count($rows) > 6 ? ', …' : '') . '.',
            'observed' => count($rows), 'expected' => 0.0, 'ids' => [], 'brand_id' => null,
        ];
    }

    /* ============================================================
       Evidence and writing
       ============================================================ */

    /** Mention ids behind an alert, newest and most engaged first. */
    private static function ids(string $where, int $unit, string $extra = '', int $limit = 40): array
    {
        $scope = self::scopeSql();
        $rows = Db::rows(
            "SELECT m.id FROM sl_mention m
              WHERE $where $scope $extra
              ORDER BY COALESCE(m.engagement,0) DESC, m.said_at DESC
              LIMIT " . max(1, $limit), [$unit, $unit]);
        return array_map('intval', array_column($rows, 'id'));
    }

    private static function fire(array $rule, int $unit, array $hit): void
    {
        Db::run(
            "INSERT INTO sl_alert (rule_id, sbu_id, brand_id, kind, severity, title, body,
                                   observed, expected, evidence_ids, evidence_n)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)",
            [(int)$rule['id'], $unit, $hit['brand_id'] ?? null, (string)$rule['kind'],
             (string)$rule['severity'], mb_substr((string)$hit['title'], 0, 300), $hit['body'] ?? null,
             $hit['observed'] ?? null, $hit['expected'] ?? null,
             json_encode($hit['ids'] ?? [], JSON_UNESCAPED_SLASHES), count($hit['ids'] ?? [])]);

        Db::run("UPDATE sl_alert_rule SET last_fired_at = NOW() WHERE id = ?", [(int)$rule['id']]);
    }

    /* ============================================================
       Reading
       ============================================================ */

    public static function open(?int $sbuId = null, int $limit = 50): array
    {
        $sql = "SELECT a.*, b.name AS brand_name FROM sl_alert a
                LEFT JOIN sl_brand b ON b.id = a.brand_id
                WHERE a.acked_at IS NULL";
        $args = [];
        if ($sbuId !== null) { $sql .= ' AND (a.sbu_id IS NULL OR a.sbu_id = ?)'; $args[] = $sbuId; }
        return Db::rows($sql . " ORDER BY FIELD(a.severity,'CRITICAL','WARNING','INFO'), a.fired_at DESC
                                LIMIT " . max(1, $limit), $args);
    }

    public static function countOpen(?int $sbuId = null): int
    {
        $sql = "SELECT COUNT(*) FROM sl_alert WHERE acked_at IS NULL";
        $args = [];
        if ($sbuId !== null) { $sql .= ' AND (sbu_id IS NULL OR sbu_id = ?)'; $args[] = $sbuId; }
        return (int)Db::one($sql, $args, 0);
    }

    /** The posts behind one alert -- the "show me". */
    public static function evidence(int $alertId): array
    {
        $raw = Db::one("SELECT evidence_ids FROM sl_alert WHERE id = ?", [$alertId]);
        $ids = is_string($raw) ? (array)json_decode($raw, true) : [];
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return [];
        return Db::rows(
            "SELECT m.*, b.name AS brand_name, b.kind AS brand_kind
               FROM sl_mention m LEFT JOIN sl_brand b ON b.id = m.brand_id
              WHERE m.id IN (" . implode(',', $ids) . ")
              ORDER BY COALESCE(m.engagement,0) DESC");
    }

    public static function ack(int $alertId, ?int $userId): void
    {
        Db::run("UPDATE sl_alert SET acked_at = NOW(), acked_by = ? WHERE id = ? AND acked_at IS NULL",
            [$userId, $alertId]);
    }
}
