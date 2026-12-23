<?php
declare(strict_types=1);

/*
 * Reset portal login passwords, from the command line.
 *
 *   php bin/passwd.php --password='NewStrongPass' --staff=18949
 *   php bin/passwd.php --password='NewStrongPass' --staff=all
 *
 * WHY THIS EXISTS
 * ---------------
 * The entrypoint seeds the four unit logins ONCE, hashed from
 * DEMO_PASSWORD, and then never touches users again -- deliberately,
 * because overwriting on every boot would silently reset passwords
 * people had changed. The cost of that choice: changing DEMO_PASSWORD
 * in the environment changes nothing for an existing install, and the
 * default shipped password stays live on a public server until
 * somebody rotates it here.
 *
 * Passwords never travel through a browser form on this portal (there
 * is no change-password screen; the marketing app owns the accounts),
 * so the honest place to rotate them is the server shell -- a Dokploy
 * schedule's "run now", or the container terminal.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}

$password = (string)($opt['password'] ?? '');
$staff    = trim((string)($opt['staff'] ?? ''));

// --force exists because the owner, told the risk, chose a short
// memorable password anyway -- and it is their system. The default
// stays strict so the weak choice is always a deliberate one, made
// per run, never an accident of a hurried rotation.
if (mb_strlen($password) < 12 && !isset($opt['force'])) {
    fwrite(STDERR, "Refused: the new password must be at least 12 characters. "
                 . "A rotation to a weak password is not a rotation. "
                 . "If this is a deliberate owner decision, add --force.\n");
    exit(1);
}
if ($staff === '') {
    fwrite(STDERR, "Say who: --staff=18949[,18950] or --staff=all\n");
    exit(1);
}

$mkt = Db::mkt();
if ($mkt === null) {
    fwrite(STDERR, "The login database is not reachable: " . Db::mktReason() . "\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);

if (strtolower($staff) === 'all') {
    $st = $mkt->prepare("UPDATE users SET password_hash = ?");
    $st->execute([$hash]);
} else {
    $ids = array_filter(array_map('trim', explode(',', $staff)));
    $st = $mkt->prepare("UPDATE users SET password_hash = ?
                          WHERE staff_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $st->execute(array_merge([$hash], $ids));
}

$n = $st->rowCount();
echo date('H:i:s') . "  $n account(s) now carry the new password.\n";
if ($n === 0) {
    fwrite(STDERR, "No account matched. Check the staff id.\n");
    exit(1);
}
