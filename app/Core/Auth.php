<?php
declare(strict_types=1);

/**
 * Signing in with the marketing app's own staff logins.
 *
 * No second user table. The marketing app keys a login on
 * (staff_id, sbu_id) -- the same staff number can exist in two units --
 * so this portal asks for the same three things and verifies the hash
 * out of aop_mkt.users. Nobody gets a new password to remember, and a
 * leaver who is switched off in the marketing app is switched off here
 * the moment they are, with no sync to forget.
 *
 * READ ONLY against aop_mkt. This portal does not update last_login_at
 * or write audit_logs there -- those are that app's records of its own
 * sessions, and a row in them that did not come from it would be a lie.
 * Sign-ins here are logged here.
 *
 * Scope: a user sees their own SBU, and head office (is_super_admin, or
 * a role the marketing app treats as national) sees all four. Competitor
 * data is group-wide and visible to everyone who can sign in.
 */
final class Auth
{
    private const MAX_TRIES  = 8;      // per staff_id per window
    private const WINDOW_MIN = 15;

    private static ?array $user = null;

    public static function boot(): void
    {
        if (!empty($_SESSION['sl_user_id'])) {
            self::$user = $_SESSION['sl_user'] ?? null;
        }
    }

    public static function user(): ?array   { return self::$user; }
    public static function id(): ?int       { return self::$user['id'] ?? null; }
    public static function check(): bool    { return self::$user !== null; }
    public static function isAdmin(): bool  { return !empty(self::$user['is_super_admin']); }

    /**
     * The SBU ids this user may look at. Empty array = all four.
     *
     * One login, every unit. The business asked for a single sign-in
     * from which all four units' reports are reachable by sliding, and
     * this is where that is decided.
     *
     * Deliberate and worth stating: this portal is read-only
     * competitive intelligence over brands the whole group competes
     * with, not a place where a unit's commercial data could leak to
     * another. Writes are still scoped — a unit user cannot retarget
     * another unit's channel, which Channels enforces separately.
     * Narrow it by returning the user's own sbu_id if that ever stops
     * being true.
     */
    public static function scope(): array
    {
        return [];
    }

    /** The unit this person belongs to, used as their landing unit. */
    public static function homeUnit(): int
    {
        return (int)(self::$user['sbu_id'] ?? 0);
    }

    public static function require(): void
    {
        if (!self::check()) {
            header('Location: login.php?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? '/'));
            exit;
        }
    }

    /** The four units, for the login form's picker. */
    public static function units(): array
    {
        $mkt = Db::mkt();
        if ($mkt === null) return [];
        try {
            return $mkt->query("SELECT id, name, short_name, accent FROM sbu
                                 WHERE status = 'ACTIVE' ORDER BY sort_order")->fetchAll();
        } catch (Throwable $e) {
            error_log('Auth::units: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Sign in with a staff ID and a password. Nothing else.
     *
     * The marketing app keys a login on (staff_id, sbu_id) and asks
     * which unit you are before it will let you in. This portal does
     * not: one person, one login, and the unit slider decides which
     * unit's report is on screen afterwards. Asking twice — once at the
     * door and again on every page — was the thing that made it feel
     * like four products instead of one.
     *
     * A staff number can exist in more than one unit in aop_mkt, so the
     * lookup takes every row for that id and accepts the first whose
     * password matches. Head-office accounts sort first, because theirs
     * is the row with the widest permissions and the one a person with
     * two rows actually means.
     *
     * @return array{ok:bool, error:string}
     */
    public static function login(string $staffId, string $password, int $sbuId = 0): array
    {
        $staffId = trim($staffId);
        if ($staffId === '' || $password === '') {
            return ['ok' => false, 'error' => 'Staff ID and password are both needed.'];
        }

        if (self::throttled($staffId)) {
            return ['ok' => false, 'error' => sprintf(
                'Too many attempts. Wait %d minutes and try again.', self::WINDOW_MIN)];
        }

        $mkt = Db::mkt();
        if ($mkt === null) {
            return ['ok' => false, 'error' =>
                'The marketing database holds the logins and is not reachable, so nobody '
              . 'can sign in. ' . Db::mktReason()];
        }

        try {
            $st = $mkt->prepare(
                "SELECT u.id, u.staff_id, u.full_name, u.password_hash, u.sbu_id,
                        u.is_super_admin, u.approval_status, u.status,
                        r.name AS role_name, d.is_national
                   FROM users u
                   LEFT JOIN roles     r ON r.id = u.role_id
                   LEFT JOIN divisions d ON d.id = u.division_id
                  WHERE u.staff_id = ?
                  ORDER BY u.is_super_admin DESC,
                           FIELD(u.status,'ACTIVE') DESC,
                           FIELD(u.approval_status,'APPROVED') DESC,
                           u.sbu_id
                  LIMIT 8");
            $st->execute([$staffId]);
            $rows = $st->fetchAll();
        } catch (Throwable $e) {
            error_log('Auth::login: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not reach the login records. Try again shortly.'];
        }

        // One message for every failure, deliberately. "No such staff
        // ID" and "wrong password" told apart is a way to find out
        // which staff numbers exist.
        $bad = ['ok' => false, 'error' => 'That staff ID and password do not match.'];

        $u = null;
        foreach ($rows as $row) {
            if (password_verify($password, (string)$row['password_hash'])) { $u = $row; break; }
        }

        if (!$u) { self::note($staffId, false); return $bad; }
        if (($u['status'] ?? '') !== 'ACTIVE') {
            self::note($staffId, false);
            return ['ok' => false, 'error' => 'That account is switched off in the marketing app.'];
        }
        if (($u['approval_status'] ?? '') !== 'APPROVED') {
            self::note($staffId, false);
            return ['ok' => false, 'error' => 'That account is still waiting for approval in the marketing app.'];
        }

        session_regenerate_id(true);
        unset($u['password_hash']);
        $_SESSION['sl_user_id'] = (int)$u['id'];
        $_SESSION['sl_user']    = $u;
        self::$user             = $u;
        self::note($staffId, true);

        return ['ok' => true, 'error' => ''];
    }

    public static function logout(): void
    {
        self::$user = null;
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    /* ---------- attempt throttling, in this portal's own database ---------- */

    private static function throttled(string $staffId): bool
    {
        try {
            $n = (int)Db::one(
                "SELECT COUNT(*) FROM sl_auth_attempt
                  WHERE staff_id = ? AND ok = 0 AND tried_at > (NOW() - INTERVAL ? MINUTE)",
                [$staffId, self::WINDOW_MIN], 0);
            return $n >= self::MAX_TRIES;
        } catch (Throwable) {
            // No table yet (schema not applied) -- do not lock everyone out.
            return false;
        }
    }

    private static function note(string $staffId, bool $ok): void
    {
        try {
            Db::run("INSERT INTO sl_auth_attempt (staff_id, ip, ok, tried_at) VALUES (?,?,?,NOW())",
                [$staffId, substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), $ok ? 1 : 0]);
            // keep the table small; it is a throttle, not a history
            if (random_int(1, 50) === 1) {
                Db::run("DELETE FROM sl_auth_attempt WHERE tried_at < (NOW() - INTERVAL 7 DAY)");
            }
        } catch (Throwable) {
            // never let logging stop a sign-in
        }
    }

    /** CSRF token for every form in public/. */
    public static function token(): string
    {
        if (empty($_SESSION['sl_csrf'])) {
            $_SESSION['sl_csrf'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['sl_csrf'];
    }

    public static function checkToken(?string $t): bool
    {
        return is_string($t) && !empty($_SESSION['sl_csrf'])
            && hash_equals((string)$_SESSION['sl_csrf'], $t);
    }
}
