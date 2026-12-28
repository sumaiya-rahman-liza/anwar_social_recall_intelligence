<?php
declare(strict_types=1);

/*
 * The Reply screen folded into the Comment agent (agent.php): one
 * page now holds the ledger AND the composer, so a comment is read,
 * written to, and submitted in the same place. This stub only keeps
 * old links working -- a bookmarked reply.php?id=12 lands on the same
 * task, opened.
 */

require __DIR__ . '/../app/bootstrap.php';
Auth::require();

$id = (int)($_GET['id'] ?? 0);
header('Location: agent.php' . ($id ? '?open=' . $id : ''));
exit;
