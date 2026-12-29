<?php
declare(strict_types=1);

/*
 * The comment agent -- one screen for the whole conversation.
 *
 * Every public comment on our own Pages' posts is a card with a
 * traffic light:
 *
 *   RED    nobody has answered the commenter yet -- act now
 *   AMBER  an acknowledgment went out; the real answer is still owed
 *   GREEN  replied (by the agent or by a person) or handled
 *   GREY   spam and small talk, left alone on purpose
 *
 * A card opens into everything about that comment: the full text, the
 * intent and HOW the system writes for that intent, the reply that
 * went out and who wrote it -- and for open cards, the composer
 * itself: edit the engine's draft, save it, or Submit, which posts to
 * Facebook as the Page. The old Reply screen folded into this one;
 * reply.php now just redirects here.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$unit = Unit::id();
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;

$msg = ''; $tone = 'good';
$openTask = (int)($_GET['open'] ?? 0);

/* ============================================================
   ACTIONS · the composer posts back to this page
   ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'That form had gone stale. Nothing was saved.'; $tone = 'bad';
    } else {
        $id = (int)($_POST['id'] ?? 0);
        $do = (string)($_POST['do'] ?? '');
        $openTask = $id;

        if ($id && $do === 'save') {
            Db::run("UPDATE sl_reply_task SET draft = ?, draft_lang = ? WHERE id = ?",
                [(string)($_POST['draft'] ?? ''), (string)($_POST['lang'] ?? 'Bangla'), $id]);
            $msg = 'Draft saved. Nothing is posted until you press Submit.';
        } elseif ($id && $do === 'complete') {
            Db::run("UPDATE sl_reply_task SET status='DONE', done_at=NOW() WHERE id = ?", [$id]);
            $msg = 'Marked as handled.';
        } elseif ($do === 'mhandled' && (int)($_POST['mid'] ?? 0) > 0) {
            // A group mention: the reply happened on Facebook by hand,
            // because no machine may post into a group. The record here
            // just catches up with reality.
            Db::run("UPDATE sl_mention SET handled = 1 WHERE id = ?", [(int)$_POST['mid']]);
            $msg = 'Marked as handled — the card is green now.';
        } elseif ($id && $do === 'submit') {
            // Submit = post this reply to Facebook as the Page, now.
            // No approval step: the person writing the words is the
            // person sending them. The guardrails are the review.
            $draft = trim((string)($_POST['draft'] ?? ''));
            $lang  = (string)($_POST['lang'] ?? 'Bangla');
            Db::run("UPDATE sl_reply_task SET draft = ?, draft_lang = ? WHERE id = ?",
                [$draft, $lang, $id]);

            $row = Db::row(
                "SELECT t.id AS task_id, m.ext_id, m.url,
                        ch.external_id AS page_id, ch.handle AS page_name
                   FROM sl_reply_task t
                   JOIN sl_mention m  ON m.id = t.mention_id
                   JOIN sl_channel ch ON ch.brand_id = m.brand_id
                                     AND ch.platform = 'FACEBOOK' AND ch.access = 'OWNED'
                  WHERE t.id = ?", [$id]);

            if ($draft === '') {
                $msg = 'Write the reply first — Submit sends exactly what is in the box.'; $tone = 'bad';
            } elseif (!$row) {
                $msg = 'This task has no Facebook comment behind it, so there is nowhere to post. '
                     . 'Reply from the permalink and mark it handled.'; $tone = 'bad';
            } else {
                $ids   = ReplyAgent::commentCandidates($row);
                $token = ReplyAgent::pageToken(ReplyAgent::pageIdFor($row),
                    (string)$row['page_id'], (string)$row['page_name']);
                if (!$ids) {
                    $msg = 'The collected permalink carries no comment id, so the portal cannot aim '
                         . 'the reply. Open the live comment, reply there, and mark this handled.'; $tone = 'bad';
                } elseif ($token === null) {
                    $msg = 'No Page token for ' . e((string)$row['page_name'])
                         . '. Save one with bin/reply-agent.php --set-token, then Submit again.'; $tone = 'bad';
                } else {
                    $r = ['ok' => false, 'id' => '', 'error' => 'no id tried'];
                    foreach ($ids as $cid) {
                        $r = ReplyAgent::postReply($cid, $draft, $token);
                        if ($r['ok']) break;
                    }
                    if ($r['ok']) {
                        Db::run("UPDATE sl_reply_task
                                    SET status='DONE', done_at=NOW(), posted_reply_id = ?,
                                        posted_at=NOW(), post_error='', assigned_to = ?
                                  WHERE id = ?",
                            [$r['id'], mb_substr((string)(Auth::user()['full_name'] ?? 'portal'), 0, 120), $id]);
                        $msg = 'Posted to Facebook as ' . e((string)$row['page_name']) . '. The card is green now.';
                        $openTask = 0;
                    } else {
                        Db::run("UPDATE sl_reply_task SET post_error = ? WHERE id = ?",
                            [mb_substr($r['error'], 0, 500), $id]);
                        $msg = 'Facebook refused it: ' . e($r['error'])
                             . ' — the draft is saved; reply from the permalink if this persists.'; $tone = 'bad';
                    }
                }
            }
        }
    }
}

/* ============================================================
   FILTERS · all GET, so a view is a shareable URL
   ============================================================ */
$fCat   = in_array($_GET['cat']   ?? '', ['QUESTION', 'PRAISE', 'COMPLAINT', 'LEAD', 'SPAM', 'OTHER'], true) ? $_GET['cat'] : '';
$fLight = in_array($_GET['light'] ?? '', ['RED', 'AMBER', 'GREEN', 'GREY'], true) ? $_GET['light'] : '';
$fWho   = in_array($_GET['who']   ?? '', ['AGENT', 'PERSON'], true) ? $_GET['who'] : '';
$fBrand = (int)($_GET['brand'] ?? 0);
$fDays  = max(1, min(365, (int)($_GET['days'] ?? 30)));
$fQ     = trim((string)($_GET['q'] ?? ''));

$where = [
    "m.platform = 'FACEBOOK'",
    "m.is_demo = 0",
    "m.is_seeded = 0",
    "m.said_at >= (NOW() - INTERVAL ? DAY)",
    // Three provenances belong on this screen: comments on our own
    // Pages (bridge or linked post), and MANUAL rows -- what a team
    // member saw with their own eyes in a watched group and logged.
    "(m.source_kind = 'MANUAL'
       OR (ch.id IS NOT NULL AND (m.source_kind IN ('MKT_BRIDGE', 'TAGGED')
       OR EXISTS (SELECT 1 FROM sl_content ct2
                    JOIN sl_channel oc ON oc.id = ct2.channel_id
                                      AND oc.platform = 'FACEBOOK' AND oc.access = 'OWNED'
                   WHERE ct2.id = m.on_content))))",
];
$args = [$fDays];
if ($unit)   { $where[] = "(COALESCE(t.sbu_id, m.sbu_id) IS NULL OR COALESCE(t.sbu_id, m.sbu_id) = ?)"; $args[] = $unit; }
if ($fCat)   { $where[] = "COALESCE(t.category, m.tag) = ?"; $args[] = $fCat; }
if ($fBrand) { $where[] = "m.brand_id = ?";                  $args[] = $fBrand; }
if ($fQ !== '') { $where[] = "(m.body LIKE ? OR m.author LIKE ?)"; $args[] = "%$fQ%"; $args[] = "%$fQ%"; }
if ($fWho === 'AGENT') {
    // mode AUTO covers both installs' automatic replies: ones this
    // portal posted (assigned reply-agent) and ones the dup guard
    // recognised on Facebook after the office box posted them.
    $where[] = "t.posted_reply_id <> '' AND t.mode = 'AUTO'";
} elseif ($fWho === 'PERSON') {
    $where[] = "t.posted_reply_id <> '' AND t.assigned_to <> ''
                AND t.assigned_to NOT IN ('reply-agent', 'already-answered')";
}

$rows = Db::rows(
    "SELECT m.id AS mention_id, m.author, m.body, m.said_at, m.url, m.sentiment,
            m.tag, m.handled, m.brand_id, m.thread_json, m.thread_at, m.source_kind,
            b.name AS brand_name, c.name AS community_name,
            t.id AS task_id, t.category, t.risk, t.mode, t.status, t.draft, t.draft_lang,
            t.engine_code, t.posted_reply_id, t.posted_at, t.post_error, t.assigned_to
       FROM sl_mention m
       LEFT JOIN sl_channel ch ON ch.brand_id = m.brand_id
                              AND ch.platform = 'FACEBOOK' AND ch.access = 'OWNED'
       LEFT JOIN sl_brand b ON b.id = m.brand_id
       LEFT JOIN sl_community c ON c.id = m.community_id
       LEFT JOIN sl_reply_task t ON t.mention_id = m.id
      WHERE " . implode(' AND ', $where) . "
      ORDER BY m.said_at DESC
      LIMIT 300", $args);

/* ============================================================
   THE LIGHT · one verdict per comment
   ============================================================ */
$lightOf = static function (array $r): string {
    if ($r['task_id'] !== null) {
        if ((string)$r['status'] !== 'DONE') {
            return (string)$r['mode'] === 'HOLDING' ? 'AMBER' : 'RED';
        }
        return 'GREEN';                       // answered or marked handled
    }
    // A group mention a team member logged: no machine can answer in
    // a group, so it is RED until a person replies there and marks it.
    if ((string)($r['source_kind'] ?? '') === 'MANUAL') {
        return (int)$r['handled'] === 1 ? 'GREEN' : 'RED';
    }
    if ((int)$r['handled'] === 1) return 'GREEN';  // the team dealt with it elsewhere
    if (in_array((string)$r['tag'], ['QUESTION', 'PRAISE', 'COMPLAINT', 'LEAD'], true)) {
        return 'GREY';                        // actionable, but out of the agent's window
    }
    return 'GREY';                            // spam, small talk
};

/* The thread, decoded; and the follow-up that reopens a card: the
   latest visible reply that is NOT ours, arriving AFTER our reply.
   A customer who answers back is a new conversation turn -- a green
   card must not stay green over them. */
$threadOf = static function (array $r): array {
    $j = $r['thread_json'] ?? null;
    if (!is_string($j) || $j === '') return [];
    $t = json_decode($j, true);
    return is_array($t) ? $t : [];
};
$followUpOf = static function (array $r) use ($threadOf): ?array {
    if (empty($r['posted_at'])) return null;
    $last = null;
    foreach ($threadOf($r) as $c) {
        if (!empty($c['page']) || !empty($c['hidden'])) continue;
        if (strtotime((string)$c['at']) > strtotime((string)$r['posted_at'])) $last = $c;
    }
    return $last;
};

$groups = ['RED' => [], 'AMBER' => [], 'GREEN' => [], 'GREY' => []];
foreach ($rows as $r) {
    $light = $lightOf($r);
    $r['_followup'] = $followUpOf($r);
    if ($r['_followup'] && $light === 'GREEN' && $r['task_id'] !== null) $light = 'RED';
    $groups[$light][] = $r;
}

// RED and AMBER: the oldest unanswered person has waited longest -- first.
$byRiskThenAge = static fn($a, $b) =>
    [array_search((string)$a['risk'], ['HIGH', 'MEDIUM', 'LOW'], true), (string)$a['said_at']]
    <=> [array_search((string)$b['risk'], ['HIGH', 'MEDIUM', 'LOW'], true), (string)$b['said_at']];
usort($groups['RED'], $byRiskThenAge);
usort($groups['AMBER'], $byRiskThenAge);

// GREEN: the newest REPLY first, not the newest comment -- "last
// posted 4:39 PM" must be the first card under Replied.
usort($groups['GREEN'], static fn($a, $b) =>
    (string)($b['posted_at'] ?? '') <=> (string)($a['posted_at'] ?? ''));

/* ============================================================
   HEALTH · the agent itself
   ============================================================ */
$autopost = ReplyAgent::enabled();
$engines = array_values(array_filter(AiEngine::active(),
    static fn($e) => (string)$e['kind'] !== 'SERPAPI'));
$pages = Db::rows("SELECT external_id, handle FROM sl_channel
                    WHERE platform='FACEBOOK' AND access='OWNED'"
                . ($unit ? " AND (sbu_id IS NULL OR sbu_id = ?)" : "")
                . " ORDER BY handle", $unit ? [$unit] : []);
$tokenOk = 0;
foreach ($pages as $p) {
    if (ReplyAgent::pageToken((string)$p['external_id'], (string)$p['handle']) !== null) $tokenOk++;
}
$lastPosted = Db::one("SELECT MAX(posted_at) FROM sl_reply_task WHERE is_demo=0"
    . ($unit ? " AND (sbu_id IS NULL OR sbu_id = " . (int)$unit . ")" : ""));

$recipients = array_values(array_filter(array_map('trim', explode(',', Env::get('REPORT_TO', '')))));
$mailOk = Mailer::configured();
$alerts = Db::rows(
    "SELECT a.* FROM sl_alert a
      WHERE a.kind = 'REPLY_NEEDED'" . ($unit ? " AND (a.sbu_id IS NULL OR a.sbu_id = ?)" : "") . "
      ORDER BY a.fired_at DESC LIMIT 10", $unit ? [$unit] : []);
$unacked = 0;
foreach ($alerts as $a) if (empty($a['acked_at'])) $unacked++;

$ownBrands = Db::rows(
    "SELECT DISTINCT b.id, b.name FROM sl_brand b
       JOIN sl_channel c ON c.brand_id = b.id AND c.platform='FACEBOOK' AND c.access='OWNED'
      ORDER BY b.name");

/* ============================================================
   RENDERING HELPERS
   ============================================================ */
$COLOR = ['RED' => '#dc2626', 'AMBER' => '#d97706', 'GREEN' => '#16a34a', 'GREY' => '#9ca3af'];
$LABEL = ['RED' => 'Not replied — act now', 'AMBER' => 'Acknowledged — answer owed',
          'GREEN' => 'Replied / handled', 'GREY' => 'No action needed'];

$dot = static fn(string $l): string =>
    '<span style="display:inline-block;width:9px;height:9px;border-radius:50%;flex:none;'
    . 'background:' . $COLOR[$l] . '" title="' . e($LABEL[$l]) . '"></span>';

/* How the system writes, by intent -- shown on every card and in the
   legend, so the behaviour is never a mystery. */
$intentHow = [
    'QUESTION'  => 'Answered in full when the engine needs no fact it was not given. Otherwise an acknowledgment of the question goes out at once, and a person supplies the real answer.',
    'PRAISE'    => 'A warm, individual thank-you, written in the commenter\'s own language, posted automatically.',
    'COMPLAINT' => 'Critical, so it never closes on the machine\'s word: a tailored acknowledgment goes out at once, the team is alarmed, and a person writes and submits the real reply.',
    'LEAD'      => 'A buyer. The agent thanks them and routes to the inbox or dealer line — never a number in a public thread. That routing reply usually closes it; a person follows up with the dealer answer.',
    'SPAM'      => 'The one thing left unanswered, on purpose. Replying to spam feeds it.',
    'OTHER'     => 'Small talk gets a friendly acknowledgment, so no commenter is ignored.',
];

$repliedBy = static function (array $r): string {
    if ((string)$r['assigned_to'] === 'reply-agent') {
        $e = (string)($r['engine_code'] ?? '');
        return 'the agent' . ($e !== '' && $e !== 'none' ? ', drafted by ' . e($e) : '');
    }
    if ((string)$r['assigned_to'] === 'already-answered') return 'the Page, before the agent existed';
    if ((string)$r['assigned_to'] !== '') return e((string)$r['assigned_to']) . ', through this portal';
    return 'a person';
};

/* One comment card. Everything about the comment lives inside it. */
$card = static function (array $r, string $light) use ($COLOR, $LABEL, $dot, $bn, $intentHow, $repliedBy, $openTask, $threadOf): void {
    $intent = (string)($r['category'] ?: $r['tag'] ?: 'OTHER');
    $isOpen = $r['task_id'] !== null && (int)$r['task_id'] === $openTask;
    $thread = $threadOf($r);
    $fu = $r['_followup'] ?? null;
    ?>
    <details class="post" <?= $isOpen ? 'open' : '' ?> id="task-<?= (int)($r['task_id'] ?? 0) ?>"
             style="margin:0 0 8px;border-left:3px solid <?= $COLOR[$light] ?>;padding:10px 12px">
      <summary style="cursor:pointer;display:flex;gap:9px;align-items:center;list-style:none">
        <?= $dot($light) ?>
        <span style="min-width:0;flex:1">
          <strong style="font-size:12.5px"
                  title="Facebook stopped sharing most commenters' names with apps in 2018; the name shows whenever Facebook or the marketing app supplies it"
                  ><?= e((string)($r['author'] ?: 'A customer')) ?></strong>
          <span class="muted" style="font-size:12px"> — <?= e(mb_substr((string)$r['body'], 0, 72)) ?></span>
        </span>
        <span class="pill"><?= e($intent) ?></span>
        <?php if ($fu): ?><span class="pill pill--neg">follow-up</span><?php endif; ?>
        <?php if ($r['task_id'] !== null): ?><?= riskPill((string)$r['risk']) ?><?php endif; ?>
        <span class="muted" style="font-size:11px;flex:none"><?= e($bn($r['brand_id'] ?? 0, $r['brand_name'] ?? '—')) ?>
          · <?= !empty($r['posted_at'])
                ? 'replied ' . e(date('M j, g:i A', strtotime((string)$r['posted_at'])))
                : e(date('M j, g:i A', strtotime((string)$r['said_at']))) ?></span>
      </summary>

      <div style="margin:10px 0 0;padding-left:18px">
        <p class="post__body" style="margin:0"><?= e((string)$r['body']) ?></p>
        <?php
        // Facebook collapses reply threads: a link to the bare comment
        // shows it UNANSWERED even when our reply is live underneath.
        // When we hold the reply's id, link to the thread expanded --
        // comment and reply both on screen, no doubt possible.
        $fbLink = (string)($r['url'] ?? '');
        $hasReply = (string)($r['posted_reply_id'] ?? '') !== '';
        if ($fbLink !== '' && $hasReply && str_contains($fbLink, 'comment_id=')
            && !str_contains($fbLink, 'reply_comment_id=')) {
            $tail = (string)$r['posted_reply_id'];
            if (($p = strrpos($tail, '_')) !== false) $tail = substr($tail, $p + 1);
            $fbLink .= (str_contains($fbLink, '?') ? '&' : '?') . 'reply_comment_id=' . rawurlencode($tail);
        }
        ?>
        <?php if ($fbLink !== ''): ?>
          <p style="margin:5px 0 0;font-size:11.5px"><a href="<?= e($fbLink) ?>" target="_blank"
             rel="noopener"><?= $hasReply ? 'Open the comment and our reply on Facebook ↗'
                                          : 'Open this comment on Facebook ↗' ?></a></p>
        <?php endif; ?>

        <p class="muted" style="font-size:11.5px;margin:9px 0 0">
          <strong><?= e($intent) ?>:</strong> <?= e($intentHow[$intent] ?? $intentHow['OTHER']) ?>
        </p>

        <?php if ($thread): ?>
          <div style="margin:9px 0 0;padding:8px 10px;border:1px solid var(--line, #eee);border-radius:6px">
            <div class="muted" style="font-size:10.5px;text-transform:uppercase;letter-spacing:.05em;margin-bottom:5px">
              The conversation so far<?= $r['thread_at'] ? ' · as of ' . e(date('g:i A', strtotime((string)$r['thread_at']))) : '' ?>
            </div>
            <?php foreach ($thread as $c): ?>
              <div style="padding:4px 0;border-top:1px solid var(--line, #f3f3f3)">
                <span style="font-size:11.5px;font-weight:600"><?= e((string)($c['by'] ?: 'A customer')) ?></span>
                <?php if (!empty($c['page'])): ?><span class="pill pill--pos" style="font-size:9.5px">the Page</span><?php endif; ?>
                <?php if (!empty($c['hidden'])): ?><span class="pill pill--neg" style="font-size:9.5px"
                  title="Facebook hides this reply from the public">hidden by Facebook</span><?php endif; ?>
                <span class="muted" style="font-size:10.5px"> · <?= e(date('M j, g:i A', strtotime((string)$c['at']))) ?></span>
                <div style="font-size:12px;margin-top:1px"><?= e((string)$c['msg']) ?></div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if ($fu): ?>
          <?php notice('<strong>The commenter came back after our reply:</strong> “'
            . e(mb_substr((string)$fu['msg'], 0, 160)) . '” — this thread is open again; answer below.', 'warn'); ?>
        <?php endif; ?>

        <?php if ($light === 'GREEN'): ?>
          <div style="margin:9px 0 0;padding:8px 10px;background:rgba(22,163,74,.07);border-radius:6px">
            <?php if ((string)($r['posted_reply_id'] ?? '') !== ''): ?>
              <div style="font-size:12.5px"><?= $r['draft'] !== null && $r['draft'] !== ''
                  ? '“' . e((string)$r['draft']) . '”'
                  : '<span class="muted">The reply is live on Facebook (posted before this portal kept the words).</span>' ?></div>
              <div class="muted" style="font-size:11px;margin-top:4px">
                Replied by <?= $repliedBy($r) ?><?= $r['posted_at'] ? ' · ' . e(date('M j, g:i A', strtotime((string)$r['posted_at']))) : '' ?>
              </div>
            <?php elseif ($r['task_id'] !== null): ?>
              <div class="muted" style="font-size:12px">Marked handled in the queue — no reply was posted from here.</div>
            <?php elseif ((string)($r['source_kind'] ?? '') === 'MANUAL'): ?>
              <div class="muted" style="font-size:12px">Answered on Facebook by hand<?=
                $r['community_name'] ? ', in ' . e((string)$r['community_name']) : '' ?> — a person
                replied where the machine cannot, and marked it here.</div>
            <?php else: ?>
              <div class="muted" style="font-size:12px">Dealt with by the team in the marketing app.</div>
            <?php endif; ?>
          </div>

        <?php elseif ($light === 'GREY'): ?>
          <p class="muted" style="font-size:12px;margin:9px 0 0">
            <?= in_array((string)$r['tag'], ['QUESTION', 'PRAISE', 'COMPLAINT', 'LEAD'], true)
                ? 'This arrived already older than the agent\'s window, so it was never queued. Reply from the permalink if it still matters.'
                : 'The agent leaves these alone on purpose.' ?>
          </p>

        <?php elseif ($r['task_id'] === null): /* a logged group mention: hands only */ ?>
          <p class="muted" style="font-size:12px;margin:9px 0 0">
            <?= $r['community_name'] !== null && $r['community_name'] !== ''
                ? 'Seen in <strong>' . e((string)$r['community_name']) . '</strong> by a team member. '
                : 'Logged by a team member. ' ?>
            No machine may post inside a group — Facebook closed that door for everyone. Open it
            above, answer there yourself (or as the Page, where the group allows Pages), then:
          </p>
          <form method="post" style="margin:8px 0 0">
            <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
            <input type="hidden" name="do" value="mhandled">
            <input type="hidden" name="mid" value="<?= (int)$r['mention_id'] ?>">
            <button class="btn btn--dark">I replied on Facebook — mark as handled</button>
          </form>

        <?php else: /* RED or AMBER: the composer lives here */ ?>
          <?php if ($light === 'AMBER' && !empty($r['posted_at'])): ?>
            <p class="muted" style="font-size:11.5px;margin:9px 0 0">
              The acknowledgment went out <?= e(date('M j, g:i A', strtotime((string)$r['posted_at']))) ?> —
              the commenter has been acknowledged and is waiting for the real answer.
            </p>
          <?php elseif ((string)$r['post_error'] !== ''): ?>
            <?php notice('<strong>Posting failed:</strong> ' . e(mb_substr((string)$r['post_error'], 0, 160))
              . ' — nothing reached the commenter. Reply from the permalink above, then mark it handled.', 'bad'); ?>
          <?php endif; ?>

          <form method="post" style="margin:9px 0 0">
            <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
            <input type="hidden" name="id" value="<?= (int)$r['task_id'] ?>">
            <div class="field" style="margin:0 0 7px">
              <textarea name="draft" rows="3" style="font-size:12.5px"
                placeholder="Write the reply. The guardrails on the right are not advice — a careless answer about a structural product creates a warranty obligation."><?= e((string)($r['draft'] ?? '')) ?></textarea>
            </div>
            <?php if (!empty($r['engine_code']) && $r['engine_code'] !== 'none' && (string)($r['draft'] ?? '') !== ''): ?>
              <p class="muted" style="font-size:10.5px;margin:0 0 7px">The text above is <?= e((string)$r['engine_code']) ?>'s
                suggestion — unchecked. Edit it before submitting.</p>
            <?php endif; ?>
            <div class="toolbar" style="margin:0">
              <select name="lang" style="width:auto">
                <?php foreach (['Bangla', 'English', 'Banglish'] as $l): ?>
                  <option value="<?= $l ?>"<?= ($r['draft_lang'] ?? '') === $l ? ' selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
              </select>
              <span class="toolbar__sp"></span>
              <button class="btn btn--ghost" name="do" value="save">Save draft</button>
              <button class="btn btn--ghost" name="do" value="complete">Mark as handled</button>
              <button class="btn btn--dark" name="do" value="submit"
                      onclick="return confirm('Post this reply to Facebook as the Page?')">Submit — post to Facebook</button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </details>
    <?php
};

shell_head('Comment agent', 'agent.php', ['Action']);
?>

<h1>Comment agent</h1>
<p class="lede">
  Every public comment on our own Facebook Pages, one card each, one light each:
  <span style="color:#dc2626;font-weight:600">red</span> means nobody has answered yet,
  <span style="color:#d97706;font-weight:600">amber</span> means an acknowledgment went out and the
  real answer is owed, <span style="color:#16a34a;font-weight:600">green</span> means replied — by
  the agent or by a person — or handled. Open a red or amber card and the reply is written and
  submitted right there.
</p>

<?php notice($msg === '' ? '' : $msg, $tone); ?>

<div class="grid g4">
  <?php
  kpi('🔴 Not replied', num(count($groups['RED'])), '', 'nobody has answered these yet');
  kpi('🟡 Answer owed', num(count($groups['AMBER'])), '', 'acknowledged, a person finishes it');
  kpi('🟢 Replied / handled', num(count($groups['GREEN'])), '', 'by the agent, a person, or the team');
  kpi('Agent', $autopost ? '<span class="pill pill--pos">ON</span>' : '<span class="pill pill--neu">drafting only</span>',
      '', $tokenOk . '/' . count($pages) . ' Page tokens · ' . count($engines) . ' engines · last posted '
      . ($lastPosted ? date('M j, g:i A', strtotime((string)$lastPosted)) : 'never'));
  ?>
</div>

<div class="grid g2" style="margin-top:16px;align-items:start">

  <!-- the cards -->
  <div style="min-width:0">
    <form class="toolbar" method="get" style="flex-wrap:wrap;gap:8px">
      <select name="light" style="width:auto" data-autosubmit>
        <option value="">All lights</option>
        <option value="RED"<?= $fLight === 'RED' ? ' selected' : '' ?>>🔴 Not replied</option>
        <option value="AMBER"<?= $fLight === 'AMBER' ? ' selected' : '' ?>>🟡 Answer owed</option>
        <option value="GREEN"<?= $fLight === 'GREEN' ? ' selected' : '' ?>>🟢 Replied / handled</option>
        <option value="GREY"<?= $fLight === 'GREY' ? ' selected' : '' ?>>⚪ No action</option>
      </select>
      <select name="brand" style="width:auto" data-autosubmit>
        <option value="0">All Pages</option>
        <?php foreach ($ownBrands as $b): ?>
          <option value="<?= (int)$b['id'] ?>"<?= $fBrand === (int)$b['id'] ? ' selected' : '' ?>>
            <?= e($bn($b['id'], $b['name'])) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="cat" style="width:auto" data-autosubmit>
        <option value="">All intents</option>
        <?php foreach (['QUESTION' => 'Questions', 'PRAISE' => 'Praise', 'COMPLAINT' => 'Complaints',
                        'LEAD' => 'Buyers', 'SPAM' => 'Spam', 'OTHER' => 'Other'] as $v => $t): ?>
          <option value="<?= $v ?>"<?= $fCat === $v ? ' selected' : '' ?>><?= $t ?></option>
        <?php endforeach; ?>
      </select>
      <select name="who" style="width:auto" data-autosubmit>
        <option value="">Replied by anyone</option>
        <option value="AGENT"<?= $fWho === 'AGENT' ? ' selected' : '' ?>>🤖 Replied by the agent</option>
        <option value="PERSON"<?= $fWho === 'PERSON' ? ' selected' : '' ?>>👤 Replied by a person</option>
      </select>
      <select name="days" style="width:auto" data-autosubmit>
        <?php foreach ([7, 30, 90] as $d): ?>
          <option value="<?= $d ?>"<?= $fDays === $d ? ' selected' : '' ?>>Last <?= $d ?> days</option>
        <?php endforeach; ?>
      </select>
      <input type="search" name="q" value="<?= e($fQ) ?>" placeholder="Search text or author" style="width:160px">
      <button class="btn btn--ghost">Filter</button>
    </form>

    <?php if (!$rows): ?>
      <?php notice('<strong>No comments in this view.</strong> Widen the window or clear a filter. If the '
        . 'whole screen is empty, the hourly run has not brought comments in yet.', 'info'); ?>
    <?php endif; ?>

    <?php foreach (['RED', 'AMBER', 'GREEN'] as $light): ?>
      <?php if (($fLight === '' || $fLight === $light) && $groups[$light]): ?>
        <h3 style="font-size:12px;text-transform:uppercase;letter-spacing:.05em;margin:16px 0 8px;
                   color:<?= $COLOR[$light] ?>"><?= e($LABEL[$light]) ?> · <?= count($groups[$light]) ?></h3>
        <?php foreach ($groups[$light] as $r) $card($r, $light); ?>
      <?php endif; ?>
    <?php endforeach; ?>

    <?php if (($fLight === '' || $fLight === 'GREY') && $groups['GREY']): ?>
      <details style="margin-top:16px"<?= $fLight === 'GREY'
          || (!$groups['RED'] && !$groups['AMBER'] && !$groups['GREEN']) ? ' open' : '' ?>>
        <summary style="cursor:pointer;font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--ink-3)">
          ⚪ <?= e($LABEL['GREY']) ?> · <?= count($groups['GREY']) ?></summary>
        <div style="margin-top:8px">
          <?php foreach ($groups['GREY'] as $r) $card($r, 'GREY'); ?>
        </div>
      </details>
    <?php endif; ?>
  </div>

  <!-- the rules and the people -->
  <div>
    <div class="sidebox">
      <h3>How the system writes, by intent</h3>
      <div class="kvs">
        <?php foreach (['QUESTION', 'PRAISE', 'COMPLAINT', 'LEAD', 'SPAM'] as $i): ?>
          <div style="padding:6px 0;border-bottom:1px solid var(--line, #eee)">
            <span class="pill"><?= $i ?></span>
            <div class="muted" style="font-size:11.5px;margin-top:3px"><?= e($intentHow[$i]) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="sidebox">
      <h3>Reply guardrails</h3>
      <p class="muted" style="font-size:11.5px;margin:0 0 7px">The agent is bound by these in its
        prompt; a person submitting is bound by them in policy.</p>
      <ul class="rail">
        <?php foreach (ReplyAgent::GUARDRAILS as $g): ?><li><?= e($g) ?></li><?php endforeach; ?>
      </ul>
    </div>

    <div class="sidebox">
      <h3>Who gets notified</h3>
      <div class="kvs">
        <div class="kv"><span>Portal alarms</span>
          <span><?= $unacked ?> unacknowledged — <a href="alerts.php">open Alarms</a></span></div>
        <div class="kv"><span>Email</span>
          <span><?= $mailOk ? 'configured' : 'off — set SMTP_* and REPORT_TO' ?></span></div>
        <?php foreach ($recipients as $rc): ?>
          <div class="kv"><span>Recipient</span><span><?= e($rc) ?></span></div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<?php shell_foot();
