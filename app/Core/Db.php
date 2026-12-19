<?php
declare(strict_types=1);

/**
 * Two connections, because there are two databases.
 *
 *   Db::pdo()  this portal's own -- read and write
 *   Db::mkt()  aop_mkt, the marketing app's -- READ ONLY, always
 *
 * Nothing in this portal writes to aop_mkt. That app has triggers
 * (sbu_bi_*, trg_activity_*) that stamp rows from session variables
 * this portal never sets, so a write from here would land in its
 * change history as an edit by nobody. Reads are safe and are all we
 * need: the five Facebook Pages' numbers and the staff logins.
 *
 * Both default to the same credentials because both databases sit on
 * the same MySQL instance on 192.168.100.33. MKT_DB_* in .env overrides
 * that if the marketing app ever moves.
 */
final class Db
{
    private static ?PDO $pdo = null;
    private static ?PDO $mkt = null;
    private static ?bool $mktOk = null;

    private const OPTS = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+06:00'",
    ];

    public static function pdo(): PDO
    {
        if (self::$pdo) return self::$pdo;
        self::$pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                Env::get('DB_HOST', '127.0.0.1'),
                Env::int('DB_PORT', 3306),
                Env::get('DB_NAME', 'anwar_social')),
            Env::get('DB_USER', 'root'),
            Env::get('DB_PASS', ''),
            self::OPTS
        );
        return self::$pdo;
    }

    /**
     * aop_mkt. Returns null rather than throwing when it is not
     * reachable -- the portal is useful without it (YouTube and every
     * competitor number come from elsewhere), it just cannot show our
     * own Facebook reach. Callers check for null and say so on screen.
     */
    public static function mkt(): ?PDO
    {
        if (self::$mktOk === false) return null;
        if (self::$mkt) return self::$mkt;
        try {
            self::$mkt = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                    Env::get('MKT_DB_HOST', Env::get('DB_HOST', '127.0.0.1')),
                    Env::int('MKT_DB_PORT', Env::int('DB_PORT', 3306)),
                    Env::get('MKT_DB_NAME', 'aop_mkt')),
                Env::get('MKT_DB_USER', Env::get('DB_USER', 'root')),
                Env::get('MKT_DB_PASS', Env::get('DB_PASS', '')),
                self::OPTS
            );
            self::$mktOk = true;
            return self::$mkt;
        } catch (Throwable $e) {
            self::$mktOk = false;
            error_log('Db::mkt unreachable: ' . $e->getMessage());
            return null;
        }
    }

    public static function mktReason(): string
    {
        if (self::mkt() !== null) return '';
        return 'The marketing database (aop_mkt) is not reachable from here, so our own '
             . 'Facebook reach cannot be shown. Competitor figures are unaffected. '
             . 'Check MKT_DB_* in .env -- the account must be able to read aop_mkt, and '
             . 'aop_mkt_root is localhost-only.';
    }

    /** Fetch one column, with a default -- saves a fetchColumn()/false dance. */
    public static function one(string $sql, array $args = [], $default = null)
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        $v = $st->fetchColumn();
        return $v === false ? $default : $v;
    }

    public static function rows(string $sql, array $args = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }

    public static function row(string $sql, array $args = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    public static function run(string $sql, array $args = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st->rowCount();
    }

    /** True when 001_schema.sql has been applied. Every screen checks. */
    public static function installed(): bool
    {
        try {
            return (bool)self::pdo()->query("SHOW TABLES LIKE 'sl_channel'")->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }
}
