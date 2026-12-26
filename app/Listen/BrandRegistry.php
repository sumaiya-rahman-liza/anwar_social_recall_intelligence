<?php
declare(strict_types=1);

/**
 * Brands, markets and channels -- the register everything else reads.
 *
 * The seed puts 52 brands and 208 channel rows in, almost all of them
 * UNRESOLVED. That is the point: the register is also the worklist, and
 * `gaps()` is what turns it into one.
 */
final class BrandRegistry
{
    public static function platforms(): array
    {
        return Db::rows("SELECT * FROM sl_platform ORDER BY sort_order");
    }

    public static function platform(string $code): ?array
    {
        return Db::row("SELECT * FROM sl_platform WHERE code = ?", [$code]);
    }

    /** @param int[] $sbuScope empty = all units */
    /**
     * Active markets.
     *
     * `$sbuScope` is the permission scope; `$unit` is the one being
     * looked at. A market belongs to exactly one unit, so passing the
     * unit is what makes the Share of voice market list -- and its
     * default selection -- follow the slider. Without it all 19 markets
     * were offered under every unit and the screen opened on the same
     * market whichever unit you were in.
     *
     * The unit is a parameter rather than read from the session here
     * because ShareOfVoice::rebuild() runs from the CLI, where there is
     * no session and every market has to be rebuilt.
     */
    public static function markets(array $sbuScope = [], int $unit = 0): array
    {
        $sql = "SELECT m.*, v.brands, v.brands_tracked, v.brands_blind, v.coverage_pct
                  FROM sl_market m
                  LEFT JOIN sl_v_coverage v ON v.market_id = m.id
                 WHERE m.status = 'ACTIVE'";
        $args = [];
        if ($sbuScope) {
            $sql .= ' AND m.sbu_id IN (' . implode(',', array_fill(0, count($sbuScope), '?')) . ')';
            $args = $sbuScope;
        }
        if ($unit > 0) {
            $sql .= ' AND m.sbu_id = ?';
            $args[] = $unit;
        }
        return Db::rows($sql . ' ORDER BY m.sort_order', $args);
    }

    public static function market(int $id): ?array
    {
        return Db::row("SELECT m.*, v.coverage_pct, v.brands, v.brands_tracked, v.brands_blind
                          FROM sl_market m
                          LEFT JOIN sl_v_coverage v ON v.market_id = m.id
                         WHERE m.id = ?", [$id]);
    }

    public static function brands(array $sbuScope = [], ?string $kind = null): array
    {
        $sql = "SELECT b.*,
                       (SELECT COUNT(*) FROM sl_channel c
                         WHERE c.brand_id = b.id AND c.access <> 'UNRESOLVED' AND c.status = 'ACTIVE') AS channels_live,
                       (SELECT GROUP_CONCAT(m.name ORDER BY m.sort_order SEPARATOR ', ')
                          FROM sl_brand_market bm JOIN sl_market m ON m.id = bm.market_id
                         WHERE bm.brand_id = b.id) AS markets
                  FROM sl_brand b
                 WHERE b.status = 'ACTIVE'";
        $args = [];
        if ($kind) { $sql .= ' AND b.kind = ?'; $args[] = $kind; }
        // Scope applies to OUR brands only. Competitors are group-wide:
        // BSRM is BSRM whichever unit is looking.
        if ($sbuScope) {
            $sql .= ' AND (b.kind = \'COMPETITOR\' OR b.sbu_id IN ('
                  . implode(',', array_fill(0, count($sbuScope), '?')) . '))';
            $args = array_merge($args, $sbuScope);
        }
        return Db::rows($sql . " ORDER BY b.kind, b.name", $args);
    }

    public static function brand(int $id): ?array
    {
        return Db::row("SELECT * FROM sl_brand WHERE id = ?", [$id]);
    }

    /**
     * What each brand is called IN THIS UNIT'S MARKETS, where the bare
     * name is ambiguous: [brand_id => 'Akij Cement'].
     *
     * "Akij" fights A1 Polymer, Anwar Cement and Anwar Ispat at once,
     * but through three different businesses -- and a screen that says
     * only "Akij" leaves the reader guessing which one a number is
     * about. Screens scoped to a unit pass the figure through this map
     * before printing a competitor's name. Brands whose plain name is
     * already unambiguous are simply absent.
     */
    /** Same map, keyed by the bare brand name -- for strings that
     *  arrive without an id, like a gap board's top rival. */
    public static function armsByName(int $sbuId): array
    {
        if ($sbuId <= 0) return [];
        $out = [];
        try {
            foreach (Db::rows(
                "SELECT DISTINCT b.name, bm.arm FROM sl_brand_market bm
                   JOIN sl_market mk ON mk.id = bm.market_id
                   JOIN sl_brand b   ON b.id = bm.brand_id
                  WHERE mk.sbu_id = ? AND bm.arm <> ''", [$sbuId]) as $r) {
                $out[(string)$r['name']] = (string)$r['arm'];
            }
        } catch (Throwable) {
        }
        return $out;
    }

    public static function arms(int $sbuId): array
    {
        if ($sbuId <= 0) return [];
        $out = [];
        try {
            foreach (Db::rows(
                "SELECT DISTINCT bm.brand_id, bm.arm
                   FROM sl_brand_market bm
                   JOIN sl_market mk ON mk.id = bm.market_id
                  WHERE mk.sbu_id = ? AND bm.arm <> ''", [$sbuId]) as $r) {
                $out[(int)$r['brand_id']] = (string)$r['arm'];
            }
        } catch (Throwable) {
            // Pre-015 schema: the bare names are all there is.
        }
        return $out;
    }

    public static function brandBySlug(string $slug): ?array
    {
        return Db::row("SELECT * FROM sl_brand WHERE slug = ?", [$slug]);
    }

    /** Brands fighting in one market, ours first. */
    public static function brandsInMarket(int $marketId): array
    {
        return Db::rows(
            "SELECT b.* FROM sl_brand b
               JOIN sl_brand_market bm ON bm.brand_id = b.id
              WHERE bm.market_id = ? AND b.status = 'ACTIVE'
              ORDER BY b.kind, b.name", [$marketId]);
    }

    public static function channels(?int $brandId = null, ?string $platform = null, ?string $access = null): array
    {
        $sql  = "SELECT * FROM sl_v_channel_now WHERE 1=1";
        $args = [];
        if ($brandId !== null) { $sql .= ' AND brand_id = ?'; $args[] = $brandId; }
        if ($platform !== null){ $sql .= ' AND platform = ?'; $args[] = $platform; }
        if ($access !== null)  { $sql .= ' AND access = ?';   $args[] = $access; }
        return Db::rows($sql . ' ORDER BY brand_kind, brand_name, platform', $args);
    }

    public static function channel(int $id): ?array
    {
        return Db::row("SELECT c.*, b.name AS brand_name, b.kind AS brand_kind, b.sbu_id
                          FROM sl_channel c JOIN sl_brand b ON b.id = c.brand_id
                         WHERE c.id = ?", [$id]);
    }

    /**
     * Point a channel at a real account.
     *
     * `verified` is set only when a person did it, never by the
     * resolver -- a name-matched YouTube channel is a guess until
     * somebody looks at it, and the UI shows the difference.
     */
    public static function setHandle(int $channelId, string $handle, string $externalId,
                                     string $url, string $access, bool $verified, ?int $userId = null): void
    {
        if (!in_array($access, ['OWNED', 'PUBLIC_API', 'MANUAL', 'UNRESOLVED'], true)) {
            throw new InvalidArgumentException('Unknown access kind.');
        }
        Db::run("UPDATE sl_channel
                    SET handle = ?, external_id = ?, url = ?, access = ?, verified = ?,
                        last_error = ''
                  WHERE id = ?",
            [trim($handle), trim($externalId), trim($url), $access, $verified ? 1 : 0, $channelId]);
        error_log(sprintf('channel %d set to %s/%s by user %s',
            $channelId, $access, $handle, $userId === null ? 'cli' : (string)$userId));
    }

    public static function clearHandle(int $channelId): void
    {
        Db::run("UPDATE sl_channel
                    SET handle = '', external_id = '', url = '', access = 'UNRESOLVED',
                        verified = 0, last_error = ''
                  WHERE id = ?", [$channelId]);
    }

    public static function noteSync(int $channelId, bool $ok, string $error = ''): void
    {
        Db::run("UPDATE sl_channel
                    SET last_sync_at = NOW(),
                        last_ok_at = IF(?, NOW(), last_ok_at),
                        last_error = ?
                  WHERE id = ?", [$ok ? 1 : 0, mb_substr($error, 0, 500), $channelId]);
    }

    /**
     * What we cannot see. This is the screen that stops the portal from
     * flattering itself: a market where we track 3 of 16 brands cannot
     * produce an honest share of voice, however good the chart looks.
     */
    public static function gaps(array $sbuScope = []): array
    {
        $sql = "SELECT b.id AS brand_id, b.name AS brand_name, b.kind, b.company, b.notes,
                       c.id AS channel_id, c.platform, c.access, c.handle,
                       p.rival_grade, p.access_note
                  FROM sl_brand b
                  JOIN sl_channel c  ON c.brand_id = b.id AND c.status = 'ACTIVE'
                  JOIN sl_platform p ON p.code = c.platform
                 WHERE b.status = 'ACTIVE' AND c.access = 'UNRESOLVED'";
        $args = [];
        if ($sbuScope) {
            $sql .= ' AND (b.kind = \'COMPETITOR\' OR b.sbu_id IN ('
                  . implode(',', array_fill(0, count($sbuScope), '?')) . '))';
            $args = $sbuScope;
        }
        return Db::rows($sql . " ORDER BY FIELD(p.rival_grade,'FULL','PARTIAL','NONE'), b.kind, b.name", $args);
    }

    /** Headline counts for the dashboard. */
    public static function summary(array $sbuScope = []): array
    {
        $scopeSql = '';
        $args = [];
        if ($sbuScope) {
            $scopeSql = ' AND (b.kind = \'COMPETITOR\' OR b.sbu_id IN ('
                      . implode(',', array_fill(0, count($sbuScope), '?')) . '))';
            $args = $sbuScope;
        }
        $row = Db::row(
            "SELECT
               COUNT(DISTINCT b.id) AS brands,
               COUNT(DISTINCT CASE WHEN b.kind = 'OWN' THEN b.id END) AS own_brands,
               COUNT(DISTINCT CASE WHEN b.kind = 'COMPETITOR' THEN b.id END) AS rival_brands,
               COUNT(DISTINCT CASE WHEN c.access = 'OWNED'      THEN c.id END) AS ch_owned,
               COUNT(DISTINCT CASE WHEN c.access = 'PUBLIC_API' THEN c.id END) AS ch_public,
               COUNT(DISTINCT CASE WHEN c.access = 'MANUAL'     THEN c.id END) AS ch_manual,
               COUNT(DISTINCT CASE WHEN c.access = 'UNRESOLVED' THEN c.id END) AS ch_blind
             FROM sl_brand b
             LEFT JOIN sl_channel c ON c.brand_id = b.id AND c.status = 'ACTIVE'
             WHERE b.status = 'ACTIVE'" . $scopeSql, $args);
        return $row ?: [];
    }
}
