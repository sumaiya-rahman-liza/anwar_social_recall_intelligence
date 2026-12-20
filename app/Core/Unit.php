<?php
declare(strict_types=1);

/**
 * The active business unit.
 *
 * One login, four units. After signing in you are always looking at
 * exactly one of them -- Polymer, Cement, Ispat or Cement Sheet -- and
 * the slider at the top of every screen moves between them.
 *
 * WHY AN ACTIVE UNIT AND NOT A FILTER
 * -----------------------------------
 * A filter is something you can forget to set. "Cement must show
 * cement" is not a preference, it is what makes the number correct:
 * Anwar Cement's share of voice against BSRM is meaningless, because
 * they do not sell the same thing. Making the unit part of the session
 * rather than a dropdown means every query is scoped whether or not
 * the reader remembered.
 *
 * WHAT A UNIT SEES
 * ----------------
 *   its own brands                       (sl_brand.sbu_id)
 *   every competitor in its markets      (sl_brand_market -> sl_market.sbu_id)
 *
 * A competitor can belong to more than one unit, and that is correct:
 * Akij sells pipe, cement and steel, so it appears for Polymer, Cement
 * and Ispat. The same company, fought in three different markets.
 *
 * PERMISSION IS SEPARATE FROM SELECTION
 * -------------------------------------
 * Auth::scope() says which units a person MAY see -- head office all
 * four, a unit user only theirs. Unit::id() says which they are
 * looking at NOW. `allowed()` is the intersection, and `set()` refuses
 * anything outside it, so the slider cannot be used to reach another
 * unit's data by editing the URL.
 */
final class Unit
{
    private const KEY = 'sl_active_unit';
    private static ?array $cache = null;

    /** All units, from the marketing app, with a fallback. */
    public static function all(): array
    {
        if (self::$cache !== null) return self::$cache;

        $rows = [];
        $mkt = Db::mkt();
        if ($mkt !== null) {
            try {
                $rows = $mkt->query("SELECT id, code, name, short_name, accent
                                       FROM sbu WHERE status='ACTIVE' ORDER BY sort_order")->fetchAll();
            } catch (Throwable $e) {
                error_log('Unit::all: ' . $e->getMessage());
            }
        }
        if (!$rows) {
            // The marketing database is the authority, but the portal
            // must still render without it.
            $rows = [
                ['id' => 1, 'code' => 'A1POLYMER', 'name' => 'A1 Polymer',         'short_name' => 'Polymer',      'accent' => '#2a78d6'],
                ['id' => 2, 'code' => 'ANCEMENT',  'name' => 'Anwar Cement',       'short_name' => 'Cement',       'accent' => '#eb6834'],
                ['id' => 3, 'code' => 'ANISPAT',   'name' => 'Anwar Ispat',        'short_name' => 'Ispat',        'accent' => '#1baf7a'],
                ['id' => 4, 'code' => 'ANSHEET',   'name' => 'Anwar Cement Sheet', 'short_name' => 'Cement Sheet', 'accent' => '#eda100'],
            ];
        }
        return self::$cache = $rows;
    }

    /** Units this person may look at, in display order. */
    public static function allowed(): array
    {
        $scope = Auth::scope();                 // empty = every unit
        $all = self::all();
        if (!$scope) return $all;
        return array_values(array_filter($all, static fn($u) => in_array((int)$u['id'], $scope, true)));
    }

    /** The unit currently being viewed. */
    public static function id(): int
    {
        $allowed = self::allowed();
        if (!$allowed) return 0;

        $ids = array_map('intval', array_column($allowed, 'id'));
        $cur = (int)($_SESSION[self::KEY] ?? 0);

        if (!in_array($cur, $ids, true)) {
            // Default to the signer's own unit where they have one,
            // otherwise the first they are allowed to see.
            $own = (int)(Auth::user()['sbu_id'] ?? 0);
            $cur = in_array($own, $ids, true) ? $own : $ids[0];
            $_SESSION[self::KEY] = $cur;
        }
        return $cur;
    }

    public static function current(): ?array
    {
        $id = self::id();
        foreach (self::all() as $u) if ((int)$u['id'] === $id) return $u;
        return null;
    }

    public static function name(): string
    {
        return (string)(self::current()['name'] ?? 'Anwar Group');
    }

    public static function accent(): string
    {
        return (string)(self::current()['accent'] ?? '#2a78d6');
    }

    /**
     * Switch units. Refuses anything outside the permitted scope, so
     * `?unit=2` from a Cement-only account changes nothing.
     */
    public static function set(int $id): bool
    {
        $ids = array_map('intval', array_column(self::allowed(), 'id'));
        if (!in_array($id, $ids, true)) return false;
        $_SESSION[self::KEY] = $id;
        return true;
    }

    /** Previous and next unit, for the slider arrows and keyboard. */
    public static function neighbours(): array
    {
        $allowed = self::allowed();
        $ids = array_map('intval', array_column($allowed, 'id'));
        $i = array_search(self::id(), $ids, true);
        if ($i === false || count($ids) < 2) return ['prev' => null, 'next' => null];
        return [
            'prev' => $ids[($i - 1 + count($ids)) % count($ids)],
            'next' => $ids[($i + 1) % count($ids)],
        ];
    }

    /**
     * SQL that limits a mention to the active unit.
     *
     * Returns [fragment, args] for an alias. The EXISTS clause is what
     * makes a competitor visible to every unit whose market it
     * competes in, rather than only the one its row happens to name.
     *
     * @return array{0:string,1:array}
     */
    public static function scopeSql(string $alias = 'm'): array
    {
        $id = self::id();
        if ($id <= 0) return ['', []];
        return [
            " AND ($alias.sbu_id = ? OR EXISTS (
                     SELECT 1 FROM sl_brand_market bm
                       JOIN sl_market mk ON mk.id = bm.market_id
                      WHERE bm.brand_id = $alias.brand_id AND mk.sbu_id = ?))",
            [$id, $id],
        ];
    }

    /** Brand ids this unit competes with, ours included. */
    public static function brandIds(): array
    {
        $id = self::id();
        if ($id <= 0) return [];
        $rows = Db::rows(
            "SELECT DISTINCT b.id FROM sl_brand b
               LEFT JOIN sl_brand_market bm ON bm.brand_id = b.id
               LEFT JOIN sl_market mk       ON mk.id = bm.market_id
              WHERE b.status='ACTIVE' AND (b.sbu_id = ? OR mk.sbu_id = ?)", [$id, $id]);
        return array_map('intval', array_column($rows, 'id'));
    }
}
