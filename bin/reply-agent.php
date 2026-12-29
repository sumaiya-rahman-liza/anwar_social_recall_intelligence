<?php
declare(strict_types=1);

/*
 * The Facebook reply agent, from the command line.
 *
 *   php bin/reply-agent.php                  one pass: triage, draft, post
 *   php bin/reply-agent.php --dry-run        show what WOULD happen, write nothing
 *   php bin/reply-agent.php --limit=5        at most 5 comments this pass
 *   php bin/reply-agent.php --days=3         only comments newer than 3 days
 *   php bin/reply-agent.php --status         config, tokens and queue at a glance
 *   php bin/reply-agent.php --set-token=<page_id> --token=<page_access_token>
 *                                            seal a Page token into sl_credential
 *
 * Posting happens only when REPLY_AGENT_AUTOPOST=true in the
 * environment. Without it this is a drafting assistant: the queue on
 * the Reply screen fills with AI drafts and nothing ships.
 *
 * No scheduler runs in the container, so wire this the same way the
 * other agents are wired -- a Dokploy scheduled task or host cron:
 *   docker exec <app> php /var/www/html/bin/reply-agent.php
 * Hourly is plenty; the collector it feeds from runs hourly too.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
$say = static fn(string $s) => print(date('H:i:s') . '  ' . $s . "\n");

if (!Db::installed()) { fwrite(STDERR, "Schema missing.\n"); exit(1); }
if (!ReplyAgent::ready()) {
    fwrite(STDERR, "Run database/020_reply_agent.sql first (a redeploy applies it too).\n");
    exit(1);
}

// ---------- save a Page token ----------
if (isset($opt['set-token'])) {
    $pageId = trim((string)$opt['set-token']);
    if ($pageId === '' || $pageId === '1') {
        fwrite(STDERR, "Usage: --set-token=<page_id or exact Page name> --token=<page_access_token>\n");
        exit(1);
    }
    $token = trim((string)($opt['token'] ?? ''));
    if ($token === '') {
        // Read from stdin so the token stays out of the shell history.
        fwrite(STDERR, "Paste the Page access token and press Enter: ");
        $token = trim((string)fgets(STDIN));
    }
    if ($token === '') { fwrite(STDERR, "No token given.\n"); exit(1); }
    ReplyAgent::saveToken($pageId, $token);
    $say("Token sealed for Page $pageId (sl_credential, label PAGE:$pageId).");
    $say('It must carry pages_manage_engagement for that Page, or posting will fail with (#200).');
    exit(0);
}

// ---------- repair stored comment links ----------
if (isset($opt['fix-links'])) {
    $d = max(1, (int)($opt['fix-links'] === true ? 30 : $opt['fix-links']));
    $r = ReplyAgent::fixLinks($d);
    $say(sprintf('%d link(s) checked against Graph, %d rewritten, %d unreachable (deleted comments keep their old link).',
        $r['checked'], $r['fixed'], $r['errors']));
    exit(0);
}

// ---------- status ----------
if (isset($opt['status'])) {
    $say('Autopost: ' . (ReplyAgent::enabled()
        ? 'ON — safe replies post themselves; the rest get the holding line'
        : 'OFF — drafting only (set REPLY_AGENT_AUTOPOST=true to switch on)'));

    $engines = array_filter(AiEngine::active(), static fn($e) => (string)$e['kind'] !== 'SERPAPI');
    $say('Engines awake: ' . ($engines
        ? implode(', ', array_map(static fn($e) => (string)$e['code'], $engines))
        : 'none — every comment would get the holding line'));

    foreach (Db::rows("SELECT external_id, handle FROM sl_channel
                        WHERE platform='FACEBOOK' AND access='OWNED' ORDER BY handle") as $c) {
        $say(sprintf('  %-40s %s', (string)$c['handle'],
            ReplyAgent::pageToken((string)$c['external_id'], (string)$c['handle']) !== null
                ? 'token on file' : 'NO TOKEN'));
    }

    $say('Untouched in queue: ' . count(ReplyAgent::pending(500)));
    exit(0);
}

$limit = max(1, (int)($opt['limit'] ?? Env::int('REPLY_AGENT_MAX_PER_RUN', 10)));
$days  = max(1, (int)($opt['days'] ?? Env::int('REPLY_AGENT_MAX_AGE_DAYS', 7)));

// ---------- dry run: look, touch nothing ----------
if (isset($opt['dry-run'])) {
    $rows = ReplyAgent::pending($limit);
    $say(count($rows) . ' comment(s) the agent would act on (window would also triage new ones):');
    foreach ($rows as $r) {
        $policy = in_array((string)$r['category'], ['QUESTION', 'PRAISE'], true)
            ? 'auto if the engine judges it safe, else holding line'
            : 'holding line + human queue, by rule';
        $say(sprintf('  [%s/%s] %s on %s: "%s" -> %s',
            (string)$r['category'], (string)$r['risk'], (string)$r['author'],
            (string)$r['page_name'], mb_substr((string)$r['body'], 0, 70), $policy));
    }
    $say('Nothing was written or posted.');
    exit(0);
}

// ---------- the pass ----------
// One lock, same pattern as sync/sweep: two overlapping passes could
// answer the same comment twice, and twice is the one unforgivable
// number here.
$lock = fopen(SL_ROOT . '/storage/.reply-agent.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    $say('Another pass is already running. Nothing to do.');
    exit(0);
}

$r = ReplyAgent::run($limit, null, $days);

if ($r['tagged']) $say(sprintf('%d post(s) found that tag our Pages.', $r['tagged']));
$say(sprintf('%d new task(s) from triage.', $r['triaged']));
if (ReplyAgent::enabled()) {
    $say(sprintf('%d replied in full, %d held with the holding line (a person follows up).',
        $r['auto'], $r['holding']));
    if ($r['already']) $say(sprintf('%d already answered on Facebook — left untouched.', $r['already']));
} else {
    $say(sprintf('%d draft(s) written into the Reply queue. Autopost is OFF; nothing was posted.',
        $r['drafted']));
}
$say(sprintf('%d conversation thread(s) refreshed from Facebook.', $r['threads']));
foreach ($r['errors'] as $e) $say('  ! ' . $e);

flock($lock, LOCK_UN);
exit($r['errors'] ? 1 : 0);
