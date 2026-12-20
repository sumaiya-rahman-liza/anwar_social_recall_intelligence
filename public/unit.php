<?php
declare(strict_types=1);

/*
 * Switch business unit, then go back where you were.
 *
 * Unit::set() refuses anything outside the signer's permitted scope,
 * so `?u=2` from a Cement-only account changes nothing and lands them
 * back on the same page -- an invalid switch is a no-op, not an error
 * page, because the slider should never be able to break a session.
 */

require __DIR__ . '/../app/bootstrap.php';
Auth::require();

Unit::set((int)($_GET['u'] ?? 0));

// Only ever bounce back inside this portal. An open redirect reached
// through a one-click link is exactly how a convincing phish is built.
$next = (string)($_GET['next'] ?? 'index.php');
$next = ltrim($next, '/');
if (!preg_match('~^[a-z0-9_.-]+\.php(\?[^\s]*)?$~i', $next)) $next = 'index.php';

header('Location: ' . $next);
exit;
