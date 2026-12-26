<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$unit = Unit::id();
$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'That form had gone stale.'; $tone = 'bad';
    } elseif (($_POST['do'] ?? '') === 'ack') {
        AlertEngine::ack((int)($_POST['id'] ?? 0), Auth::id());
        $msg = 'Acknowledged.';
    } elseif (($_POST['do'] ?? '') === 'check') {
        $r = AlertEngine::run($unit ?: null);
        $msg = sprintf('Checked %d rule(s) for %s: %d fired, %d still in cooldown.',
            $r['checked'], Unit::name(), $r['fired'], $r['skipped']);
        $tone = $r['fired'] > 0 ? 'warn' : 'good';
    } elseif (($_POST['do'] ?? '') === 'rule') {
        $id = (int)($_POST['rule_id'] ?? 0);
        Db::run("UPDATE sl_alert_rule SET threshold = ?, window_hours = ?, cooldown_hours = ?,
                        severity = ?, status = ? WHERE id = ?",
            [(float)($_POST['threshold'] ?? 0), max(1, (int)($_POST['window_hours'] ?? 24)),
             max(1, (int)($_POST['cooldown_hours'] ?? 12)),
             in_array($_POST['severity'] ?? '', ['INFO','WARNING','CRITICAL'], true) ? $_POST['severity'] : 'WARNING',
             ($_POST['status'] ?? '') === 'ACTIVE' ? 'ACTIVE' : 'INACTIVE', $id]);
        $msg = 'Rule updated.';
    }
}

$open  = AlertEngine::open($unit ?: null, 60);
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;

$rules = Db::rows("SELECT * FROM sl_alert_rule WHERE sbu_id IS NULL OR sbu_id = ? ORDER BY kind", [$unit]);
$recent = Db::rows(
    "SELECT a.*, b.name AS brand_name FROM sl_alert a
       LEFT JOIN sl_brand b ON b.id = a.brand_id
      WHERE a.acked_at IS NOT NULL AND (a.sbu_id IS NULL OR a.sbu_id = ?)
      ORDER BY a.fired_at DESC LIMIT 15", [$unit]);

$expand = (int)($_GET['show'] ?? 0);

$kindName = [
    'NEGATIVE_SPIKE' => 'Negative spike', 'COMPLAINT_VOLUME' => 'Complaint volume',
    'UNANSWERED_LEAD' => 'Unanswered buyers', 'COMPETITOR_SURGE' => 'Competitor surge',
    'SHARE_DROP' => 'Share of voice drop', 'CRISIS_KEYWORD' => 'Watched phrase', 'SILENCE' => 'Channel went quiet',
];
$unitLabel = ['threshold' => [
    'NEGATIVE_SPIKE' => '× normal', 'COMPLAINT_VOLUME' => 'complaints', 'UNANSWERED_LEAD' => 'buyers',
    'COMPETITOR_SURGE' => 'points gained', 'SHARE_DROP' => 'points lost', 'CRISIS_KEYWORD' => 'hits',
    'SILENCE' => 'hours quiet',
]];

shell_head('Alarms', 'alerts.php', ['Action']);
?>

<h1>Alarms — <?= e(Unit::name()) ?></h1>
<p class="lede">
  The part that comes looking for you. Each alarm carries the posts that caused it, so the
  first question — <em>show me</em> — is one click, not a conversation.
  <strong>Only mentions with a working link can raise an alarm</strong>, which also means demo
  data never fires one.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>

<div class="toolbar">
  <form method="post" style="margin:0">
    <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
    <button class="btn" name="do" value="check">Check now</button>
  </form>
  <span class="toolbar__sp"></span>
  <span class="muted" style="font-size:12px">
    <?= count($open) ?> open · <?= count($rules) ?> rule(s) watching <?= e(Unit::name()) ?>
  </span>
</div>

<?php if (!$open): ?>
  <?php notice('<strong>Nothing is alarming for ' . e(Unit::name()) . '.</strong> '
    . 'Either everything is normal, or there is not enough verified data yet for the rules to '
    . 'have a baseline. Connect a YouTube key on <a href="setup.php">Setup</a> and run a sweep — '
    . 'the alarms only read posts that can be opened and checked.', 'good'); ?>
<?php else: ?>

<?php foreach ($open as $a):
  $isOpen = $expand === (int)$a['id'];
  $evidence = $isOpen ? AlertEngine::evidence((int)$a['id']) : []; ?>
  <article class="alert alert--<?= e((string)$a['severity']) ?>">
    <div class="alert__h">
      <span class="pill pill--<?= $a['severity'] === 'CRITICAL' ? 'neg' : ($a['severity'] === 'WARNING' ? 'neu' : '') ?>">
        <?= e((string)($kindName[$a['kind']] ?? $a['kind'])) ?>
      </span>
      <h3 class="alert__t"><?= e((string)$a['title']) ?></h3>
      <span class="alert__when"><?= e(ago((string)$a['fired_at'])) ?></span>
    </div>
    <p class="alert__b"><?= e((string)$a['body']) ?></p>

    <div class="kan__meta">
      <?php if ($a['brand_name']): ?><span class="pill"><?= e($bn($a['brand_id'] ?? 0, $a['brand_name'])) ?></span><?php endif; ?>
      <?php if ($a['observed'] !== null): ?>
        <span class="pill">observed <?= e(rtrim(rtrim(number_format((float)$a['observed'], 2), '0'), '.')) ?></span>
      <?php endif; ?>
      <?php if ($a['expected'] !== null): ?>
        <span class="pill">normal <?= e(rtrim(rtrim(number_format((float)$a['expected'], 2), '0'), '.')) ?></span>
      <?php endif; ?>
      <?php if ((int)$a['evidence_n'] > 0): ?>
        <a class="btn btn--ghost btn--sm" href="alerts.php?show=<?= $isOpen ? 0 : (int)$a['id'] ?>#a<?= (int)$a['id'] ?>"
           id="a<?= (int)$a['id'] ?>">
          <?= $isOpen ? 'Hide' : 'Show me' ?> the <?= (int)$a['evidence_n'] ?> post(s)
        </a>
      <?php else: ?>
        <span class="muted" style="font-size:11.5px">No per-post evidence for this kind of alarm.</span>
      <?php endif; ?>
      <span style="flex:1"></span>
      <form method="post" style="margin:0">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <input type="hidden" name="do" value="ack">
        <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
        <button class="btn btn--ghost btn--sm" type="submit">Acknowledge</button>
      </form>
    </div>

    <?php if ($isOpen && $evidence): ?>
      <div class="tbl-wrap" style="margin-top:12px">
        <table class="tbl">
          <thead><tr><th>When</th><th>Brand</th><th>Who</th><th>What they said</th>
                     <th>Where</th><th>Tone</th><th class="n">Eng.</th><th>Proof</th></tr></thead>
          <tbody>
          <?php foreach ($evidence as $m): ?>
            <tr>
              <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(date('d M, H:i', strtotime((string)$m['said_at']))) ?></td>
              <td style="font-size:12px"><?= ($m['brand_name'] ?? null) === null ? '—' : e($bn($m['brand_id'] ?? 0, $m['brand_name'])) ?></td>
              <td style="font-size:12px"><?= e((string)$m['author']) ?></td>
              <td style="max-width:46ch"><?= e(mb_substr((string)$m['body'], 0, 200)) ?></td>
              <td style="font-size:11.5px"><?= e((string)$m['platform']) ?></td>
              <td><?= sentimentPill($m['sentiment'] ?? null) ?></td>
              <td class="n"><?= num($m['engagement']) ?></td>
              <td><?= evidenceLink($m['url'] ?? null, 'Open', $m['parent_url'] ?? null) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php elseif ($isOpen): ?>
      <p class="muted" style="font-size:12px;margin-top:10px">
        The posts behind this alarm are no longer on file — they were pruned or the mention
        rows were cleared. The alarm itself stays as a record that it fired.
      </p>
    <?php endif; ?>
  </article>
<?php endforeach; ?>
<?php endif; ?>

<?php card_open('Rules watching ' . Unit::name(), 'tune these once you have seen a fortnight of real traffic'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Rule</th><th>Fires when</th><th class="n">Threshold</th><th class="n">Window</th>
                 <th class="n">Cooldown</th><th>Severity</th><th>State</th><th>Last fired</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rules as $r): ?>
        <tr>
          <td><strong><?= e((string)$r['name']) ?></strong></td>
          <td class="muted" style="font-size:11.5px;max-width:40ch">
            <?php
            echo e(match ((string)$r['kind']) {
                'NEGATIVE_SPIKE'   => 'Negative mentions exceed this multiple of the preceding four windows.',
                'COMPLAINT_VOLUME' => 'Complaints in the window reach this count.',
                'UNANSWERED_LEAD'  => 'Public buying intent on our brands, unhandled, reaches this count.',
                'COMPETITOR_SURGE' => 'A rival gains this many points of share of voice.',
                'SHARE_DROP'       => 'Our share of voice falls by this many points.',
                'CRISIS_KEYWORD'   => 'A watched phrase appears this many times.',
                'SILENCE'          => 'A tracked channel returns nothing for this many hours.',
                default            => '',
            }); ?>
          </td>
          <td class="n"><?= e(rtrim(rtrim(number_format((float)$r['threshold'], 2), '0'), '.')) ?>
            <span class="muted" style="font-size:10.5px"><?= e($unitLabel['threshold'][$r['kind']] ?? '') ?></span></td>
          <td class="n"><?= (int)$r['window_hours'] ?>h</td>
          <td class="n"><?= (int)$r['cooldown_hours'] ?>h</td>
          <td><span class="pill pill--<?= $r['severity'] === 'CRITICAL' ? 'neg' : ($r['severity'] === 'WARNING' ? 'neu' : '') ?>">
            <?= e(ucfirst(strtolower((string)$r['severity']))) ?></span></td>
          <td><?= $r['status'] === 'ACTIVE'
                 ? '<span class="pill pill--pos">On</span>' : '<span class="pill">Off</span>' ?></td>
          <td class="muted" style="font-size:11.5px"><?= e(ago($r['last_fired_at'] ?? null)) ?></td>
          <td>
            <details>
              <summary class="btn btn--ghost btn--sm" style="list-style:none;display:inline-block">Edit</summary>
              <form method="post" style="padding:10px 0;display:flex;gap:7px;flex-wrap:wrap;align-items:flex-end">
                <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
                <input type="hidden" name="do" value="rule">
                <input type="hidden" name="rule_id" value="<?= (int)$r['id'] ?>">
                <label style="font-size:11px">Threshold<input type="number" step="0.1" name="threshold"
                  value="<?= e((string)(float)$r['threshold']) ?>" style="width:90px"></label>
                <label style="font-size:11px">Window h<input type="number" name="window_hours"
                  value="<?= (int)$r['window_hours'] ?>" style="width:80px"></label>
                <label style="font-size:11px">Cooldown h<input type="number" name="cooldown_hours"
                  value="<?= (int)$r['cooldown_hours'] ?>" style="width:80px"></label>
                <label style="font-size:11px">Severity<select name="severity" style="width:110px">
                  <?php foreach (['INFO','WARNING','CRITICAL'] as $s): ?>
                    <option value="<?= $s ?>"<?= $r['severity'] === $s ? ' selected' : '' ?>><?= ucfirst(strtolower($s)) ?></option>
                  <?php endforeach; ?></select></label>
                <label style="font-size:11px">State<select name="status" style="width:90px">
                  <option value="ACTIVE"<?= $r['status'] === 'ACTIVE' ? ' selected' : '' ?>>On</option>
                  <option value="INACTIVE"<?= $r['status'] !== 'ACTIVE' ? ' selected' : '' ?>>Off</option>
                </select></label>
                <button class="btn btn--sm" type="submit">Save</button>
              </form>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin-top:11px">
    <strong>Cooldown is load-bearing.</strong> A condition that is true stays true. Without it
    the same spike alarms on every sync for three days, everyone learns to ignore alarms, and
    the system becomes worse than not having one.
  </p>
<?php card_close(); ?>

<?php if ($recent): ?>
<?php card_open('Recently acknowledged', ''); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Fired</th><th>Kind</th><th>Alarm</th><th class="n">Evidence</th><th>Acknowledged</th></tr></thead>
      <tbody>
      <?php foreach ($recent as $a): ?>
        <tr>
          <td class="muted" style="font-size:11.5px;white-space:nowrap"><?= e(date('d M, H:i', strtotime((string)$a['fired_at']))) ?></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)($kindName[$a['kind']] ?? $a['kind'])) ?></td>
          <td><?= e((string)$a['title']) ?></td>
          <td class="n"><?= (int)$a['evidence_n'] ?></td>
          <td class="muted" style="font-size:11.5px"><?= e(ago((string)$a['acked_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>
<?php endif; ?>

<?php shell_foot();
