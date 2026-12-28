<?php
declare(strict_types=1);

/*
 * The comment agent, on one screen.
 *
 * Everything the agent does lives here: which comments came in, how
 * each was classified, what the agent posted back (the real reply or
 * the holding line), what failed, and who gets told. The Reply screen
 * stays the place a person WRITES; this is the place a person CHECKS.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$unit = Unit::id();
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;

/* ---------- filters, all GET so a view is a shareable URL ---------- */
$fCat   = in_array($_GET['cat']   ?? '', ['QUESTION', 'PRAISE', 'COMPLAINT', 'LEAD'], true) ? $_GET['cat'] : '';
$fMode  = in_array($_GET['mode']  ?? '', ['AUTO', 'HOLDING', 'HUMAN'], true) ? $_GET['mode'] : '';
$fState = in_array($_GET['state'] ?? '', ['OPEN', 'DONE', 'FAILED'], true) ? $_GET['state'] : '';
$fBrand = (int)($_GET['brand'] ?? 0);
$fDays  = max(1, min(365, (int)($_GET['days'] ?? 30)));
$fQ     = trim((string)($_GET['q'] ?? ''));

$where = ["t.is_demo = 0", "t.created_at >= (NOW() - INTERVAL ? DAY)"];
$args  = [$fDays];
if ($unit)   { $where[] = "(t.sbu_id IS NULL OR t.sbu_id = ?)"; $args[] = $unit; }
if ($fCat)   { $where[] = "t.category = ?";                     $args[] = $fCat; }
if ($fMode)  { $where[] = "t.mode = ?";                         $args[] = $fMode; }
if ($fBrand) { $where[] = "t.brand_id = ?";                     $args[] = $fBrand; }
if ($fState === 'OPEN')   $where[] = "t.status <> 'DONE' AND t.post_error = ''";
if ($fState === 'DONE')   $where[] = "t.status = 'DONE'";
if ($fState === 'FAILED') $where[] = "t.post_error <> ''";
if ($fQ !== '') { $where[] = "(m.body LIKE ? OR m.author LIKE ?)"; $args[] = "%$fQ%"; $args[] = "%$fQ%"; }

$w = implode(' AND ', $where);

$rows = Db::rows(
    "SELECT t.id, t.category, t.risk, t.mode, t.status, t.draft, t.draft_lang, t.engine_code,
            t.posted_reply_id, t.posted_at, t.post_error, t.created_at, t.brand_id,
            m.author, m.body, m.said_at, m.url, m.sentiment,
            b.name AS brand_name
       FROM sl_reply_task t
       JOIN sl_mention m ON m.id = t.mention_id
       LEFT JOIN sl_brand b ON b.id = t.brand_id
      WHERE $w
      ORDER BY COALESCE(t.posted_at, t.created_at) DESC
      LIMIT 200", $args);

/* ---------- the numbers over the same window and unit ---------- */
$sArgs = [$fDays];
$sUnit = '';
if ($unit) { $sUnit = " AND (t.sbu_id IS NULL OR t.sbu_id = ?)"; $sArgs[] = $unit; }
$stat = Db::row(
    "SELECT SUM(t.mode='AUTO' AND t.status='DONE')          AS auto_done,
            SUM(t.mode='HOLDING' AND t.status<>'DONE')      AS holding_open,
            SUM(t.mode='HUMAN'   AND t.status<>'DONE' AND t.post_error='') AS human_open,
            SUM(t.post_error<>'')                           AS failed,
            MAX(t.posted_at)                                AS last_posted
       FROM sl_reply_task t
      WHERE t.is_demo = 0 AND t.created_at >= (NOW() - INTERVAL ? DAY)$sUnit", $sArgs) ?? [];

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

$modePill = static function (array $r): string {
    if ($r['post_error'] !== '') return '<span class="pill pill--neg">failed</span>';
    return match ((string)$r['mode']) {
        'AUTO'    => '<span class="pill pill--pos">auto replied</span>',
        'HOLDING' => '<span class="pill pill--neu">holding sent</span>',
        default   => '<span class="pill">awaiting person</span>',
    };
};

shell_head('Comment agent', 'agent.php', ['Action']);
?>

<h1>Comment agent</h1>
<p class="lede">
  Every public comment on our own Facebook Pages, and what the agent did about it. Safe
  questions and praise are answered in full; complaints and buyers get the holding line and a
  person follows up from the <a href="reply.php">Reply queue</a>.
</p>

<div class="grid g4">
  <?php
  kpi('Replied in full', num($stat['auto_done'] ?? 0), '',
      'posted by the agent, closed');
  kpi('Holding line sent', num($stat['holding_open'] ?? 0), '',
      'acknowledged publicly, a person owes the real answer');
  kpi('Waiting on a person', num($stat['human_open'] ?? 0), '',
      'drafts and failures in the Reply queue');
  kpi('Could not post', num($stat['failed'] ?? 0), '',
      'comment deleted or no access — reply by hand');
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
        <?php foreach (['QUESTION' => 'Questions', 'PRAISE' => 'Praise', 'COMPLAINT' => 'Complaints', 'LEAD' => 'Buyers'] as $v => $t): ?>
          <option value="<?= $v ?>"<?= $fCat === $v ? ' selected' : '' ?>><?= $t ?></option>
        <?php endforeach; ?>
      </select>
      <select name="mode" style="width:auto" data-autosubmit>
        <option value="">Any outcome</option>
        <option value="AUTO"<?= $fMode === 'AUTO' ? ' selected' : '' ?>>Auto replied</option>
        <option value="HOLDING"<?= $fMode === 'HOLDING' ? ' selected' : '' ?>>Holding sent</option>
        <option value="HUMAN"<?= $fMode === 'HUMAN' ? ' selected' : '' ?>>Awaiting person</option>
      </select>
      <select name="state" style="width:auto" data-autosubmit>
        <option value="">Any state</option>
        <option value="OPEN"<?= $fState === 'OPEN' ? ' selected' : '' ?>>Open</option>
        <option value="DONE"<?= $fState === 'DONE' ? ' selected' : '' ?>>Done</option>
        <option value="FAILED"<?= $fState === 'FAILED' ? ' selected' : '' ?>>Failed</option>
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
    <table class="tbl">
      <thead><tr>
        <th>Comment</th><th>Page</th><th>Type</th><th>The agent</th><th style="width:90px">When</th>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td style="max-width:260px">
            <strong><?= e((string)($r['author'] ?: 'No name')) ?></strong>
            <div class="muted" style="font-size:12px"><?= e(mb_substr((string)$r['body'], 0, 90)) ?></div>
            <?php if (!empty($r['url'])): ?>
              <a href="<?= e((string)$r['url']) ?>" target="_blank" rel="noopener"
                 style="font-size:11px">open on Facebook ↗</a>
            <?php endif; ?>
          </td>
          <td><?= e($bn($r['brand_id'] ?? 0, $r['brand_name'] ?? '—')) ?></td>
          <td>
            <span class="pill"><?= e((string)$r['category']) ?></span>
            <?= riskPill((string)$r['risk']) ?>
          </td>
          <td style="max-width:280px">
            <?= $modePill($r) ?>
            <?php if ($r['post_error'] !== ''): ?>
              <div class="muted" style="font-size:11.5px"><?= e(mb_substr((string)$r['post_error'], 0, 90)) ?></div>
            <?php elseif ((string)$r['mode'] === 'AUTO'): ?>
              <div class="muted" style="font-size:11.5px">“<?= e(mb_substr((string)$r['draft'], 0, 90)) ?>”</div>
            <?php elseif ((string)$r['mode'] === 'HOLDING'): ?>
              <div class="muted" style="font-size:11.5px">held: “<?= e(mb_substr((string)ReplyAgent::holdingText((string)$r['draft_lang']), 0, 60)) ?>…”
                — <a href="reply.php?id=<?= (int)$r['id'] ?>">write the real answer</a></div>
            <?php else: ?>
              <div class="muted" style="font-size:11.5px"><a href="reply.php?id=<?= (int)$r['id'] ?>">open in the Reply queue</a></div>
            <?php endif; ?>
            <?php if (!empty($r['engine_code']) && $r['engine_code'] !== 'none'): ?>
              <span class="muted" style="font-size:10.5px">drafted by <?= e((string)$r['engine_code']) ?></span>
            <?php endif; ?>
          </td>
          <td class="muted" style="font-size:11.5px">
            <?= $r['posted_at'] ? e(date('M j, g:i A', strtotime((string)$r['posted_at'])))
                : e(date('M j, g:i A', strtotime((string)$r['created_at']))) ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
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
        <li>Complaints and buyers: never answered in substance — holding line, alarm, human.</li>
        <li>Spam and the rest: left alone.</li>
        <li>One reply per comment, ever; our own Pages' posts only.</li>
      </ul>
    </div>
  </div>
</div>

<?php shell_foot();
