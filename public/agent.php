<?php
declare(strict_types=1);

/*
 * The comment agent, on one screen.
 *
 * The ledger is COMMENT-driven, not task-driven: every public comment
 * on our own Pages' posts appears here, whatever became of it -- the
 * agent's reply, the human's submitted reply, the holding line, a
 * failure, "handled" by the team in the marketing app, or nothing at
 * all (spam is left alone on purpose). The Reply screen stays the
 * place a person WRITES; this is the place a person CHECKS.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$unit = Unit::id();
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;

/* ---------- filters, all GET so a view is a shareable URL ---------- */
$fCat   = in_array($_GET['cat']   ?? '', ['QUESTION', 'PRAISE', 'COMPLAINT', 'LEAD', 'SPAM', 'OTHER'], true) ? $_GET['cat'] : '';
$fBrand = (int)($_GET['brand'] ?? 0);
$fDays  = max(1, min(365, (int)($_GET['days'] ?? 30)));
$fQ     = trim((string)($_GET['q'] ?? ''));

$where = [
    "m.platform = 'FACEBOOK'",
    "m.is_demo = 0",
    "m.is_seeded = 0",
    "m.said_at >= (NOW() - INTERVAL ? DAY)",
    // Our own Pages' posts only -- the same structural scope the agent
    // itself obeys (bridge provenance, or a link to an owned post).
    "(m.source_kind = 'MKT_BRIDGE'
       OR EXISTS (SELECT 1 FROM sl_content ct2
                    JOIN sl_channel oc ON oc.id = ct2.channel_id
                                      AND oc.platform = 'FACEBOOK' AND oc.access = 'OWNED'
                   WHERE ct2.id = m.on_content))",
];
$args = [$fDays];
if ($unit)   { $where[] = "(COALESCE(t.sbu_id, m.sbu_id) IS NULL OR COALESCE(t.sbu_id, m.sbu_id) = ?)"; $args[] = $unit; }
if ($fCat)   { $where[] = "COALESCE(t.category, m.tag) = ?"; $args[] = $fCat; }
if ($fBrand) { $where[] = "m.brand_id = ?";                  $args[] = $fBrand; }
if ($fQ !== '') { $where[] = "(m.body LIKE ? OR m.author LIKE ?)"; $args[] = "%$fQ%"; $args[] = "%$fQ%"; }

$w = implode(' AND ', $where);

$rows = Db::rows(
    "SELECT m.id AS mention_id, m.author, m.body, m.said_at, m.url, m.sentiment,
            m.tag, m.handled, m.brand_id, b.name AS brand_name,
            t.id AS task_id, t.category, t.risk, t.mode, t.status, t.draft, t.draft_lang,
            t.engine_code, t.posted_reply_id, t.posted_at, t.post_error, t.assigned_to
       FROM sl_mention m
       JOIN sl_channel ch ON ch.brand_id = m.brand_id
                         AND ch.platform = 'FACEBOOK' AND ch.access = 'OWNED'
       LEFT JOIN sl_brand b ON b.id = m.brand_id
       LEFT JOIN sl_reply_task t ON t.mention_id = m.id
      WHERE $w
      ORDER BY m.said_at DESC
      LIMIT 300", $args);

/* ---------- the numbers over the same window and unit ---------- */
$sArgs = [$fDays];
$sUnit = '';
if ($unit) { $sUnit = " AND (COALESCE(t.sbu_id, m.sbu_id) IS NULL OR COALESCE(t.sbu_id, m.sbu_id) = ?)"; $sArgs[] = $unit; }
$stat = Db::row(
    "SELECT COUNT(*)                                                       AS comments,
            SUM(t.posted_reply_id <> '' AND t.mode = 'AUTO')               AS auto_done,
            SUM(t.mode = 'HOLDING' AND t.status <> 'DONE')                 AS holding_open,
            SUM(t.id IS NOT NULL AND t.status <> 'DONE' AND t.post_error = '' AND t.mode <> 'HOLDING') AS human_open,
            SUM(COALESCE(t.post_error, '') <> '')                          AS failed,
            SUM(m.handled = 1 AND t.id IS NULL)                            AS handled_elsewhere,
            MAX(t.posted_at)                                               AS last_posted
       FROM sl_mention m
       JOIN sl_channel ch ON ch.brand_id = m.brand_id
                         AND ch.platform = 'FACEBOOK' AND ch.access = 'OWNED'
       LEFT JOIN sl_reply_task t ON t.mention_id = m.id
      WHERE m.platform = 'FACEBOOK' AND m.is_demo = 0 AND m.is_seeded = 0
        AND m.said_at >= (NOW() - INTERVAL ? DAY)$sUnit", $sArgs) ?? [];

/* ---------- agent health ---------- */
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

/* ---------- who hears about held comments ---------- */
$recipients = array_values(array_filter(array_map('trim', explode(',', Env::get('REPORT_TO', '')))));
$mailOk = Mailer::configured();
$alerts = Db::rows(
    "SELECT a.*, b.name AS brand_name FROM sl_alert a
       LEFT JOIN sl_brand b ON b.id = a.brand_id
      WHERE a.kind = 'REPLY_NEEDED'" . ($unit ? " AND (a.sbu_id IS NULL OR a.sbu_id = ?)" : "") . "
      ORDER BY a.fired_at DESC LIMIT 12", $unit ? [$unit] : []);
$unacked = 0;
foreach ($alerts as $a) if (empty($a['acked_at'])) $unacked++;

$ownBrands = Db::rows(
    "SELECT DISTINCT b.id, b.name FROM sl_brand b
       JOIN sl_channel c ON c.brand_id = b.id AND c.platform='FACEBOOK' AND c.access='OWNED'
      ORDER BY b.name");

/* Three ledgers, not one. What needs a person is work; what was
   replied is record; the rest is context. Mixing them made replied
   comments read as "still my handling", which they are not. */
$needsTouch = []; $replied = []; $rest = [];
foreach ($rows as $r) {
    if ($r['task_id'] !== null && (string)$r['status'] !== 'DONE') {
        $needsTouch[] = $r;
    } elseif ((string)($r['posted_reply_id'] ?? '') !== '') {
        $replied[] = $r;
    } else {
        $rest[] = $r;
    }
}

/* One comment cell, same everywhere: the whole block opens Facebook. */
$commentCell = static function (array $r): string {
    $inner = '<strong>' . e((string)($r['author'] ?: 'No name')) . '</strong>'
           . '<div class="muted" style="font-size:12px">' . e(mb_substr((string)$r['body'], 0, 90)) . '</div>';
    if (empty($r['url'])) return $inner;
    return '<a href="' . e((string)$r['url']) . '" target="_blank" rel="noopener" '
         . 'style="color:inherit;text-decoration:none;display:block" title="Open this comment on Facebook">'
         . $inner . '<span style="font-size:11px;color:var(--accent, #0b4ea2)">open on Facebook ↗</span></a>';
};

/* Who answered: the agent by name of engine, or the person by name. */
$repliedBy = static function (array $r): string {
    if ((string)$r['assigned_to'] === 'reply-agent') {
        $e = (string)($r['engine_code'] ?? '');
        return '<span class="pill pill--pos">the agent</span>'
             . ($e !== '' && $e !== 'none'
                ? ' <span class="muted" style="font-size:10.5px">' . e($e) . '</span>' : '');
    }
    if ((string)$r['assigned_to'] === 'already-answered') {
        return '<span class="pill">the Page</span> <span class="muted" style="font-size:10.5px">before the agent existed</span>';
    }
    return '<span class="pill pill--pos">' . e((string)($r['assigned_to'] ?: 'a person')) . '</span>';
};

shell_head('Comment agent', 'agent.php', ['Action']);
?>

<h1>Comment agent</h1>
<p class="lede">
  Every public comment on our own Facebook Pages' posts, and what became of it: the agent's
  reply, a person's submitted reply, the holding line, or already handled by the team. What
  still needs words goes through the <a href="reply.php">Reply queue</a>.
</p>

<div class="grid g4">
  <?php
  kpi('Comments seen', num($stat['comments'] ?? 0), '',
      'on our own posts, last ' . $fDays . ' days');
  kpi('Replied', num((int)($stat['auto_done'] ?? 0)), '',
      'posted by the agent in full');
  kpi('Holding line sent', num($stat['holding_open'] ?? 0), '',
      'acknowledged publicly, a person owes the real answer');
  kpi('Handled elsewhere', num($stat['handled_elsewhere'] ?? 0), '',
      'dealt with by the team before the agent existed');
  ?>
</div>

<div class="grid g4" style="margin-top:12px">
  <div class="kpi">
    <div class="kpi__l">Autopost</div>
    <div class="kpi__v"><?= $autopost
        ? '<span class="pill pill--pos">ON</span>'
        : '<span class="pill pill--neu">OFF — drafting only</span>' ?></div>
    <div class="kpi__n">REPLY_AGENT_AUTOPOST in the environment</div>
  </div>
  <div class="kpi">
    <div class="kpi__l">Page tokens</div>
    <div class="kpi__v"><?= (int)$tokenOk ?> / <?= count($pages) ?></div>
    <div class="kpi__n"><?= $tokenOk === count($pages) ? 'every Page can be replied to'
        : 'a Page without a token falls to the human queue' ?></div>
  </div>
  <div class="kpi">
    <div class="kpi__l">Writing engines</div>
    <div class="kpi__v"><?= count($engines) ?></div>
    <div class="kpi__n"><?= $engines
        ? e(implode(', ', array_map(static fn($e) => (string)$e['code'], $engines)))
        : 'none awake — everything gets the holding line' ?></div>
  </div>
  <div class="kpi">
    <div class="kpi__l">Last posted</div>
    <div class="kpi__v" style="font-size:16px"><?= empty($stat['last_posted']) ? '—'
        : e(date('M j, g:i A', strtotime((string)$stat['last_posted']))) ?></div>
    <div class="kpi__n">runs hourly with the relay task</div>
  </div>
</div>

<div class="grid g2" style="margin-top:18px;align-items:start">

  <!-- the comments -->
  <div style="min-width:0">
    <form class="toolbar" method="get" style="flex-wrap:wrap;gap:8px">
      <select name="brand" style="width:auto" data-autosubmit>
        <option value="0">All Pages</option>
        <?php foreach ($ownBrands as $b): ?>
          <option value="<?= (int)$b['id'] ?>"<?= $fBrand === (int)$b['id'] ? ' selected' : '' ?>>
            <?= e($bn($b['id'], $b['name'])) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="cat" style="width:auto" data-autosubmit>
        <option value="">All types</option>
        <?php foreach (['QUESTION' => 'Questions', 'PRAISE' => 'Praise', 'COMPLAINT' => 'Complaints',
                        'LEAD' => 'Buyers', 'SPAM' => 'Spam', 'OTHER' => 'Other'] as $v => $t): ?>
          <option value="<?= $v ?>"<?= $fCat === $v ? ' selected' : '' ?>><?= $t ?></option>
        <?php endforeach; ?>
      </select>
      <select name="days" style="width:auto" data-autosubmit>
        <?php foreach ([7, 30, 90] as $d): ?>
          <option value="<?= $d ?>"<?= $fDays === $d ? ' selected' : '' ?>>Last <?= $d ?> days</option>
        <?php endforeach; ?>
      </select>
      <input type="search" name="q" value="<?= e($fQ) ?>" placeholder="Search text or author"
             style="width:170px">
      <button class="btn btn--ghost">Filter</button>
    </form>

    <?php if (!$rows): ?>
      <?php notice('<strong>Nothing matches.</strong> Widen the window or clear a filter. If the whole '
        . 'screen is empty, the hourly run has not brought comments in yet.', 'info'); ?>
    <?php else: ?>

    <!-- 1 · what is actually yours to do -->
    <h3 style="font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--ink-3);margin:14px 0 8px">
      Needs people touch · <?= count($needsTouch) ?></h3>
    <?php if (!$needsTouch): ?>
      <p class="muted" style="font-size:12px;margin:0 0 14px">Nothing is waiting on a person. The agent is keeping up.</p>
    <?php else: ?>
    <table class="tbl">
      <thead><tr>
        <th>Comment</th><th>Page</th><th>Type</th><th>Where it stands</th><th style="width:90px">When</th>
      </tr></thead>
      <tbody>
      <?php foreach ($needsTouch as $r): ?>
        <tr>
          <td style="max-width:260px"><?= $commentCell($r) ?></td>
          <td><?= e($bn($r['brand_id'] ?? 0, $r['brand_name'] ?? '—')) ?></td>
          <td>
            <span class="pill"><?= e((string)($r['category'] ?: $r['tag'] ?: '—')) ?></span>
            <?= riskPill((string)$r['risk']) ?>
          </td>
          <td style="max-width:280px">
            <?php if ((string)$r['post_error'] !== '' && (string)$r['posted_reply_id'] === ''): ?>
              <span class="pill pill--neg">posting failed</span>
              <div class="muted" style="font-size:11.5px"><?= e(mb_substr((string)$r['post_error'], 0, 90)) ?></div>
            <?php elseif ((string)$r['mode'] === 'HOLDING'): ?>
              <span class="pill pill--neu">holding sent</span>
              <div class="muted" style="font-size:11.5px">the commenter was acknowledged; the real answer is owed</div>
            <?php else: ?>
              <span class="pill">untouched</span>
            <?php endif; ?>
            <div style="font-size:11px"><a href="reply.php?id=<?= (int)$r['task_id'] ?>">write &amp; submit the reply</a></div>
          </td>
          <td class="muted" style="font-size:11.5px"><?= e(date('M j, g:i A', strtotime((string)$r['said_at']))) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>

    <!-- 2 · the record of what was answered, by machine or person -->
    <h3 style="font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--ink-3);margin:20px 0 8px">
      Replied · <?= count($replied) ?></h3>
    <?php if (!$replied): ?>
      <p class="muted" style="font-size:12px;margin:0 0 14px">No replies in this window yet.</p>
    <?php else: ?>
    <table class="tbl">
      <thead><tr>
        <th>Comment</th><th>Page</th><th>The reply</th><th>By</th><th style="width:90px">Posted</th>
      </tr></thead>
      <tbody>
      <?php foreach ($replied as $r): ?>
        <tr>
          <td style="max-width:240px"><?= $commentCell($r) ?></td>
          <td><?= e($bn($r['brand_id'] ?? 0, $r['brand_name'] ?? '—')) ?></td>
          <td style="max-width:260px" class="muted">
            <?= $r['draft'] !== null && $r['draft'] !== ''
                ? '“' . e(mb_substr((string)$r['draft'], 0, 110)) . '”'
                : '<span style="font-size:11.5px">the reply is on Facebook (posted before this portal kept the words)</span>' ?>
          </td>
          <td><?= $repliedBy($r) ?></td>
          <td class="muted" style="font-size:11.5px">
            <?= $r['posted_at'] ? e(date('M j, g:i A', strtotime((string)$r['posted_at']))) : '—' ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>

    <!-- 3 · context: handled elsewhere, spam, small talk. Open by
         default when it is all this unit has, so a quiet unit's page
         never reads as "no comments". -->
    <details style="margin-top:20px"<?= (!$needsTouch && !$replied && $rest) ? ' open' : '' ?>>
      <summary style="cursor:pointer;font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--ink-3)">
        Handled &amp; no action · <?= count($rest) ?></summary>
      <?php if ($rest): ?>
      <table class="tbl" style="margin-top:8px">
        <thead><tr>
          <th>Comment</th><th>Page</th><th>Type</th><th>Why nothing is owed</th><th style="width:90px">When</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rest as $r): ?>
          <tr>
            <td style="max-width:260px"><?= $commentCell($r) ?></td>
            <td><?= e($bn($r['brand_id'] ?? 0, $r['brand_name'] ?? '—')) ?></td>
            <td><span class="pill"><?= e((string)($r['category'] ?: $r['tag'] ?: '—')) ?></span></td>
            <td class="muted" style="font-size:11.5px">
              <?php if ($r['task_id'] !== null): ?>
                marked handled in the Reply queue
              <?php elseif ((int)$r['handled'] === 1): ?>
                dealt with by the team in the marketing app
              <?php elseif (in_array((string)$r['tag'], ['QUESTION', 'PRAISE', 'COMPLAINT', 'LEAD'], true)): ?>
                already older than the agent's window when it arrived
              <?php else: ?>
                the agent leaves spam and small talk alone
              <?php endif; ?>
            </td>
            <td class="muted" style="font-size:11.5px"><?= e(date('M j, g:i A', strtotime((string)$r['said_at']))) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </details>
    <?php endif; ?>
  </div>

  <!-- who hears about it -->
  <div>
    <div class="sidebox">
      <h3>Who gets notified</h3>
      <p class="muted" style="font-size:12px;margin:0 0 8px">
        When the agent holds a comment for a person it raises an alarm here, and emails the
        list below if mail is configured.
      </p>
      <div class="kvs">
        <div class="kv"><span>Portal alarms</span>
          <span><?= $unacked ?> unacknowledged — <a href="alerts.php">open Alarms</a></span></div>
        <div class="kv"><span>Email</span>
          <span><?= $mailOk ? 'configured' : 'off — set SMTP_* and REPORT_TO' ?></span></div>
        <?php if ($recipients): ?>
          <?php foreach ($recipients as $rc): ?>
            <div class="kv"><span>Recipient</span><span><?= e($rc) ?></span></div>
          <?php endforeach; ?>
        <?php elseif ($mailOk): ?>
          <div class="kv"><span>Recipient</span><span>none — set REPORT_TO</span></div>
        <?php endif; ?>
      </div>
    </div>

    <div class="sidebox">
      <h3>Latest held comments</h3>
      <?php if (!$alerts): ?>
        <p class="muted" style="font-size:12px;margin:0">No REPLY_NEEDED alarms yet.</p>
      <?php else: ?>
        <?php foreach ($alerts as $a): ?>
          <div style="padding:7px 0;border-bottom:1px solid var(--line, #eee)">
            <div style="font-size:12px"><?= e((string)$a['title']) ?></div>
            <div class="muted" style="font-size:11px">
              <?= e(date('M j, g:i A', strtotime((string)$a['fired_at']))) ?>
              · <?= empty($a['acked_at']) ? '<strong>unacknowledged</strong>' : 'acknowledged' ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="sidebox">
      <h3>The rule the agent follows</h3>
      <ul class="rail">
        <li>Questions and praise: answered in full only when the engine judges it safe under the
            <a href="reply.php">Reply guardrails</a>.</li>
        <li>Complaints and buyers: never answered in substance by the machine — holding line,
            alarm, then a person writes and <strong>submits</strong> the real reply.</li>
        <li>Spam and the rest: left alone.</li>
        <li>One reply per comment, ever; our own Pages' posts only. Before posting, the agent
            asks Facebook whether the Page already answered.</li>
      </ul>
    </div>
  </div>
</div>

<?php shell_foot();
