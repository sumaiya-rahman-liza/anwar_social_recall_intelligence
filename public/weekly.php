<?php
declare(strict_types=1);

/*
 * The weekly report -- one week's numbers against the week before.
 *
 * Collection runs ONCE a week, Saturday 20:00, as a scheduled job (see
 * README: Dokploy Schedules call bin/sync.php and bin/ai-audit.php).
 * Weekly is a decision, not a limitation: page-load syncing spent
 * YouTube quota and AI credit continuously for numbers nobody was
 * reading, and these models' day-to-day jitter is noise anyway. One
 * batch a week costs a known amount and gives every chart a clean
 * weekly rhythm.
 *
 * A "week" here runs Sunday to Saturday and is named by its Saturday,
 * the night its scrape lands. Nothing is overwritten week to week --
 * snapshots, metrics and audits are append-only -- so every past week
 * on this page is the number as it was measured, not a recomputation.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$unit = Unit::id();

/* ---------------- which week ---------------- */

$satOf = static function (int $ts): string {
    $dow = (int)date('w', $ts);                   // 0 Sun .. 6 Sat
    return date('Y-m-d', $ts + (6 - $dow) * 86400);
};
$thisSat = $satOf(time());
// A week's numbers only exist after its Saturday 20:00 scrape, so the
// report opens on the last COMPLETE week -- never an empty in-progress
// one, which read as "nothing here". The current week stays reachable
// with "Week after →".
$end = time() >= strtotime($thisSat . ' 20:00')
     ? $thisSat
     : date('Y-m-d', strtotime($thisSat . ' -7 days'));
if (!empty($_GET['w']) && ($ts = strtotime((string)$_GET['w'])) !== false) {
    $end = $satOf($ts);
    if ($end > $thisSat) $end = $thisSat;
}
$start     = date('Y-m-d', strtotime($end . ' -6 days'));
$prevEnd   = date('Y-m-d', strtotime($end . ' -7 days'));
$prevStart = date('Y-m-d', strtotime($end . ' -13 days'));

/* ---------------- scopes shared by every query ---------------- */

$unitSql  = "(? = 0 OR b.sbu_id = ? OR EXISTS (
               SELECT 1 FROM sl_brand_market bm JOIN sl_market mk ON mk.id = bm.market_id
                WHERE bm.brand_id = b.id AND mk.sbu_id = ?))";
$unitArgs = [$unit, $unit, $unit];

$metricJoin = "LEFT JOIN sl_content_metric m ON m.content_id = ct.id
            AND m.snap_date = (SELECT MAX(m2.snap_date) FROM sl_content_metric m2 WHERE m2.content_id = ct.id)";
// Channels pinned to another unit stay out of this unit's totals.
$chanPin = " AND (? = 0 OR c.sbu_id IS NULL OR c.sbu_id = ?)";

/** Content totals for one window, split ours / rivals. */
$contentWeek = static function (string $from, string $to) use ($unitSql, $unitArgs, $metricJoin, $chanPin, $unit): array {
    $rows = Db::rows(
        "SELECT b.kind,
                COUNT(DISTINCT ct.id) posts,
                SUM(m.engagement) eng,
                SUM(COALESCE(m.views, m.video_views)) views,
                SUM(COALESCE(m.reach, m.est_reach)) reach
           FROM sl_content ct
           JOIN sl_channel c ON c.id = ct.channel_id
           JOIN sl_brand b   ON b.id = c.brand_id
           $metricJoin
          WHERE b.status = 'ACTIVE'
            AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)
            AND $unitSql $chanPin
          GROUP BY b.kind",
        array_merge([$from, $to], $unitArgs, [$unit, $unit]));
    $out = ['OWN' => ['posts' => 0, 'eng' => 0, 'views' => 0, 'reach' => 0],
            'COMPETITOR' => ['posts' => 0, 'eng' => 0, 'views' => 0, 'reach' => 0]];
    foreach ($rows as $r) {
        $k = (string)$r['kind'];
        if (!isset($out[$k])) continue;
        $out[$k] = ['posts' => (int)$r['posts'], 'eng' => (int)$r['eng'],
                    'views' => (int)$r['views'], 'reach' => (int)$r['reach']];
    }
    return $out;
};

/** Mention totals for one window. */
$mentionWeek = static function (string $from, string $to) use ($unitSql, $unitArgs): array {
    $r = Db::row(
        "SELECT COUNT(*) n, SUM(mn.sentiment = 'POS') pos, SUM(mn.sentiment = 'NEG') neg
           FROM sl_mention mn
           LEFT JOIN sl_brand b ON b.id = mn.brand_id
          WHERE COALESCE(mn.said_at, mn.found_at) >= ?
            AND COALESCE(mn.said_at, mn.found_at) < (? + INTERVAL 1 DAY)
            AND $unitSql",
        array_merge([$from, $to], $unitArgs)) ?: [];
    return ['n' => (int)($r['n'] ?? 0), 'pos' => (int)($r['pos'] ?? 0), 'neg' => (int)($r['neg'] ?? 0)];
};

/** The last measured audit in a window, for this unit. */
$auditWeek = static function (string $from, string $to) use ($unit): ?array {
    $sql = "SELECT visibility, visibility_unit, answers_n FROM sl_ai_audit
             WHERE state = 'MEASURED' AND answers_n > 0
               AND started_at >= ? AND started_at < (? + INTERVAL 1 DAY)";
    $args = [$from, $to];
    if ($unit > 0) { $sql .= ' AND sbu_id = ?'; $args[] = $unit; }
    return Db::row($sql . ' ORDER BY started_at DESC LIMIT 1', $args);
};

$cur  = $contentWeek($start, $end);
$prev = $contentWeek($prevStart, $prevEnd);
$curM  = $mentionWeek($start, $end);
$prevM = $mentionWeek($prevStart, $prevEnd);
$curA  = $auditWeek($start, $end);
$prevA = $auditWeek($prevStart, $prevEnd);

/* Week-over-week chip: up, down, or new. */
$delta = static function (int|float $now, int|float $before): string {
    if ($before == 0) return $now > 0 ? '<span class="chip chip--up">new</span>' : '';
    $pc = round(100 * ($now - $before) / $before);
    if ($pc === 0) return '<span class="chip">same as last week</span>';
    return $pc > 0
        ? '<span class="chip chip--up">+' . $pc . '% vs last week</span>'
        : '<span class="chip chip--down">' . $pc . '% vs last week</span>';
};

/* ---------------- 12-week series ---------------- */

$since = date('Y-m-d', strtotime($end . ' -83 days'));   // 12 weeks incl. this one

$weekly = Db::rows(
    "SELECT DATE(ct.published_at + INTERVAL (7 - DAYOFWEEK(ct.published_at)) DAY) wk,
            b.kind, COUNT(DISTINCT ct.id) posts, SUM(m.engagement) eng
       FROM sl_content ct
       JOIN sl_channel c ON c.id = ct.channel_id
       JOIN sl_brand b   ON b.id = c.brand_id
       $metricJoin
      WHERE b.status = 'ACTIVE'
        AND ct.published_at >= ? AND ct.published_at < (? + INTERVAL 1 DAY)
        AND $unitSql $chanPin
      GROUP BY wk, b.kind ORDER BY wk",
    array_merge([$since, $end], $unitArgs, [$unit, $unit]));

$weeks = [];
for ($i = 11; $i >= 0; $i--) $weeks[date('Y-m-d', strtotime($end . " -$i weeks"))] = true;
$series = [];
foreach (array_keys($weeks) as $wk) {
    $series[$wk] = ['OWN' => ['posts' => 0, 'eng' => 0], 'COMPETITOR' => ['posts' => 0, 'eng' => 0]];
}
foreach ($weekly as $r) {
    $wk = (string)$r['wk']; $k = (string)$r['kind'];
    if (isset($series[$wk][$k])) {
        $series[$wk][$k] = ['posts' => (int)$r['posts'], 'eng' => (int)$r['eng']];
    }
}
$labels   = array_map(static fn($d) => date('j M', strtotime($d)), array_keys($series));
$ourEng   = array_map(static fn($w) => (float)$w['OWN']['eng'], array_values($series));
$rivalEng = array_map(static fn($w) => (float)$w['COMPETITOR']['eng'], array_values($series));
$ourPosts   = array_map(static fn($w) => (float)$w['OWN']['posts'], array_values($series));
$rivalPosts = array_map(static fn($w) => (float)$w['COMPETITOR']['posts'], array_values($series));

/* AI visibility by week (strict unit figure). */
$aiSql = "SELECT DATE(started_at + INTERVAL (7 - DAYOFWEEK(started_at)) DAY) wk,
                 ROUND(AVG(COALESCE(visibility_unit, visibility)), 1) vis
            FROM sl_ai_audit
           WHERE state = 'MEASURED' AND answers_n > 0 AND started_at >= ?";
$aiArgs = [$since];
if ($unit > 0) { $aiSql .= ' AND sbu_id = ?'; $aiArgs[] = $unit; }
$aiWeekly = [];
foreach (Db::rows($aiSql . ' GROUP BY wk ORDER BY wk', $aiArgs) as $r) {
    $aiWeekly[(string)$r['wk']] = (float)$r['vis'];
}
$aiPoints = []; $aiAny = false;
foreach (array_keys($series) as $wk) {
    $aiPoints[] = $aiWeekly[$wk] ?? null;
    if (isset($aiWeekly[$wk])) $aiAny = true;
}
// Chart::line cannot plot nulls; carry the last measured value forward
// so a week with no audit shows a flat line, not a fake zero.
$carry = null;
foreach ($aiPoints as $i => $p) { if ($p === null) $aiPoints[$i] = $carry ?? 0.0; else $carry = $p; }

/* ---------------- the calendar ---------------- */

$calRuns = [];
foreach (Db::rows(
    "SELECT DATE(started_at + INTERVAL (7 - DAYOFWEEK(started_at)) DAY) wk,
            COUNT(DISTINCT run_id) runs, SUM(items) items, SUM(quota_used) quota,
            MAX(started_at) last_run
       FROM sl_sync_log WHERE started_at >= ? GROUP BY wk", [$since]) as $r) {
    $calRuns[(string)$r['wk']] = $r;
}
$calAudits = [];
$caSql = "SELECT DATE(started_at + INTERVAL (7 - DAYOFWEEK(started_at)) DAY) wk,
                 COUNT(*) audits, SUM(answers_n) answers
            FROM sl_ai_audit WHERE state = 'MEASURED' AND started_at >= ?";
$caArgs = [$since];
if ($unit > 0) { $caSql .= ' AND sbu_id = ?'; $caArgs[] = $unit; }
foreach (Db::rows($caSql . ' GROUP BY wk', $caArgs) as $r) {
    $calAudits[(string)$r['wk']] = $r;
}
$calMentions = [];
foreach (Db::rows(
    "SELECT DATE(COALESCE(mn.said_at, mn.found_at) + INTERVAL (7 - DAYOFWEEK(COALESCE(mn.said_at, mn.found_at))) DAY) wk,
            COUNT(*) n
       FROM sl_mention mn
       LEFT JOIN sl_brand b ON b.id = mn.brand_id
      WHERE COALESCE(mn.said_at, mn.found_at) >= ? AND $unitSql
      GROUP BY wk", array_merge([$since], $unitArgs)) as $r) {
    $calMentions[(string)$r['wk']] = (int)$r['n'];
}

// The coming scrape: this week's Saturday 20:00, unless that moment
// has already passed, in which case the following Saturday.
$nextSat = $thisSat;
if (date('Y-m-d') === $thisSat && (int)date('G') >= 20) {
    $nextSat = date('Y-m-d', strtotime($thisSat . ' +7 days'));
}

shell_head('Weekly report', 'weekly.php', ['']);
?>

<h1>Weekly report — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Collection runs once a week, <strong>Saturday 8:00 PM</strong> — one scheduled batch instead
  of a constant drip, so the quota spend is known and the week-to-week movement is real change,
  not sampling noise. Each week is named for the Saturday its scrape lands; nothing is
  overwritten, so every past week reads exactly as it was measured.
</p>

<div class="toolbar">
  <a class="btn btn--ghost btn--sm" href="weekly.php?w=<?= e($prevEnd) ?>">← Week before</a>
  <span class="toolbar__sp"></span>
  <strong>Week ending Saturday <?= e(date('j M Y', strtotime($end))) ?></strong>
  <span class="muted" style="font-size:11.5px">(<?= e(date('j M', strtotime($start))) ?> – <?= e(date('j M', strtotime($end))) ?>)</span>
  <span class="toolbar__sp"></span>
  <?php if ($end < $thisSat): ?>
    <a class="btn btn--ghost btn--sm" href="weekly.php?w=<?= e(date('Y-m-d', strtotime($end . ' +7 days'))) ?>">Week after →</a>
    <a class="btn btn--sm" href="weekly.php">Latest week</a>
  <?php else: ?>
    <span class="muted" style="font-size:11.5px">Next scrape: Saturday <?= e(date('j M', strtotime($nextSat))) ?> · 8:00 PM</span>
  <?php endif; ?>
</div>

<div class="grid g4">
  <?php
  kpi('Our posts', num($cur['OWN']['posts']), '',
      $delta($cur['OWN']['posts'], $prev['OWN']['posts']));
  kpi('Rival posts', num($cur['COMPETITOR']['posts']), '',
      $delta($cur['COMPETITOR']['posts'], $prev['COMPETITOR']['posts']));
  $share = $cur['OWN']['eng'] + $cur['COMPETITOR']['eng'] > 0
      ? round(100 * $cur['OWN']['eng'] / ($cur['OWN']['eng'] + $cur['COMPETITOR']['eng']), 1) : null;
  kpi('Our engagement', num($cur['OWN']['eng']), '',
      ($share === null ? 'nobody earned engagement this week' : $share . '% of the conversation')
      . ' ' . $delta($cur['OWN']['eng'], $prev['OWN']['eng']));
  kpi('Mentions', num($curM['n']), '',
      $curM['pos'] . ' positive · ' . $curM['neg'] . ' negative ' . $delta($curM['n'], $prevM['n']));
  ?>
</div>

<div class="grid g4">
  <?php
  kpi('Our reach', $cur['OWN']['reach'] > 0 ? num($cur['OWN']['reach']) : '—', '',
      'measured where owned ' . $delta($cur['OWN']['reach'], $prev['OWN']['reach']));
  kpi('Rival reach (modelled)', $cur['COMPETITOR']['reach'] > 0 ? num($cur['COMPETITOR']['reach']) : '—', '',
      'estimated from engagement ' . $delta($cur['COMPETITOR']['reach'], $prev['COMPETITOR']['reach']));
  if ($curA) {
      $v  = $curA['visibility_unit'] ?? $curA['visibility'];
      $pv = $prevA ? (float)($prevA['visibility_unit'] ?? $prevA['visibility']) : 0.0;
      kpi('AI visibility', pct($v), '',
          (int)$curA['answers_n'] . ' answers this week ' . $delta((float)$v, $pv));
  } else {
      kpi('AI visibility', '—', '', 'no audit ran this week');
  }
  kpi('Rival views', num($cur['COMPETITOR']['views']), '',
      'their YouTube + hand counts ' . $delta($cur['COMPETITOR']['views'], $prev['COMPETITOR']['views']));
  ?>
</div>

<div class="grid g2">
  <?php card_open('Engagement, week by week', 'ours against every rival, last 12 weeks'); ?>
    <?= Chart::line($labels, [
        ['name' => 'Ours',   'points' => $ourEng,   'colour' => Chart::SERIES[0]],
        ['name' => 'Rivals', 'points' => $rivalEng, 'colour' => Chart::SERIES[1]],
    ], ['height' => 260, 'min' => 0]) ?>
  <?php card_close(); ?>

  <?php card_open('Posts published, week by week', 'output volume, same 12 weeks'); ?>
    <?= Chart::line($labels, [
        ['name' => 'Ours',   'points' => $ourPosts,   'colour' => Chart::SERIES[0]],
        ['name' => 'Rivals', 'points' => $rivalPosts, 'colour' => Chart::SERIES[1]],
    ], ['height' => 260, 'min' => 0]) ?>
  <?php card_close(); ?>
</div>

<?php if ($aiAny): ?>
  <?php card_open('AI visibility, week by week', 'share of answers naming ' . e(Unit::name()) . ' — flat weeks had no audit'); ?>
    <?= Chart::line($labels, [
        ['name' => Unit::name() . ' %', 'points' => $aiPoints, 'colour' => Chart::SERIES[2]],
    ], ['height' => 240, 'min' => 0]) ?>
  <?php card_close(); ?>
<?php endif; ?>

<?php card_open('The collection calendar', 'every week\'s scrape, newest first — and the next one'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Week ending</th><th>Status</th><th class="n">Collection runs</th>
        <th class="n">Items collected</th><th class="n">YouTube quota</th>
        <th class="n">AI audits</th><th class="n">AI answers</th><th class="n">Mentions</th><th></th>
      </tr></thead>
      <tbody>
      <tr>
        <td><strong><?= e(date('j M Y', strtotime($nextSat))) ?></strong></td>
        <td><span class="pill pill--neu">Scheduled · Sat 8:00 PM</span></td>
        <td colspan="6" class="muted" style="font-size:11.5px">bin/sync.php then bin/ai-audit.php, one batch</td>
        <td></td>
      </tr>
      <?php foreach (array_reverse(array_keys($series)) as $wk):
        $r = $calRuns[$wk] ?? null; $a = $calAudits[$wk] ?? null; ?>
        <tr<?= $wk === $end ? ' class="is-own"' : '' ?>>
          <td><strong><?= e(date('j M Y', strtotime($wk))) ?></strong></td>
          <td><?= $r || $a
              ? '<span class="pill pill--pos">Collected</span>'
              : '<span class="pill">No run</span>' ?></td>
          <td class="n"><?= $r ? num((int)$r['runs']) : '—' ?></td>
          <td class="n"><?= $r ? num((int)$r['items']) : '—' ?></td>
          <td class="n"><?= $r && (int)$r['quota'] > 0 ? num((int)$r['quota']) : '—' ?></td>
          <td class="n"><?= $a ? num((int)$a['audits']) : '—' ?></td>
          <td class="n"><?= $a ? num((int)$a['answers']) : '—' ?></td>
          <td class="n"><?= isset($calMentions[$wk]) ? num($calMentions[$wk]) : '—' ?></td>
          <td><a href="weekly.php?w=<?= e($wk) ?>">Open →</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin-top:10px">
    A week marked "No run" is a gap in collection, not silence in the market — the numbers for
    that week undercount. Collection runs are shared across units; audits and mentions are this
    unit's own.
  </p>
<?php card_close(); ?>

<?php shell_foot();
