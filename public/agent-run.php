<?php
declare(strict_types=1);

/*
 * The reply agent's doorbell.
 *
 * There is no scheduler in this container (docker-compose.yml says
 * why), so the office machine's hourly relay task rings this endpoint
 * instead -- the same arrangement YouTube collection already uses,
 * with the same API_TOKEN.
 *
 *   POST ?token=<API_TOKEN>
 *
 * It answers immediately and does the work in a detached process,
 * because one pass can spend minutes on engine calls and the caller
 * is a batch file that should not wait. The pass itself:
 *
 *   1. pull the last days' comments from the marketing app (bridge)
 *   2. run the reply agent over them
 *
 * Whether anything is POSTED to Facebook stays governed by
 * REPLY_AGENT_AUTOPOST in this portal's environment -- ringing the
 * doorbell of a portal with autopost off just refreshes the drafts.
 * Overlap is already impossible: the CLI holds storage/.reply-agent.lock.
 */

require __DIR__ . '/../app/bootstrap.php';

header('Content-Type: application/json');

$token = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? ''));
$expected = Env::get('API_TOKEN', '');
if ($expected === '' || !hash_equals($expected, $token)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not authorised.']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only.']);
    exit;
}
if (!ReplyAgent::ready()) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'database/020_reply_agent.sql has not been applied.']);
    exit;
}

$log = SL_ROOT . '/storage/logs/agent-run.log';
$cmd = sprintf(
    '(php %s/bin/mkt-bridge.php --pull --days=3 >> %s 2>&1; php %s/bin/reply-agent.php >> %s 2>&1) > /dev/null 2>&1 &',
    SL_ROOT, escapeshellarg($log), SL_ROOT, escapeshellarg($log));
exec($cmd);

echo json_encode([
    'ok'       => true,
    'started'  => true,
    'autopost' => ReplyAgent::enabled(),
    'queued'   => count(ReplyAgent::pending(500)),
    'note'     => 'Running detached; progress lands in storage/logs/agent-run.log.',
]);
